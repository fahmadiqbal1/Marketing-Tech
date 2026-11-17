<?php

namespace App\Services\Social;

use App\Governance\AutonomyPolicy;
use App\Models\ContentCalendar;
use App\Models\ContentComplianceAssessment;
use App\Models\ExecutionReceipt;
use App\Models\Scopes\BusinessScope;
use App\Models\SocialAccount;
use App\Models\SystemEvent;
use App\Services\ComplianceFilterService;
use App\Workflows\ExecutionEnvelope;
use Illuminate\Support\Facades\Log;

/**
 * The single path from an approved calendar entry to a live post.
 *
 * Two defects this class exists to prevent:
 *
 * 1. CROSS-TENANT PUBLISHING. DispatchScheduledPosts resolved the target
 *    account with `SocialAccount::connected()->forPlatform($p)->first()`.
 *    BusinessScope is a deliberate no-op in queue workers (no auth), so that
 *    query returned the first connected account of that platform belonging to
 *    ANY client — one client's post could be published to another client's
 *    account. The account is now resolved strictly within the entry's tenant.
 *
 * 2. DUPLICATE PUBLISHING. The publish call and the "mark it published" write
 *    were not atomic, and the job has tries=3. A crash between them re-ran the
 *    publish. Every attempt now claims a uniquely-keyed ExecutionReceipt first;
 *    a second attempt cannot claim it and refuses to act.
 */
class SocialPublisher
{
    public const OUTCOME_PUBLISHED = 'published';

    public const OUTCOME_SIMULATED = 'simulated';

    public const OUTCOME_DUPLICATE = 'duplicate_skipped';

    public const OUTCOME_UNVERIFIED = 'unverified';

    public const OUTCOME_RATE_LIMIT = 'rate_limited';

    public const OUTCOME_QUOTA = 'quota_exceeded';

    public const OUTCOME_NO_ACCOUNT = 'no_account';

    public const OUTCOME_NO_TENANT = 'no_tenant';

    public const OUTCOME_DISABLED = 'auto_post_disabled';

    public const OUTCOME_POLICY_BLOCKED = 'policy_blocked';

    public const OUTCOME_NOT_APPROVED = 'not_approved';

    public const OUTCOME_COMPLIANCE_BLOCKED = 'compliance_blocked';

    public const OUTCOME_FAILED = 'failed';

    public function __construct(
        private readonly SocialPlatformService $social,
        private readonly AutonomyPolicy $policy,
    ) {}

