<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateWeeklyReviews;
use App\Models\OperatingReview;
use App\Models\Scopes\BusinessScope;
use App\Models\SystemEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The weekly operating review — the agency's client-facing deliverable and the
 * natural home for the operator's strategic judgment.
 *
 * Clients see their own reviews (BusinessScope). The operator also sees the
 * portfolio roll-up (business_id = NULL), which superadmins reach because
 * BusinessScope is a no-op for them.
 */
class ReviewController extends Controller
{
    public function index()
    {
        return view('reviews');
    }

    public function apiIndex(Request $request): JsonResponse
    {
        $isAdmin = (bool) $request->user()?->isSuperAdmin();

        $query = OperatingReview::query()
            ->with('business')
            ->orderByDesc('period_start');

        // A client must never see the cross-client roll-up.
        if (! $isAdmin) {
            $query->whereNotNull('business_id');
        }

        $reviews = $query->limit(40)->get();

        return response()->json([
            'reviews' => $reviews->map(fn (OperatingReview $r) => [
                'id'              => $r->id,
                'is_portfolio'    => $r->isPortfolio(),
                'client'          => $r->business?->name,
                'period'          => $r->label(),
                'period_start'    => $r->period_start->toDateString(),
                'status'          => $r->status,
                'headline'        => $r->headline,
                'data'            => $r->data,
                'recommendations' => $r->recommendations,
                'operator_notes'  => $r->operator_notes,
                'generated_at'    => optional($r->generated_at)->toIso8601String(),
            ])->values()->all(),
            'can_generate' => $isAdmin,
        ]);
    }

    /** Operator annotation — the human judgment the numbers cannot supply. */
    public function apiAnnotate(Request $request, string $id): JsonResponse
    {
        $validated = $request->validate([
            'operator_notes' => 'nullable|string|max:10000',
            'status'         => 'nullable|in:draft,final',
        ]);

        $review = OperatingReview::find($id);

        if (! $review) {
            return response()->json(['error' => 'Review not found.'], 404);
        }

        // Only the operator may sign a review off as final / annotate the roll-up.
        if (($review->isPortfolio() || ($validated['status'] ?? null) === OperatingReview::STATUS_FINAL)
            && ! $request->user()?->isSuperAdmin()) {
            return response()->json(['error' => 'Only an operator can sign off a review.'], 403);
        }

        $review->update(array_filter([
            'operator_notes' => $validated['operator_notes'] ?? null,
            'status'         => $validated['status'] ?? null,
        ], fn ($v) => $v !== null));

        if (($validated['status'] ?? null) === OperatingReview::STATUS_FINAL) {
            SystemEvent::emit(
                type:       'reporting.review_signed_off',
                message:    'Operating review signed off for ' . ($review->business?->name ?? 'the portfolio') . ' (' . $review->label() . ')',
                severity:   'info',
                source:     'operator',
                entityId:   $review->id,
                entityType: 'OperatingReview',
            );
        }

        return response()->json(['saved' => true, 'status' => $review->fresh()->status]);
    }

    /** Regenerate on demand instead of waiting for Monday. */
    public function apiGenerate(Request $request): JsonResponse
    {
        if (! $request->user()?->isSuperAdmin()) {
            return response()->json(['error' => 'Operator only.'], 403);
        }

        $validated = $request->validate(['period_start' => 'nullable|date']);

        GenerateWeeklyReviews::dispatch($validated['period_start'] ?? null);

        return response()->json(['dispatched' => true]);
    }
}
