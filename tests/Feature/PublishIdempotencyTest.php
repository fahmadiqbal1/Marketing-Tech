<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\ExecutionReceipt;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Social\SocialPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "All irreversible tools use idempotency keys and return durable receipts."
 *
 * The hazard: DispatchScheduledPosts has tries=3 and the publish call was not
 * atomic with the "mark it published" write. A crash in between re-published
 * the post on retry.
 */
class PublishIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        // Must clear the readiness gate: an unconfigured client is capped at
        // Draft Only and AutonomyPolicy refuses to publish for it at all.
        $this->business = $this->makePublishReady(Business::factory()->create());

        // Dry-run keeps the platform driver out of it; the claim/receipt path
        // under test is identical either way.
        config([
            'services.social.auto_post_enabled' => true,
            'services.social.dry_run'           => true,
        ]);

        SocialAccount::create([
            'business_id'  => $this->business->id,
            'platform'     => 'instagram',
            'handle'       => 'client',
            'access_token' => 'token',
            'is_connected' => true,
        ]);
    }

    private function makeEntry(): ContentCalendar
    {
        return ContentCalendar::create([
            'business_id'       => $this->business->id,
            'title'             => 'Launch post',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Hello world',
            'status'            => 'scheduled',
            'moderation_status' => 'approved',
            'scheduled_at'      => now()->subMinute(),
        ]);
    }

    public function test_first_publish_settles_a_receipt(): void
    {
        $entry = $this->makeEntry();

        $outcome = app(SocialPublisher::class)->publishEntry($entry);

        $this->assertSame(SocialPublisher::OUTCOME_SIMULATED, $outcome['outcome']);
        // A dry-run publish is recorded as 'simulated', never collapsed into
        // 'published' — see the 2026-08-19 fix to SocialPublisher::publishEntry().
        $this->assertSame('simulated', $entry->fresh()->status);

        $receipt = ExecutionReceipt::where('subject_id', $entry->id)->firstOrFail();
        $this->assertTrue($receipt->isSettled());
        $this->assertSame($this->business->id, $receipt->business_id);
    }

    public function test_replaying_the_same_publish_does_not_send_twice(): void
    {
        $entry = $this->makeEntry();
        $publisher = app(SocialPublisher::class);

        $publisher->publishEntry($entry);
        $second = $publisher->publishEntry($entry->fresh());

        $this->assertSame(SocialPublisher::OUTCOME_DUPLICATE, $second['outcome']);
        $this->assertSame(1, ExecutionReceipt::where('subject_id', $entry->id)->count());
    }

    public function test_crash_after_publish_is_healed_from_the_receipt_not_republished(): void
    {
        $entry = $this->makeEntry();

        app(SocialPublisher::class)->publishEntry($entry);

        // Simulate the worker dying right after the platform call: the receipt
        // is settled but the calendar row never got its update.
        $entry->forceFill([
            'status'           => 'scheduled',
            'published_at'     => null,
            'external_post_id' => null,
        ])->saveQuietly();

        $outcome = app(SocialPublisher::class)->publishEntry($entry->fresh());

        $this->assertSame(SocialPublisher::OUTCOME_DUPLICATE, $outcome['outcome']);
        // Healed from a simulated receipt — see handleExistingClaim()'s
        // 2026-08-19 fix, which previously healed every settled receipt
        // (real or simulated) to 'published'.
        $this->assertSame('simulated', $entry->fresh()->status);
        $this->assertSame(1, ExecutionReceipt::where('subject_id', $entry->id)->count());
    }

    public function test_an_unsettled_prior_attempt_is_held_for_reconciliation_not_retried(): void
    {
        $entry = $this->makeEntry();

        // A previous attempt claimed the key and never reported back.
        $account  = SocialAccount::where('business_id', $this->business->id)->firstOrFail();
        $envelope = new \App\Workflows\ExecutionEnvelope(
            businessId: $entry->business_id,
            campaignId: $entry->campaign_id,
            traceId:    $entry->id,
        );

        ExecutionReceipt::claim(
            $envelope->idempotencyKey('social.publish', [
                $entry->id,
                $account->id,
                $entry->scheduled_at->toIso8601String(),
            ]),
            ExecutionReceipt::KIND_SOCIAL_PUBLISH,
            $entry->business_id,
            ContentCalendar::class,
            $entry->id,
        );

        $outcome = app(SocialPublisher::class)->publishEntry($entry);

        $this->assertSame(SocialPublisher::OUTCOME_UNVERIFIED, $outcome['outcome']);
        $this->assertNotSame('published', $entry->fresh()->status);
        $this->assertNotNull($entry->fresh()->metadata['needs_reconciliation'] ?? null);
    }

    public function test_duplicate_claim_does_not_poison_an_open_transaction(): void
    {
        // Postgres aborts the whole transaction on a failed statement; the claim
        // has to be savepointed or any caller holding a transaction breaks.
        \Illuminate\Support\Facades\DB::transaction(function () {
            $first = ExecutionReceipt::claim('dup-key', ExecutionReceipt::KIND_SOCIAL_PUBLISH, $this->business->id);
            $this->assertNotNull($first);

            $second = ExecutionReceipt::claim('dup-key', ExecutionReceipt::KIND_SOCIAL_PUBLISH, $this->business->id);
            $this->assertNull($second);

            // The transaction must still be usable.
            $this->assertSame(1, ExecutionReceipt::where('idempotency_key', 'dup-key')->count());
        });
    }

    public function test_rate_limit_releases_the_key_so_a_later_run_can_retry(): void
    {
        $receipt = ExecutionReceipt::claim('rl-key', ExecutionReceipt::KIND_SOCIAL_PUBLISH, $this->business->id);
        $receipt->fail('RATE_LIMITED:60', releaseKey: true);

        $this->assertSame(0, ExecutionReceipt::where('idempotency_key', 'rl-key')->count());
        $this->assertNotNull(
            ExecutionReceipt::claim('rl-key', ExecutionReceipt::KIND_SOCIAL_PUBLISH, $this->business->id)
        );
    }

    // ── Publish-retry stranding (adversarial audit, 2026-08-20) ──────────
    //
    // publishEntry() sets status='publishing' the instant it holds a claim.
    // Three paths released the ExecutionReceipt on a "retry this" decision
    // WITHOUT restoring that column: rate-limit/quota in
    // handlePublishException(), ReconcileSocialPublishes' not-found path, and
    // OperationsController's manual operator release. Since
    // scopeScheduledNow() requires status='scheduled' strictly, the entry
    // fell permanently out of the scheduler's own query — a released claim
    // that could never actually be retried. The test above proves the RECEIPT
    // is reusable; these prove the ENTRY is too, which is what actually
    // decides whether the post ever goes out.

    public function test_releasing_for_retry_restores_a_publishing_entry_to_schedulable(): void
    {
        $entry = $this->makeEntry();
        $entry->update(['status' => 'publishing']);

        $this->assertCount(0, ContentCalendar::scheduledNow()->get(), 'sanity: publishing is not schedulable');

        $released = app(SocialPublisher::class)->releaseForRetry($entry, 'RATE_LIMITED:60');

        $this->assertTrue($released);
        $this->assertSame('scheduled', $entry->fresh()->status);
        $this->assertCount(1, ContentCalendar::scheduledNow()->get(), 'entry must be back in the scheduler queue');
    }

    public function test_releasing_for_retry_never_clobbers_an_entry_that_already_moved_on(): void
    {
        // CAS guard: reconciliation may have already found the post live and
        // marked it published. A late "release for retry" must not drag that
        // back to scheduled and cause a duplicate post.
        $entry = $this->makeEntry();
        $entry->update(['status' => 'published']);

        $released = app(SocialPublisher::class)->releaseForRetry($entry, 'late release');

        $this->assertFalse($released);
        $this->assertSame('published', $entry->fresh()->status);
    }

    public function test_operator_claim_release_returns_the_entry_to_the_scheduler(): void
    {
        $entry = $this->makeEntry();
        $entry->update(['status' => 'publishing']);

        $receipt = ExecutionReceipt::claim(
            'op-release-key',
            ExecutionReceipt::KIND_SOCIAL_PUBLISH,
            $this->business->id,
            ContentCalendar::class,
            $entry->id,
        );

        $admin = User::factory()->create(['business_id' => $this->business->id]);

        $this->actingAs($admin)
            ->postJson("/dashboard/api/exceptions/receipts/{$receipt->id}/release")
            ->assertSuccessful();

        $this->assertSame('scheduled', $entry->fresh()->status);
        $this->assertCount(1, ContentCalendar::scheduledNow()->get());
    }

    public function test_auto_post_disabled_never_claims_a_receipt(): void
    {
        config(['services.social.auto_post_enabled' => false]);

        $entry   = $this->makeEntry();
        $outcome = app(SocialPublisher::class)->publishEntry($entry);

        $this->assertSame(SocialPublisher::OUTCOME_DISABLED, $outcome['outcome']);
        $this->assertSame(0, ExecutionReceipt::count());
    }
}
