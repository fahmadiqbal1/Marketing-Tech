<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\JobPosting;
use App\Services\Hiring\HiringApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Gate 8 (adversarial audit, 2026-08-20): Telegram hiring approval dropped
 * tenant identity entirely. HiringApprovalService::approve() created
 * JobPosting::create() with no business_id at all — landing null in the
 * webhook-callback context (BusinessScope's auth()-based auto-stamp never
 * fires there) — which made the posting invisible to the very tenant's own
 * public careers page query, while the bot told the owner "it's now live".
 */
class TelegramTenantPropagationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Each test reaches the bot (approval/regeneration messages), so
        // TelegramBotService::apiCall() (app/Services/Telegram/TelegramBotService.php:1689-1706)
        // posts to api.telegram.org and returns $response->json(). Fake it so
        // the guard's exception is not retried and swallowed there.
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200)]);
    }

    public function test_approving_a_job_post_draft_creates_a_posting_visible_on_that_tenants_careers_page(): void
    {
        $business = Business::factory()->create(['slug' => 'aviva-test-' . uniqid()]);

        Cache::put('pending_job_post:job-1', [
            'brief' => [
                'title' => 'Dental Hygienist', 'department' => 'Clinical',
                'level' => 'mid', 'location' => 'Faisalabad', 'employment_type' => 'full_time',
                'requirements' => [], 'nice_to_have' => [], 'salary_range' => null,
            ],
            'description'  => 'A full job description.',
            'chat_id'      => 555,
            'business_id'  => $business->id,
        ], now()->addHour());

        app(HiringApprovalService::class)->approve('job-1', 555, 999);

        $posting = JobPosting::withoutGlobalScopes()->where('title', 'Dental Hygienist')->first();
        $this->assertNotNull($posting);
        $this->assertSame($business->id, $posting->business_id);

        // The exact query CareersController::renderIndex() runs for this
        // tenant's public page — this is the real regression proof, not just
        // "the column got set".
        $visible = JobPosting::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('status', 'active')
            ->pluck('title');
        $this->assertTrue($visible->contains('Dental Hygienist'), 'Posting must be visible on the tenant\'s own careers page.');
    }

    public function test_approving_a_draft_with_no_business_id_refuses_rather_than_creating_an_orphan_posting(): void
    {
        Cache::put('pending_job_post:job-2', [
            'brief' => ['title' => 'Orphan Role', 'department' => 'X', 'level' => 'mid', 'location' => 'X', 'employment_type' => 'full_time', 'requirements' => [], 'nice_to_have' => [], 'salary_range' => null],
            'description' => 'x',
            'chat_id'     => 555,
            // no business_id — simulates a pre-fix cached draft
        ], now()->addHour());

        app(HiringApprovalService::class)->approve('job-2', 555, 999);

        $this->assertDatabaseMissing('job_postings', ['title' => 'Orphan Role']);
    }

    public function test_regenerate_carries_business_id_forward_into_the_redispatched_job(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $business = Business::factory()->create();
        Cache::put('pending_job_post:job-3', [
            'brief'                => ['title' => 'X'],
            'description'          => 'x',
            'chat_id'              => 555,
            'original_instruction' => 'hire a nurse',
            'business_id'          => $business->id,
        ], now()->addHour());

        app(HiringApprovalService::class)->regenerate('job-3', 555, 999);

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ProcessHiringRequest::class, function ($job) use ($business) {
            $ref = new \ReflectionProperty($job, 'businessId');
            $ref->setAccessible(true);
            return $ref->getValue($job) === $business->id;
        });
    }
}
