<?php

namespace App\Services;

use App\Models\Business;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Records every AI API call and enforces per-business monthly caps.
 *
 * Per-business cap:  business->settings['ai_monthly_cap_usd']   (default 50)
 * Per-business warn: business->settings['ai_monthly_warn_pct']  (default 80)
 *
 * canSpend() is checked before expensive ops (calendar planner, content
 * generation). When over cap: returns false → the calling op should skip
 * gracefully and surface a TG warning instead of silently failing.
 */
class AiCostTrackerService
{
    private const DEFAULT_MONTHLY_CAP_USD = 50.00;
    private const DEFAULT_WARN_PCT        = 80;

    /**
     * Cost per million tokens, USD. Update as providers change pricing.
     */
    private const PRICING = [
        'anthropic' => [
            'claude-sonnet-4-6'        => ['input' => 3.00,  'output' => 15.00],
            'claude-haiku-4-5'         => ['input' => 0.80,  'output' => 4.00],
            'claude-haiku-4-5-20251001'=> ['input' => 0.80,  'output' => 4.00],
            'claude-opus-4-8'          => ['input' => 5.00,  'output' => 25.00],
            'claude-opus-4-7'          => ['input' => 5.00,  'output' => 25.00],
            'claude-opus-4-6'          => ['input' => 5.00,  'output' => 25.00],
            'claude-opus-4-5'          => ['input' => 15.00, 'output' => 75.00],
            'default'                  => ['input' => 3.00,  'output' => 15.00],
        ],
        'openai' => [
            'gpt-4o'        => ['input' => 2.50, 'output' => 10.00],
            'gpt-4o-mini'   => ['input' => 0.15, 'output' => 0.60],
            'gpt-4-turbo'   => ['input' => 10.00, 'output' => 30.00],
            'default'       => ['input' => 2.50, 'output' => 10.00],
        ],
        'dalle' => [
            'dall-e-3'      => ['per_image' => 0.040],   // standard 1024x1024
            'default'       => ['per_image' => 0.040],
        ],
    ];

    /**
     * Record a chat/completion call. Auto-resolves business from auth context if not provided.
     */
    public function recordChat(
        string $provider,
        string $model,
        int    $inputTokens,
        int    $outputTokens,
        ?string $feature   = null,
        ?string $businessId = null,
    ): float {
        $businessId ??= $this->currentBusinessId();
        $cost         = $this->priceChat($provider, $model, $inputTokens, $outputTokens);

        DB::table('ai_usage')->insert([
            'business_id'   => $businessId,
            'provider'      => $provider,
            'model'         => $model,
            'feature'       => $feature,
            'input_tokens'  => $inputTokens,
            'output_tokens' => $outputTokens,
            'image_count'   => 0,
            'cost_usd'      => $cost,
            'metadata'      => null,
            'created_at'    => now(),
        ]);

        return $cost;
    }

    public function recordImage(
        string $provider,
        string $model,
        int    $count        = 1,
        ?string $feature     = null,
        ?string $businessId  = null,
    ): float {
        $businessId ??= $this->currentBusinessId();
        $perImage = self::PRICING[$provider][$model]['per_image']
                 ?? self::PRICING[$provider]['default']['per_image']
                 ?? 0;
        $cost = $perImage * $count;

        DB::table('ai_usage')->insert([
            'business_id'   => $businessId,
            'provider'      => $provider,
            'model'         => $model,
            'feature'       => $feature,
            'input_tokens'  => 0,
            'output_tokens' => 0,
            'image_count'   => $count,
            'cost_usd'      => $cost,
            'metadata'      => null,
            'created_at'    => now(),
        ]);

        return $cost;
    }

    /**
     * Total spend for the current calendar month (UTC), in USD.
     */
    public function currentMonthSpend(?string $businessId = null): float
    {
        $businessId ??= $this->currentBusinessId();
        return (float) DB::table('ai_usage')
            ->where('business_id', $businessId)
            ->where('created_at', '>=', now()->startOfMonth())
            ->sum('cost_usd');
    }

    public function monthlyCap(?Business $business = null): float
    {
        if ($business === null) {
            $bid = $this->currentBusinessId();
            $business = $bid ? Business::find($bid) : null;
        }

        // When plan enforcement is active, the subscription plan's AI budget is the
        // authority — this is how a paid tier translates into a higher spend ceiling.
        if ($business
            && config('billing.enabled', true)
            && config('billing.enforce_limits', false)) {
            $planCap = $business->planLimit('max_ai_usd_per_month', null);
            if ($planCap !== null) {
                return (float) $planCap;
            }
        }

        return (float) ($business?->settings['ai_monthly_cap_usd'] ?? self::DEFAULT_MONTHLY_CAP_USD);
    }

    public function warnPct(?Business $business = null): int
    {
        if ($business === null) {
            $bid = $this->currentBusinessId();
            $business = $bid ? Business::find($bid) : null;
        }
        return (int) ($business?->settings['ai_monthly_warn_pct'] ?? self::DEFAULT_WARN_PCT);
    }

