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
