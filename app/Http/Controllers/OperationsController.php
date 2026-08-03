<?php

namespace App\Http\Controllers;

use App\Jobs\ReconcileSocialPublishes;
use App\Models\AgentJob;
use App\Models\ContentCalendar;
use App\Models\ExecutionReceipt;
use App\Models\Scopes\BusinessScope;
use App\Models\SystemEvent;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\Reliability\BreakerScope;
use App\Services\Reliability\CircuitBreaker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The exception queue.
 *
 * Launch-readiness required "dead letters and partial failures recoverable from
 * ONE operator screen" and "circuit breakers scoped and OBSERVABLE". Before
 * this, stuck workflows lived on /workflows, dead letters only in a table
 * nothing rendered, breaker state only in a cache key, and unverified publishes
 * nowhere at all.
 *
 * Everything here is tenant-scoped through the normal global scope; a superadmin
 * sees the whole portfolio.
 */
class OperationsController extends Controller
{
    public function index()
    {
        return view('operations');
    }

    public function apiExceptions(Request $request): JsonResponse
    {
        return response()->json([
            'breakers'          => $this->breakers(),
            'unverified_posts'  => $this->unverifiedPosts(),
            'stuck_tasks'       => $this->stuckTasks(),
            'failed_workflows'  => $this->failedWorkflows(),
            'dead_letters'      => $this->deadLetters(),
            'failed_queue_jobs' => $this->failedQueueJobs(),
            'generated_at'      => now()->toIso8601String(),
        ]);
    }

    // ── Sections ──────────────────────────────────────────────────