    /**
     * Check whether we can spend $estimatedCost without exceeding the cap.
     * Returns:
     *   'ok'       — well under cap
     *   'warn'     — would push us past warn threshold (still proceed)
     *   'capped'   — would exceed cap (caller must abort)
     *
     * Check-then-act, not atomic (ADR-0003 names this explicitly): two
     * concurrent calls can both read the same currentMonthSpend(), both pass,
     * and jointly land over cap before either's recordChat() commits. Fine
     * for this method's actual callers — a single check before dispatching a
     * whole job (EnrichCalendarEntryJob, PlanWeeklyCalendarJob, ...), where
     * true concurrent races are rare and the blast radius of losing one is
     * small. reserve() below closes the race for the one call site where
     * it's tight-loop-frequent: BaseAgent's per-step guardrail.
     */
    public function canSpend(?Business $business, float $estimatedCost): string
    {
        $cap   = $this->monthlyCap($business);
        $warn  = $this->warnPct($business);
        $spent = $this->currentMonthSpend($business?->id);
        $after = $spent + $estimatedCost;

        if ($after > $cap)                       return 'capped';
        if ($after > ($cap * $warn / 100))       return 'warn';
        return 'ok';
    }

    /**
     * Atomic version of canSpend()'s cap check (Gate 4, G4-1/ADR-0003), for
     * call sites where canSpend()'s check-then-act race is actually likely —
     * BaseAgent checks every step in a tight loop, so two steps from
     * overlapping runs of the same tenant hitting this within the same
     * second is a real scenario, not a theoretical one.
     *
     * Uses Cache::increment (atomic INCRBY on the Redis driver) against a
     * short-lived per-tenant counter tracking only IN-FLIGHT reservations —
     * currentMonthSpend() (the real, already-recorded total) is added on top
     * at check time, so the counter never needs to be kept in sync with
     * actual spend. The 2-minute TTL is deliberately short: long enough to
     * cover one step's AI call + its recordChat() landing, short enough that
     * an un-released reservation (a crashed step) can't inflate the next
     * step's check for long. Returns false (refuse) rather than a verdict
     * string — callers that need the warn/capped distinction should use
     * canSpend() instead; this is a hard yes/no gate.
     */
    public function reserve(?Business $business, float $estimatedCost): bool
    {
        $businessId = $business?->id ?? $this->currentBusinessId();
        if (! $businessId) {
            return true; // no tenant to cap against — matches canSpend()'s existing behavior
        }

        $cents = max(0, (int) round($estimatedCost * 100));
        if ($cents === 0) {
            return true;
        }

        $key           = $this->reservationKey($businessId);
        $reservedCents = Cache::increment($key, $cents);
        Cache::put($key, $reservedCents, now()->addMinutes(2));

        $cap       = $this->monthlyCap($business);
        $projected = $this->currentMonthSpend($businessId) + ($reservedCents / 100);

        if ($projected > $cap) {
            // Roll back this same call's own increment immediately — safe
            // because it's synchronous within this one method, never racing
            // the key's own TTL. Deliberately NOT exposed as a public
            // "release after the real cost landed" API: decrementing a key
            // that's already expired would recreate it at 0 then go
            // negative with no TTL of its own, silently under-counting
            // future reservations indefinitely. Letting a satisfied
            // reservation simply expire via its 2-minute TTL instead means
            // the only cost is a slightly more conservative check for the
            // next step or two — erring toward caution is the right
            // direction for a budget guardrail.
            Cache::decrement($key, $cents);
            return false;
        }

        return true;
    }

    private function reservationKey(string $businessId): string
    {
        return "ai_budget_reserved:{$businessId}";
    }

    /**
     * Tell the owner about a 'warn'/'capped' canSpend() verdict on Telegram.
     *
     * canSpend()'s docblock always said "the calling op should skip
     * gracefully and surface a TG warning instead of silently failing" — but
     * 8 of its 9 real callers only did Log::warning()/Log::info() and
     * returned. 'warn' was dead code everywhere (nothing branched on it),
     * and for the owner — Telegram-only, no dashboard habit — a 'capped'
     * job just stopped producing output with zero explanation: the weekly
     * calendar simply stopped appearing, images/videos silently vanished
     * from cards. Debounced to once per business per verdict per day so a
     * capped month doesn't spam every subsequent job run.
     */
    public function notifyIfNeeded(?Business $business, string $verdict, string $context): void
    {
        if ($verdict === 'ok' || ! $business) {
            return;
        }

        $debounceKey = "ai_cost_alert:{$business->id}:{$verdict}:" . now()->format('Y-m-d');
        if (Cache::has($debounceKey)) {
            return;
        }

        $allowed = (array) ($business->settings['telegram_allowed_chat_ids'] ?? []);
        if (empty($allowed)) {
            return;
        }

        Cache::put($debounceKey, true, now()->endOfDay());

        $spent = round($this->currentMonthSpend($business->id), 2);
        $cap   = round($this->monthlyCap($business), 2);

        $message = $verdict === 'capped'
            ? "🚫 *AI budget reached* — \${$spent} of \${$cap} spent this month. {$context} is paused until next month, or raise the cap in Settings."
            : "⚠️ *Approaching AI budget* — \${$spent} of \${$cap} spent this month. {$context} may pause soon.";

        try {
            $bot = app(TelegramBotService::class)->forBusiness($business, app(ApiCredentialService::class));
            foreach ($allowed as $chatId) {
                $bot->sendMessage((int) $chatId, $message);
            }
        } catch (\Throwable $e) {
            Log::warning('AiCostTrackerService: failed to notify cost-cap event', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Compute price for a chat call without recording.
     */
    public function priceChat(string $provider, string $model, int $in, int $out): float
    {
        $rates = self::PRICING[$provider][$model]
              ?? self::PRICING[$provider]['default']
              ?? null;
        if (! $rates) {
            return 0.0;
        }
        return ($in / 1_000_000) * $rates['input'] + ($out / 1_000_000) * $rates['output'];
    }

    private function currentBusinessId(): ?string
    {
        return (Auth::check() && Auth::user()->business_id) ? Auth::user()->business_id : null;
    }
}
