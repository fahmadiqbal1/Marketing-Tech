<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Campaign;
use App\Models\Scopes\BusinessScope;
use App\Models\SystemEvent;
use App\Outcomes\AttributionModel;
use App\Outcomes\OutcomeLedger;
use App\Outcomes\OutcomeStage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Reading and writing the outcome ledger.
 *
 * Manual entry exists because the last mile of attribution is usually offline —
 * a clinic knows a patient booked and what it was worth, and no API will tell
 * the platform that. Without a way to enter it, revenue is permanently missing
 * and ROAS can never be computed — exactly the gap the audit describes.
 */
class OutcomeController extends Controller
{
    public function __construct(private readonly OutcomeLedger $ledger) {}

    public function index()
    {
        return view('outcomes');
    }

    private function business(Request $request): ?Business
    {
        return $request->user()?->business;
    }

    // ── Read ──────────────────────────────────────────────────────

    public function apiSummary(Request $request): JsonResponse
    {
        $business = $this->business($request);

        if (! $business) {
            return response()->json(['error' => 'No client context.'], 422);
        }

        $validated = $request->validate([
            'from' => 'nullable|date',
            'to'   => 'nullable|date',
        ]);

        $to   = isset($validated['to']) ? Carbon::parse($validated['to'])->endOfDay() : Carbon::now()->endOfDay();
        $from = isset($validated['from']) ? Carbon::parse($validated['from'])->startOfDay() : $to->copy()->subDays(29)->startOfDay();

        return response()->json([
            'summary'   => $this->ledger->rollup($business, $from, $to),
            'campaigns' => $this->ledger->byCampaign($business, $from, $to),
        ]);
    }

    // ── Write ─────────────────────────────────────────────────────

    /**
     * Record an outcome the platform cannot observe for itself — a booking, a
     * sale, its value, or offline spend.
     */
    public function apiRecord(Request $request): JsonResponse
    {
        $business = $this->business($request);

        if (! $business) {
            return response()->json(['error' => 'No client context.'], 422);
        }

        $validated = $request->validate([
            'stage'       => ['required', 'string', \Illuminate\Validation\Rule::in(
                array_column(OutcomeStage::cases(), 'value')
            )],
            'quantity'    => 'nullable|integer|min:1|max:100000',
            'value_usd'   => 'nullable|numeric|min:0|max:100000000',
            'campaign_id' => 'nullable|uuid',
            'occurred_at' => 'nullable|date',
            'note'        => 'nullable|string|max:500',
        ]);

        $stage = OutcomeStage::from($validated['stage']);

        // A campaign link supplied by a human IS a declared attribution — but
        // only for a campaign that belongs to this client.
        $campaignId  = $validated['campaign_id'] ?? null;
        $attribution = AttributionModel::None;

        if ($campaignId) {
            $owns = Campaign::withoutGlobalScope(BusinessScope::class)
                ->where('id', $campaignId)
                ->where('business_id', $business->id)
                ->exists();

            if (! $owns) {
                return response()->json(['error' => 'That campaign does not belong to this client.'], 403);
            }

            $attribution = AttributionModel::Declared;
        }

        $occurredAt = isset($validated['occurred_at'])
            ? Carbon::parse($validated['occurred_at'])
            : Carbon::now();

        $event = $this->ledger->record(
            businessId:  $business->id,
            stage:       $stage,
            occurredAt:  $occurredAt,
            source:      'manual',
            // Manual entries are distinct by construction; a uuid keeps repeat
            // submissions of genuinely separate events from colliding.
            dedupeKey:   'manual:' . Str::uuid(),
            quantity:    (int) ($validated['quantity'] ?? 1),
            valueUsd:    isset($validated['value_usd']) ? (float) $validated['value_usd'] : null,
            attribution: $attribution,
            campaignId:  $campaignId,
            sourceRef:   $request->user()?->email,
            metadata:    array_filter(['note' => $validated['note'] ?? null]),
        );

        SystemEvent::emit(
            type:       'outcomes.manual_entry',
            message:    sprintf(
                '%s recorded %s%s by %s.',
                $business->name,
                $stage->label(),
                isset($validated['value_usd']) ? ' worth $' . number_format((float) $validated['value_usd'], 2) : '',
                $request->user()?->email ?? 'a user',
            ),
            severity:   'info',
            source:     'reporting',
            entityId:   $campaignId,
            entityType: $campaignId ? 'Campaign' : null,
        );

        return response()->json(['recorded' => true, 'id' => $event?->id], 201);
    }
}
