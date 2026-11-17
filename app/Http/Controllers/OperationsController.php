<?php

namespace App\Http\Controllers;

use App\Agents\AgentOrchestrator;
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
use App\Services\Social\SocialPublisher;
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
            'breakers' => $this->breakers(),
            'unverified_posts' => $this->unverifiedPosts(),
            'stuck_tasks' => $this->stuckTasks(),
            'failed_workflows' => $this->failedWorkflows(),
            'dead_letters' => $this->deadLetters(),
            'failed_queue_jobs' => $this->failedQueueJobs(),
            'generated_at' => now()->toIso8601String(),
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
                    'scope' => $b['scope'],
                    'tool' => $parts[0] ?? $b['scope'],
                    'tenant' => ($parts[1] ?? '*') === '*' ? null : $parts[1],
                    'target' => ($parts[2] ?? '*') === '*' ? null : $parts[2],
                    'state' => $b['state'],
                    'last_error' => $b['last_error'],
                    'opens' => $b['consecutive_opens'],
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
            'title' => $entries[$r->subject_id]->title ?? '(entry removed)',
            'platform' => $r->platform,
            'status' => $r->status,
            'error' => $r->error,
            'age_min' => (int) $r->updated_at->diffInMinutes(now()),
            'entry_id' => $r->subject_id,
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
            ->filter(fn (WorkflowTask $t) => $t->started_at->addSeconds($t->effectiveTimeoutSeconds())->isPast())
            ->map(fn (WorkflowTask $t) => [
                'task_id' => $t->id,
                'workflow_id' => $t->workflow_id,
                'name' => $t->name,
                'agent_type' => $t->agent_type,
                'running_for' => (int) $t->started_at->diffInMinutes(now()),
                'timeout_s' => $t->effectiveTimeoutSeconds(),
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
                'id' => $w->id,
                'name' => $w->name,
                'type' => $w->type,
                'error' => $w->error_message,
                'retries' => "{$w->retry_count}/{$w->max_retries}",
                'exhausted' => $w->retry_count >= $w->max_retries,
                'failed_at' => optional($w->updated_at)->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Agents that burned their whole step budget without reaching an answer.
     * Real inbox (Gate 3, G3-3): status + operator actions, not just a
     * tombstone. business_id is read from the dead-letter row itself (backed
     * up by an agent_jobs join for pre-migration rows that predate that
     * column) so tenant scoping doesn't depend on the AgentJob row surviving.
     */
    private function deadLetters(): array
    {
        $rows = DB::table('agent_dead_letters')
            ->where('status', 'open')
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        $jobs = AgentJob::withoutGlobalScope(BusinessScope::class)
            ->whereIn('id', $rows->pluck('agent_job_id')->filter())
            ->get()
            ->keyBy('id');

        $tenant = auth()->user()?->business_id;
        $isAdmin = (bool) auth()->user()?->isSuperAdmin();

        return $rows
            ->filter(function ($r) use ($jobs, $isAdmin, $tenant) {
                $businessId = $r->business_id ?? ($jobs[$r->agent_job_id]->business_id ?? null);

                return $isAdmin || $businessId === $tenant;
            })
            ->map(function ($r) use ($jobs) {
                $context = $r->context ? json_decode($r->context, true) : [];

                return [
                    'id' => $r->id,
                    'agent_job_id' => $r->agent_job_id,
                    'agent_type' => $r->agent_type,
                    'reason' => $r->reason,
                    'last_step' => $r->last_step,
                    'instruction' => $context['instruction'] ?? ($jobs[$r->agent_job_id]->short_description ?? null),
                    'status' => $r->status,
                    'at' => $r->created_at,
                ];
            })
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
            tool: $parts[0] ?? '',
            tenant: ($parts[1] ?? '*') === '*' ? null : $parts[1],
            target: ($parts[2] ?? '*') === '*' ? null : $parts[2],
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
            type: 'circuit_breaker.reset',
            message: "Circuit breaker manually reset: {$validated['scope']}",
            severity: 'info',
            source: 'operator',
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
                // Restore status='scheduled' too, or a rate-limited/quota-
                // stuck entry stays permanently invisible to
                // scopeScheduledNow() even after the operator explicitly
                // released it for retry. Found live via adversarial audit,
                // 2026-08-20.
                app(SocialPublisher::class)->releaseForRetry(
                    $entry, 'Claim released by operator for retry.'
                );

                $meta = $entry->metadata ?? [];
                unset($meta['needs_reconciliation']);
                $entry->update(['metadata' => $meta, 'last_error' => null]);
            }
        }

        SystemEvent::emit(
            type: 'social.claim_released',
            message: "Publish claim released by operator for retry (receipt {$id}).",
            severity: 'warning',
            source: 'operator',
            entityId: $subjectId,
            entityType: 'ContentCalendar',
        );

        return response()->json(['released' => true]);
    }

    /**
     * Find one open, tenant-scoped dead letter, or a 404/409 JsonResponse to
     * return immediately. Shared by all 3 dead-letter actions below.
     */
    private function findOpenDeadLetter(string $id): \stdClass|JsonResponse
    {
        $tenant = auth()->user()?->business_id;
        $isAdmin = (bool) auth()->user()?->isSuperAdmin();

        $row = DB::table('agent_dead_letters')->where('id', $id)->first();

        if (! $row) {
            return response()->json(['error' => 'Dead letter not found.'], 404);
        }

        if (! $isAdmin && $row->business_id !== $tenant) {
            return response()->json(['error' => 'Dead letter not found.'], 404);
        }

        if ($row->status !== 'open') {
            return response()->json(['error' => "Already {$row->status} — nothing to do."], 409);
        }

        return $row;
    }

    /**
     * Re-dispatch a fresh AgentJob from the dead letter's captured context —
     * a new job, not a resurrection of the old one (that AgentJob already
     * failed and stays failed as the historical record).
     */
    public function apiRetryDeadLetter(string $id): JsonResponse
    {
        $row = $this->findOpenDeadLetter($id);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        if (empty($row->business_id)) {
            return response()->json(['error' => 'This dead letter predates tenant capture and cannot be auto-retried — resolve or abandon it instead.'], 422);
        }

        $context = $row->context ? json_decode($row->context, true) : [];

        $claimed = DB::table('agent_dead_letters')
            ->where('id', $id)
            ->where('status', 'open')
            ->update([
                'status' => 'retried',
                'resolved_by' => auth()->user()?->email ?? 'operator',
                'resolved_at' => now(),
            ]);
        if ($claimed === 0) {
            return response()->json(['error' => 'Another operator already acted on this dead letter.'], 409);
        }

        try {
            $job = app(AgentOrchestrator::class)->dispatch(
                agentType: $row->agent_type,
                instruction: (string) ($context['instruction'] ?? ''),
                chatId: (int) ($context['chat_id'] ?? 0),
                userId: (int) ($context['user_id'] ?? 0),
                businessId: $row->business_id,
            );
        } catch (\Throwable $e) {
            DB::table('agent_dead_letters')->where('id', $id)->where('status', 'retried')->update([
                'status' => 'open', 'resolved_by' => null, 'resolved_at' => null,
                'resolution_note' => 'Retry dispatch failed: '.mb_substr($e->getMessage(), 0, 800),
            ]);
            throw $e;
        }

        SystemEvent::emit(
            type: 'dead_letter.retried',
            message: "Dead letter {$id} retried by operator as new job {$job->id}.",
            severity: 'info',
            source: 'operator',
            entityId: $job->id,
            entityType: 'AgentJob',
            businessId: $row->business_id,
        );

        return response()->json(['retried' => true, 'new_agent_job_id' => $job->id]);
    }

    public function apiResolveDeadLetter(Request $request, string $id): JsonResponse
    {
        return $this->settleDeadLetter($request, $id, 'resolved');
    }

    public function apiAbandonDeadLetter(Request $request, string $id): JsonResponse
    {
        return $this->settleDeadLetter($request, $id, 'abandoned');
    }

    private function settleDeadLetter(Request $request, string $id, string $status): JsonResponse
    {
        $row = $this->findOpenDeadLetter($id);
        if ($row instanceof JsonResponse) {
            return $row;
        }

        $validated = $request->validate(['note' => 'nullable|string|max:1000']);

        $settled = DB::table('agent_dead_letters')->where('id', $id)->where('status', 'open')->update([
            'status' => $status,
            'resolved_by' => auth()->user()?->email ?? 'operator',
            'resolved_at' => now(),
            'resolution_note' => $validated['note'] ?? null,
        ]);
        if ($settled === 0) {
            return response()->json(['error' => 'Another operator already acted on this dead letter.'], 409);
        }

        SystemEvent::emit(
            type: "dead_letter.{$status}",
            message: "Dead letter {$id} marked {$status} by operator.".(isset($validated['note']) ? " Note: {$validated['note']}" : ''),
            severity: 'info',
            source: 'operator',
            entityId: $row->agent_job_id,
            entityType: 'AgentJob',
            businessId: $row->business_id,
        );

        return response()->json([$status => true]);
    }
}
