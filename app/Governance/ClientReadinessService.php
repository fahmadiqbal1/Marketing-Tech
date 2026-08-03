<?php

namespace App\Governance;

use App\Models\Business;
use App\Models\Campaign;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\ApiCredentialService;
use App\Services\BusinessProfileService;
use Illuminate\Support\Facades\Cache;

/**
 * "Onboarded" as a versioned capability status, not a one-time form completion.
 *
 * The audit's point: a client should not enter autonomous mode until the system
 * can PROVE the facts, credentials, approval policy, KPI definitions and budget
 * limits it needs are actually present. Each check below is a real existence
 * check, and the result caps how autonomous that client may be — so autonomy
 * cannot be configured past what the client is actually set up for.
 */
class ClientReadinessService
{
    /** Bump when checks are added/removed so stored snapshots stay interpretable. */
    public const READINESS_VERSION = '2026-08-03.1';

    private const CACHE_TTL = 120;

    public function __construct(
        private readonly BusinessProfileService $profiles,
        private readonly ApiCredentialService   $credentials,
    ) {}

    /**
     * @return array{
     *   version: string, assessed_at: string, checks: array<string, array>,
     *   met: int, total: int, score: int, ceiling: string, blocking: list<string>
     * }
     */
    public function assess(Business $business, bool $fresh = false): array
    {
        $key = "readiness:{$business->id}";

        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::CACHE_TTL, function () use ($business) {
            $checks = $this->runChecks($business);

            $met   = count(array_filter($checks, fn ($c) => $c['ok']));
            $total = count($checks);

            $blocking = array_keys(array_filter(
                $checks,
                fn ($c) => ! $c['ok'] && $c['required_for'] !== null,
            ));

            return [
                'version'     => self::READINESS_VERSION,
                'assessed_at' => now()->toIso8601String(),
                'checks'      => $checks,
                'met'         => $met,
                'total'       => $total,
                'score'       => $total > 0 ? (int) round($met / $total * 100) : 0,
                'ceiling'     => $this->computeCeiling($checks)->value,
                'blocking'    => $blocking,
            ];
        });
    }

    /** The highest autonomy level this client's setup can support right now. */
    public function autonomyCeiling(Business $business): AutonomyLevel
    {
        if (! $business->is_active) {
            return AutonomyLevel::Suspended;
        }

        return AutonomyLevel::from($this->assess($business)['ceiling']);
    }

    public function forget(Business $business): void
    {
        Cache::forget("readiness:{$business->id}");
    }

    // ── Checks ────────────────────────────────────────────────────

    /**
     * Each check declares the autonomy level it is REQUIRED FOR. A failing check
     * caps the client one level below that. `required_for: null` means the check
     * is informational and never blocks.
     */
    private function runChecks(Business $business): array
    {
        $profile    = $this->profiles->for($business->id);
        $brandVoice = is_array($profile->brand_voice) ? $profile->brand_voice : [];
        $settings   = $business->settings ?? [];

        return [
            'brand_voice' => $this->check(
                'Brand voice defined',
                ! empty($brandVoice),
                AutonomyLevel::ApprovalRequired,
                'Agents write in the client\'s voice. Without it every draft needs heavy editing.',
            ),
            'business_context' => $this->check(
                'Business understood (identity, services, audience)',
                // Real BusinessProfile columns — see the model's $fillable.
                ! empty($profile->identity) || ! empty($profile->services) || ! empty($profile->target_audience),
                AutonomyLevel::ApprovalRequired,
                'Run "Rescan website" on the client detail page to populate this.',
            ),
            'login' => $this->check(
                'Client login exists',
                User::where('business_id', $business->id)->exists(),
                AutonomyLevel::ApprovalRequired,
                'Someone on the client side must be able to sign in and approve.',
            ),
            'social_connected' => $this->check(
                'At least one social account connected',
                SocialAccount::withoutGlobalScopes()->where('business_id', $business->id)->where('is_connected', true)->exists(),
                AutonomyLevel::GuardedAuto,
                'Nothing can publish without a connected account.',
            ),
            'social_healthy' => $this->check(
                'Connected accounts are healthy',
                ! SocialAccount::withoutGlobalScopes()
                    ->where('business_id', $business->id)
                    ->where('is_connected', true)
                    ->where('connection_healthy', false)
                    ->exists(),
                AutonomyLevel::GuardedAuto,
                'An unhealthy token will fail at publish time. Reconnect it before enabling auto-publish.',
            ),
            'objectives' => $this->check(
                'Objectives and KPIs defined',
                ! empty($settings['objectives']) || ! empty($settings['kpis']),
                AutonomyLevel::GuardedAuto,
                'Without a target metric there is no way to tell whether autonomous work helped.',
            ),
            'budget_limits' => $this->check(
                'Spend limits set',
                isset($settings['max_ai_usd_per_month']) || $business->currentPlan() !== null,
                AutonomyLevel::GuardedAuto,
                'Autonomous work must have a ceiling on what it can spend.',
            ),
            'approval_contacts' => $this->check(
                'Approval route configured (Telegram or staff login)',
                $this->credentials->source('TELEGRAM_BOT_TOKEN', $business->id) === 'business'
                    || User::where('business_id', $business->id)->exists(),
                AutonomyLevel::ApprovalRequired,
                'Approvals have to reach a person somehow.',
            ),
            'first_campaign' => $this->check(
                'First campaign created',
                Campaign::withoutGlobalScopes()->where('business_id', $business->id)->exists(),
                null, // informational — useful signal, but should not gate autonomy
                'A campaign gives agents a goal to work toward.',
            ),
        ];
    }

    private function check(string $label, bool $ok, ?AutonomyLevel $requiredFor, string $why): array
    {
        return [
            'label'        => $label,
            'ok'           => $ok,
            'required_for' => $requiredFor?->value,
            'why'          => $why,
        ];
    }

    /**
     * Ceiling = one level below the lowest level whose requirements are unmet.
     */
    private function computeCeiling(array $checks): AutonomyLevel
    {
        $ceiling = AutonomyLevel::GuardedAuto;

        foreach ($checks as $check) {
            if ($check['ok'] || $check['required_for'] === null) {
                continue;
            }

            $requiredFor = AutonomyLevel::from($check['required_for']);

            $below = match ($requiredFor) {
                AutonomyLevel::GuardedAuto      => AutonomyLevel::ApprovalRequired,
                AutonomyLevel::ApprovalRequired => AutonomyLevel::DraftOnly,
                default                         => AutonomyLevel::DraftOnly,
            };

            if ($below->rank() < $ceiling->rank()) {
                $ceiling = $below;
            }
        }

        return $ceiling;
    }
}