    /**
     * Attempt to publish one calendar entry.
     *
     * $manual distinguishes an operator's "Publish now" click from the
     * scheduler's unattended dispatch (ADR-0002 point 8) — SOCIAL_AUTO_POST_ENABLED
     * governs whether DispatchScheduledPosts may act *unattended*, not whether
     * an operator can manually advance a fully-approved item they're looking
     * at right now. Before this flag existed, the same check blocked both,
     * so turning auto-post off for safety also silently broke the manual
     * publish button.
     *
     * @return array{outcome: string, reason?: string, retry_after?: int, result?: array, receipt_id?: string}
     */
    public function publishEntry(ContentCalendar $entry, bool $manual = false): array
    {
        if (empty($entry->business_id)) {
            return $this->refuse(
                $entry,
                self::OUTCOME_NO_TENANT,
                'Calendar entry has no business_id — refusing to publish on behalf of an unknown client.'
            );
        }

        // ADR-0002/G2-1: a valid, CURRENT approval must exist before anything
        // reaches a platform — nothing upstream of this call was actually
        // guaranteed to check that. DispatchScheduledPosts happens to only
        // query already-approved rows (scopeScheduledNow()), and the
        // dashboard happens to only show a Publish button on approved items,
        // but neither of those UI/query-level conveniences is enforcement —
        // this endpoint had no server-side check of its own until now.
        // Deliberately NOT routed through refuse(): that marks the row
        // status='failed', which is right for a genuinely broken row (no
        // tenant) but wrong here — an unapproved draft isn't a failure, it's
        // just not ready, and this guard should never fire in normal
        // operation anyway (it's a backstop, not the primary gate).
        if (! in_array($entry->moderation_status, ['approved', 'auto_approved'], true)) {
            $reason = "Cannot publish: moderation_status is '{$entry->moderation_status}', not approved.";
            Log::warning('SocialPublisher refused an unapproved entry', ['entry_id' => $entry->id, 'reason' => $reason]);

            return ['outcome' => self::OUTCOME_NOT_APPROVED, 'reason' => $reason];
        }

        if (! $manual && ! $this->social->autoPostEnabled()) {
            return ['outcome' => self::OUTCOME_DISABLED, 'reason' => 'auto-post disabled (SOCIAL_AUTO_POST_ENABLED=false)'];
        }

        // Per-client policy gate. The platform-wide feature flag above says
        // whether publishing is possible at all; this says whether it is
        // permitted for THIS client right now (autonomy level capped by
        // readiness). A suspended or draft-only client never publishes, even
        // with an approved entry and a healthy account.
        $decision = $this->policy->decideAndRecord(
            business: $entry->business,
            action: AutonomyPolicy::ACTION_CONTENT_PUBLISH,
            context: ['text' => $entry->draft_content, 'platform' => $entry->platform],
            entityId: $entry->id,
            entityType: 'ContentCalendar',
        );

        // isDenied() — deliberately NOT blocksAutonomousExecution().
        //
        // An adversarial audit (2026-08-20) flagged this as a bypass: "blocks
        // only a policy denial, not every policy result that requires human
        // approval". Investigated and REJECTED, with tests proving it. For a
        // client on Approval Required, AutonomyPolicy returns
        // requires_approval with reason "this client is set to Approval
        // Required" — i.e. the CONTENT needs a human sign-off. That sign-off
        // is exactly what the moderation gate ~30 lines above already proves
        // happened (moderation_status IN approved/auto_approved, written only
        // by CalendarApprovalService). Treating requires_approval as a block
        // here would mean an Approval Required client could never publish on
        // schedule even after their operator approved the post — collapsing
        // the autonomy ladder so only Guarded Auto clients can ship anything.
        // Draft Only and Suspended are DENY and are correctly blocked here.
        if ($decision->isDenied()) {
            return ['outcome' => self::OUTCOME_POLICY_BLOCKED, 'reason' => $decision->reason, 'policy' => $decision->toArray()];
        }

        // Compliance must be PROVEN for the content actually about to go out,
        // not assumed from an approval that may predate the current text.
        // ContentComplianceAssessment recorded evidence (ADR-0002/G2-4) but
        // nothing ever read it back at publish time, so an entry could reach
        // a platform with a failed assessment, or none at all. Enforced only
        // for businesses on a real regulated rule pack — for the 'general'
        // domain every regex list is empty, so demanding an assessment there
        // would block existing entries while proving nothing about safety.
        if ($blocked = $this->complianceBlock($entry)) {
            return $blocked;
        }

        if ($decision->needsApproval() && ! $manual && $entry->moderation_status !== 'approved') {
            return [
                'outcome' => self::OUTCOME_POLICY_BLOCKED,
                'reason' => 'Policy requires durable human approval; auto-approval is insufficient.',
                'policy' => $decision->toArray(),
            ];
        }

        $account = $this->resolveAccount($entry);

        if (! $account) {
            return [
                'outcome' => self::OUTCOME_NO_ACCOUNT,
                'reason' => "no connected {$entry->platform} account for this client",
            ];
        }

        $envelope = new ExecutionEnvelope(
            businessId: $entry->business_id,
            campaignId: $entry->campaign_id,
            traceId: $entry->id,
        );

        // Stable across retries of the SAME intended publication: a retry
        // re-derives this exact key and therefore cannot claim it twice.
        $key = $envelope->idempotencyKey('social.publish', [
            $entry->id,
            $account->id,
            optional($entry->scheduled_at)->toIso8601String() ?? 'immediate',
        ]);

        [$receipt, $existing] = ExecutionReceipt::claimOrExisting(
            idempotencyKey: $key,
            kind: ExecutionReceipt::KIND_SOCIAL_PUBLISH,
            businessId: $entry->business_id,
            subjectType: ContentCalendar::class,
            subjectId: $entry->id,
            attributes: [
                'platform' => $entry->platform,
                'account_id' => $account->id,
                'request' => ['title' => $entry->title, 'scheduled_at' => optional($entry->scheduled_at)->toIso8601String()],
            ],
        );

        if ($receipt === null) {
            return $this->handleExistingClaim($entry, $existing);
        }

        // We hold the ExecutionReceipt claim — the actual double-publish
        // guard — so this is purely for visibility (ADR-0002's 'publishing'
        // intermediate state): a crash mid-flight now leaves the row at a
        // distinct, honest 'publishing' rather than a stale 'scheduled' that
        // looks like nothing happened.
        $entry->update(['status' => 'publishing']);

        try {
            $result = $this->social->publishWithRateLimit($account, $entry);
        } catch (\RuntimeException $e) {
            return $this->handlePublishException($entry, $receipt, $e);
        } catch (\Throwable $e) {
            // The call may or may not have landed. Keep the key claimed —
            // blocking a possibly-duplicate post is safer than sending one —
            // and let ReconcileSocialPublishes check platform truth.
            $receipt->fail($e->getMessage());
            $this->markForReconciliation($entry, $e->getMessage());

            return ['outcome' => self::OUTCOME_FAILED, 'reason' => $e->getMessage(), 'receipt_id' => $receipt->id];
        }

        $simulated = (bool) ($result['simulated'] ?? false);

        if ($simulated) {
            $receipt->simulate($result);
        } else {
            $receipt->succeed($result['post_id'] ?? null, $result['url'] ?? null, $result);
        }

        $entry->update([
            'status' => $simulated ? 'simulated' : 'published',
            'published_at' => now(),
            'external_post_id' => $result['post_id'] ?? null,
            'last_error' => null,
        ]);

        return [
            'outcome' => $simulated ? self::OUTCOME_SIMULATED : self::OUTCOME_PUBLISHED,
            'result' => $result,
            'receipt_id' => $receipt->id,
        ];
    }