    /** Open / half-open circuit breakers, most recently changed first. */
    private function breakers(): array
    {
        $tenant = auth()->user()?->business_id;
        $isAdmin = (bool) auth()->user()?->isSuperAdmin();

        return collect(app(CircuitBreaker::class)->snapshot())
            ->filter(fn ($b) => $b['state'] !== CircuitBreaker::CLOSED)
            // scope key format: tool|tenant|target|operation
            ->filter(function ($b) use ($tenant, $isAdmin) {
                if ($isAdmin) {
                    return true;
                }
                $parts = explode('|', $b['scope']);

                return ($parts[1] ?? '*') === '*' || ($parts[1] ?? null) === $tenant;
            })
            ->map(function ($b) {
                $parts = explode('|', $b['scope']);

                return [
                    'scope'         => $b['scope'],
                    'tool'          => $parts[0] ?? $b['scope'],
                    'tenant'        => ($parts[1] ?? '*') === '*' ? null : $parts[1],
                    'target'        => ($parts[2] ?? '*') === '*' ? null : $parts[2],
                    'state'         => $b['state'],
                    'last_error'    => $b['last_error'],
                    'opens'         => $b['consecutive_opens'],
                    'next_probe_in' => $b['next_probe_in'],
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Publishes whose outcome we could not confirm. These are deliberately NOT
     * auto-retried — a blind retry risks a duplicate post.
     */
    private function unverifiedPosts(): array
    {
        $receipts = ExecutionReceipt::where('kind', ExecutionReceipt::KIND_SOCIAL_PUBLISH)
            ->whereIn('status', [ExecutionReceipt::STATUS_IN_FLIGHT, ExecutionReceipt::STATUS_FAILED])
            ->when(
                ! auth()->user()?->isSuperAdmin(),
                fn ($q) => $q->where('business_id', auth()->user()?->business_id)
            )
            ->latest('updated_at')
            ->limit(50)
            ->get();

        $entries = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->whereIn('id', $receipts->pluck('subject_id')->filter())
            ->get()
            ->keyBy('id');

        return $receipts->map(fn (ExecutionReceipt $r) => [
            'receipt_id' => $r->id,
            'title'      => $entries[$r->subject_id]->title ?? '(entry removed)',
            'platform'   => $r->platform,
            'status'     => $r->status,
            'error'      => $r->error,
            'age_min'    => (int) $r->updated_at->diffInMinutes(now()),
            'entry_id'   => $r->subject_id,
        ])->values()->all();
    }

    /** Workflow tasks that were dispatched and never reported back. */
    private function stuckTasks(): array
    {
        return WorkflowTask::where('status', 'running')
            ->whereNotNull('started_at')
            ->when(
                ! auth()->user()?->isSuperAdmin(),
                fn ($q) => $q->where('business_id', auth()->user()?->business_id)
            )
            ->get()
            ->filter(fn (WorkflowTask $t) => $t->started_at->addSeconds((int) ($t->timeout_seconds ?: 300))->isPast())
            ->map(fn (WorkflowTask $t) => [
                'task_id'     => $t->id,
                'workflow_id' => $t->workflow_id,
                'name'        => $t->name,
                'agent_type'  => $t->agent_type,
                'running_for' => (int) $t->started_at->diffInMinutes(now()),
                'timeout_s'   => (int) ($t->timeout_seconds ?: 300),
            ])
            ->values()
            ->all();
    }

    private function failedWorkflows(): array
    {
        return Workflow::where('status', Workflow::STATUS_FAILED)
            ->where('updated_at', '>=', now()->subDays(7))
            ->latest('updated_at')
            ->limit(25)
            ->get()
            ->map(fn (Workflow $w) => [
                'id'          => $w->id,
                'name'        => $w->name,
                'type'        => $w->type,
                'error'       => $w->error_message,
                'retries'     => "{$w->retry_count}/{$w->max_retries}",
                'exhausted'   => $w->retry_count >= $w->max_retries,
                'failed_at'   => optional($w->updated_at)->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /** Agents that burned their whole step budget without reaching an answer. */
    private function deadLetters(): array
    {
        $rows = DB::table('agent_dead_letters')
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        $jobs = AgentJob::withoutGlobalScope(BusinessScope::class)
            ->whereIn('id', $rows->pluck('agent_job_id')->filter())
            ->get()
            ->keyBy('id');

        $tenant  = auth()->user()?->business_id;
        $isAdmin = (bool) auth()->user()?->isSuperAdmin();

        return $rows
            ->filter(fn ($r) => $isAdmin || ($jobs[$r->agent_job_id]->business_id ?? null) === $tenant)
            ->map(fn ($r) => [
                'agent_job_id' => $r->agent_job_id,
                'agent_type'   => $r->agent_type,
                'reason'       => $r->reason,
                'last_step'    => $r->last_step,
                'instruction'  => $jobs[$r->agent_job_id]->short_description ?? null,
                'at'           => $r->created_at,
            ])
            ->values()
            ->all();
    }

    private function failedQueueJobs(): int
    {
        try {
            return DB::table('failed_jobs')->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    // ── Actions ───────────────────────────────────────────────────

    /** Operator override: force a circuit breaker closed. */
    public function apiResetBreaker(Request $request): JsonResponse
    {
        $validated = $request->validate(['scope' => 'required|string|max:255']);

        $parts = explode('|', $validated['scope']);
        $scope = new BreakerScope(
            tool:      $parts[0] ?? '',
            tenant:    ($parts[1] ?? '*') === '*' ? null : $parts[1],
            target:    ($parts[2] ?? '*') === '*' ? null : $parts[2],
            operation: ($parts[3] ?? '*') === '*' ? null : $parts[3],
        );

        // A tenant may only reset its own breakers (or a platform-wide one is
        // superadmin-only) — otherwise one client could re-enable a tool that
        // is failing for everybody.
        if (! auth()->user()?->isSuperAdmin()
            && $scope->tenant !== auth()->user()?->business_id) {
            return response()->json(['error' => 'Not permitted for this scope.'], 403);
        }

        app(CircuitBreaker::class)->reset($scope);

        SystemEvent::emit(
            type:     'circuit_breaker.reset',
            message:  "Circuit breaker manually reset: {$validated['scope']}",
            severity: 'info',
            source:   'operator',
        );

        return response()->json(['reset' => true]);
    }

    /** Kick off reconciliation immediately instead of waiting for the schedule. */
    public function apiReconcileNow(): JsonResponse
    {
        ReconcileSocialPublishes::dispatch();

        return response()->json(['dispatched' => true]);
    }

    /**
     * Release a publish claim so the entry can be retried.
     *
     * Deliberately explicit and operator-driven: releasing a key for an attempt
     * that DID reach the platform produces a duplicate post. The UI states this.
     */
    public function apiReleaseReceipt(string $id): JsonResponse
    {
        $receipt = ExecutionReceipt::when(
            ! auth()->user()?->isSuperAdmin(),
            fn ($q) => $q->where('business_id', auth()->user()?->business_id)
        )->find($id);

        if (! $receipt) {
            return response()->json(['error' => 'Receipt not found.'], 404);
        }

        if ($receipt->isSettled()) {
            return response()->json(['error' => 'Receipt is already settled; nothing to release.'], 422);
        }

        $subjectId = $receipt->subject_id;
        $receipt->fail('Claim released by operator for retry.', releaseKey: true);

        if ($subjectId) {
            $entry = ContentCalendar::find($subjectId);
            if ($entry) {
                $meta = $entry->metadata ?? [];
                unset($meta['needs_reconciliation']);
                $entry->update(['metadata' => $meta, 'last_error' => null]);
            }
        }

        SystemEvent::emit(
            type:       'social.claim_released',
            message:    "Publish claim released by operator for retry (receipt {$id}).",
            severity:   'warning',
            source:     'operator',
            entityId:   $subjectId,
            entityType: 'ContentCalendar',
        );

        return response()->json(['released' => true]);
    }
}