    /**
     * Resolve the publishing account WITHIN the entry's tenant. Never falls
     * back to another client's account — a missing account is an operator
     * problem, not something to paper over.
     */
    private function resolveAccount(ContentCalendar $entry): ?SocialAccount
    {
        return SocialAccount::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $entry->business_id)
            ->connected()
            ->forPlatform($entry->platform)
            ->orderByDesc('connection_healthy')
            ->first();
    }

    /**
     * Another attempt already owns this key.
     */
    private function handleExistingClaim(ContentCalendar $entry, ?ExecutionReceipt $existing): array
    {
        if (! $existing) {
            // Claim lost to a racing worker that has since rolled back. Safe to
            // leave scheduled — the next tick re-claims cleanly.
            return ['outcome' => self::OUTCOME_DUPLICATE, 'reason' => 'claim raced'];
        }

        if ($existing->status === ExecutionReceipt::STATUS_SUCCEEDED
            || $existing->status === ExecutionReceipt::STATUS_SIMULATED) {
            // Already published; a previous attempt died before updating the row.
            // Heal the calendar from the receipt instead of publishing again.
            $entry->update([
                'status' => $existing->status === ExecutionReceipt::STATUS_SIMULATED ? 'simulated' : 'published',
                'published_at' => $existing->occurred_at ?? now(),
                'external_post_id' => $existing->external_id,
                'last_error' => null,
            ]);

            Log::info('SocialPublisher: healed calendar entry from existing receipt', [
                'entry_id' => $entry->id,
                'receipt_id' => $existing->id,
            ]);

            return ['outcome' => self::OUTCOME_DUPLICATE, 'reason' => 'already published', 'receipt_id' => $existing->id];
        }

        // in_flight or failed — we cannot know whether the platform received it.
        $this->markForReconciliation($entry, "Publish attempt {$existing->status}; awaiting reconciliation.");

        return ['outcome' => self::OUTCOME_UNVERIFIED, 'reason' => "prior attempt {$existing->status}", 'receipt_id' => $existing->id];
    }

    /**
     * RATE_LIMITED / DAILY_QUOTA_EXCEEDED are raised BEFORE the API call, so the
     * key is released and a later run may claim it again.
     */
    private function handlePublishException(ContentCalendar $entry, ExecutionReceipt $receipt, \RuntimeException $e): array
    {
        $message = $e->getMessage();

        if (str_starts_with($message, 'RATE_LIMITED:')) {
            $receipt->fail($message, releaseKey: true);
            $this->releaseForRetry($entry, $message);

            return [
                'outcome' => self::OUTCOME_RATE_LIMIT,
                'reason' => $message,
                'retry_after' => (int) substr($message, strlen('RATE_LIMITED:')),
            ];
        }

        if (str_starts_with($message, 'DAILY_QUOTA_EXCEEDED:')) {
            $receipt->fail($message, releaseKey: true);
            $this->releaseForRetry($entry, $message);

            return ['outcome' => self::OUTCOME_QUOTA, 'reason' => $message];
        }

        $receipt->fail($message);
        $this->markForReconciliation($entry, $message);

        return ['outcome' => self::OUTCOME_FAILED, 'reason' => $message, 'receipt_id' => $receipt->id];
    }

    /**
     * Refuse to publish regulated content without a current, passing
     * compliance assessment for the EXACT text about to go out.
     *
     * Returns a refusal payload, or null when publishing may proceed.
     *
     * Scope: only businesses whose compliance_domain is a real regulated
     * rule pack. The 'general' domain has empty regex lists and no LLM
     * instructions — an assessment there proves nothing, and requiring one
     * would block every pre-existing entry for no safety gain. For a
     * regulated tenant (e.g. healthcare_pk / PMC) this fails CLOSED: no
     * assessment, a stale one, a failed one, or an indeterminate one (the
     * LLM-outage case ComplianceFilterService deliberately surfaces rather
     * than silently degrading to regex-only) all stop the publish.
     */
    private function complianceBlock(ContentCalendar $entry): ?array
    {
        $domain = (string) ($entry->business?->settings['compliance_domain'] ?? 'general');

        if ($domain === 'general') {
            return null;
        }

        $payload = ComplianceFilterService::publicationText(
            $entry->draft_content,
            $entry->hashtags,
        );
        $hash = hash('sha256', $payload);

        // Bound by BOTH the exact text (hash) and the current rule pack — an
        // assessment judged against since-changed rules is not proof under
        // the rules in force now.
        $assessment = ContentComplianceAssessment::withoutGlobalScopes()
            ->where('content_calendar_id', $entry->id)
            ->where('content_hash', $hash)
            ->where('rule_pack_version', ComplianceFilterService::RULE_PACK_VERSION)
            ->where('domain', $domain)
            ->latest('created_at')
            ->first();

        if (! $assessment) {
            $reason = 'Cannot publish regulated content: no compliance assessment exists for the current text under the current rule pack.';
        } elseif ($assessment->indeterminate) {
            $reason = 'Cannot publish regulated content: the compliance check could not be completed (indeterminate).';
        } elseif (! $assessment->passed) {
            $reason = "Cannot publish regulated content: compliance assessment failed (severity: {$assessment->severity}).";
        } else {
            return null;
        }

        Log::warning('SocialPublisher refused on compliance', [
            'entry_id' => $entry->id,
            'domain' => $domain,
            'reason' => $reason,
        ]);

        SystemEvent::emit(
            type: 'social.compliance_blocked',
            message: "Publish blocked for \"{$entry->title}\" — {$reason}",
            severity: 'error',
            source: 'social',
            entityId: $entry->id,
            entityType: 'ContentCalendar',
            businessId: $entry->business_id,
        );

        return ['outcome' => self::OUTCOME_COMPLIANCE_BLOCKED, 'reason' => $reason];
    }

    /**
     * Restore a calendar entry to schedulable state after a publish attempt
     * that should be RETRIED, not treated as permanently failed. CAS-guarded
     * — only transitions FROM 'publishing'; a row already moved on to a
     * different state (reconciliation found it live, or a separate attempt
     * already advanced it) is left alone rather than clobbered.
     *
     * publishEntry() sets status='publishing' the instant it holds a claim
     * (ADR-0002's honest intermediate state) — but 3 separate call sites
     * released the ExecutionReceipt claim on a "retry this" decision
     * WITHOUT ever restoring this column: this method (rate-limit/quota
     * here), ReconcileSocialPublishes's not-found-on-platform path, and
     * OperationsController's manual operator release. Since
     * scopeScheduledNow() requires status='scheduled' strictly, a
     * rate-limited or quota-blocked post stayed stuck at 'publishing'
     * forever, silently — retry_count/last_error kept updating as if a
     * retry were imminent that could never actually fire, because the row
     * had permanently fallen out of the scheduler's own query. Found live
     * via adversarial audit, 2026-08-20.
     */
    public function releaseForRetry(ContentCalendar $entry, string $reason): bool
    {
        $affected = ContentCalendar::withoutGlobalScopes()
            ->where('id', $entry->id)
            ->where('status', 'publishing')
            ->update(['status' => 'scheduled', 'last_error' => substr($reason, 0, 500)]);

        return $affected > 0;
    }

    private function markForReconciliation(ContentCalendar $entry, string $reason): void
    {
        $meta = $entry->metadata ?? [];
        $meta['needs_reconciliation'] = [
            'reason' => substr($reason, 0, 500),
            'at' => now()->toIso8601String(),
        ];
        $entry->update(['metadata' => $meta]);
    }

    private function refuse(ContentCalendar $entry, string $outcome, string $reason): array
    {
        // Query-builder update, not $entry->update() — the NO_TENANT case
        // passes an $entry whose business_id was nulled out in memory (never
        // persisted; content_calendar.business_id is NOT NULL at the DB
        // level since Gate 1). $entry->update() saves every dirty attribute
        // on the model, not just the ones passed in, so it would try to
        // persist that in-memory null business_id too and throw a NOT NULL
        // violation from inside the very refusal path meant to handle this
        // gracefully. Found 2026-08-20 running the suite for real.
        ContentCalendar::withoutGlobalScopes()
            ->where('id', $entry->id)
            ->update(['status' => 'failed', 'last_error' => $reason]);

        // NOTE: SystemEvent has no `level` column — it is `severity`, and it is
        // not mass-assignable under that name. Callers using ['level' => 'error']
        // were silently writing severity='info', so SupervisorService's
        // error-severity alert sweep never saw failed posts. Always use emit().
        SystemEvent::emit(
            type: 'social.publish_refused',
            message: "Publish refused: {$reason}",
            severity: 'error',
            source: 'social',
            entityId: $entry->id,
            entityType: 'ContentCalendar',
            businessId: $entry->business_id,
        );

        Log::error('SocialPublisher refused to publish', ['entry_id' => $entry->id, 'reason' => $reason]);

        return ['outcome' => $outcome, 'reason' => $reason];
    }
}
