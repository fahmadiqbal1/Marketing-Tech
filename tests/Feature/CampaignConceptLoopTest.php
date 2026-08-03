<?php

namespace Tests\Feature;

use App\Jobs\GenerateCampaignConceptJob;
use App\Models\Campaign;
use App\Models\ContentCalendar;
use App\Services\AI\AiTierService;
use App\Services\BusinessProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Campaign generate→review→act loop (FINAL_PLAN.md C7):
 *   New Campaign (brief + generate=true) → GenerateCampaignConceptJob writes a
 *   full concept → operator reviews → accept (creates pending-moderation
 *   calendar drafts) / improve (feedback + regenerate) / deny (archive).
 */
class CampaignConceptLoopTest extends TestCase
{
    use RefreshDatabase;

    /**
     * What the model now returns: the canonical CampaignBrief shape
     * (App\Briefs\CampaignBrief::jsonSchema()), not the old flat concept.
     */
    private function sampleBrief(): array
    {
        return [
            'objective' => [
                'type'      => 'leads',
                'statement' => 'Generate 50 qualified leads by end of month',
                'target'    => '50 booked consultations by 30 September',
            ],
            'audience' => [
                'description' => 'Local families seeking primary care',
                'insight'     => 'They delay booking because they assume the wait is weeks long.',
            ],
            'offer' => [
                'promise'     => 'Same-week appointments',
                'proof'       => ['Average wait time of 3 days over the last quarter'],
                'constraints' => ['Never promise a specific clinical outcome'],
            ],
            'plan' => [
                'channels'     => ['instagram', 'facebook'],
                'funnel_stage' => 'middle',
                'key_messages' => [
                    'Same-week appointments available',
                    'Full diagnostic services on-site',
                    'Trusted by families across the city',
                ],
            ],
            'deliverables' => [
                'items' => [
                    ['platform' => 'instagram', 'draft' => 'Post one content here.',   'hashtags' => ['health', 'clinic']],
                    ['platform' => 'facebook',  'draft' => 'Post two content here.',   'hashtags' => ['healthcare']],
                    ['platform' => 'twitter',   'draft' => 'Post three content here.', 'hashtags' => ['clinic']],
                ],
                'creative_hypothesis' => 'Naming the actual wait time will beat generic "quality care" messaging.',
            ],
            'commercials' => [
                'schedule_note'   => 'Launch Monday, post 3x/week for 4 weeks',
                'stop_conditions' => ['Stop if cost per lead exceeds $40 after 200 clicks'],
            ],
            'measurement' => [
                'primary_metric'    => 'Booked consultations',
                'guardrail_metrics' => ['Cost per lead', 'Negative comment rate'],
                'source_of_truth'   => 'Clinic booking system',
                'check_in'          => 'Every Monday',
            ],
            'rationale' => 'Leverages existing local trust and same-week availability as the differentiator.',
        ];
    }

    /** The legacy flat concept, for the pre-brief adapter path. */
    private function sampleConcept(): array
    {
        return [
            'objective'  => 'Generate 50 qualified leads by end of month',
            'kpi'        => 'CTR > 2%; kill if < 1% after 2 weeks',
            'audience'   => 'Local families seeking primary care',
            'channels'   => ['instagram', 'facebook'],
            'key_messages' => [
                'Same-week appointments available',
                'Full diagnostic services on-site',
                'Trusted by families across the city',
            ],
            'sample_posts' => [
                ['platform' => 'instagram', 'content' => 'Post one content here.', 'hashtags' => ['health', 'clinic']],
                ['platform' => 'facebook',  'content' => 'Post two content here.', 'hashtags' => ['healthcare']],
                ['platform' => 'twitter',   'content' => 'Post three content here.', 'hashtags' => ['clinic']],
            ],
            'schedule_suggestion' => 'Launch Monday, post 3x/week for 4 weeks',
            'rationale'            => 'Leverages existing local trust and same-week availability as the differentiator.',
        ];
    }

    // ─── POST /dashboard/api/campaigns (generate=true) ───────────────────────

    public function test_generate_true_creates_campaign_in_generating_status_and_dispatches_job(): void
    {
        Bus::fake();

        $response = $this->dashboardPost('/dashboard/api/campaigns', [
            'name'     => 'Spring Push',
            'type'     => 'social',
            'brief'    => 'Fill our appointment calendar for spring',
            'generate' => true,
        ]);

        $response->assertStatus(201)
            ->assertJsonFragment(['status' => 'generating'])
            ->assertJsonFragment(['brief' => 'Fill our appointment calendar for spring']);

        $campaign = Campaign::withoutGlobalScopes()->where('name', 'Spring Push')->firstOrFail();
        Bus::assertDispatched(GenerateCampaignConceptJob::class, fn ($job) => $job->campaignId === $campaign->id);
    }

    public function test_generate_false_still_creates_a_plain_draft_and_does_not_dispatch(): void
    {
        Bus::fake();

        $response = $this->dashboardPost('/dashboard/api/campaigns', [
            'name' => 'Plain Campaign',
            'type' => 'email',
        ]);

        $response->assertStatus(201)->assertJsonFragment(['status' => 'draft']);
        Bus::assertNotDispatched(GenerateCampaignConceptJob::class);
    }

    // ─── GenerateCampaignConceptJob ───────────────────────────────────────────

    public function test_job_success_writes_concept_and_sets_status_review(): void
    {
        $business = $this->dashboardUser()->business;

        $campaign = Campaign::create([
            'business_id' => $business->id,
            'name'        => 'AI Generated Campaign',
            'type'        => 'social',
            'status'      => 'generating',
            'brief'       => 'Bring in new patients this quarter',
        ]);

        $brief = $this->sampleBrief();
        $this->mock(AiTierService::class, function ($mock) use ($brief) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('chat')->once()->andReturn($brief);
        });

        (new GenerateCampaignConceptJob($campaign->id))->handle(
            app(AiTierService::class),
            app(BusinessProfileService::class),
        );

        $fresh = $campaign->fresh();
        $this->assertSame('review', $fresh->status);

        // The canonical typed brief is the source of truth...
        $this->assertSame($brief['objective']['statement'], $fresh->brief_data['objective']['statement']);
        $this->assertSame('50 booked consultations by 30 September', $fresh->brief_data['objective']['target']);
        $this->assertSame(\App\Briefs\CampaignBrief::SCHEMA_VERSION, $fresh->brief_version);

        // ...and `concept` is DERIVED from it, so the legacy UI still works and
        // cannot drift from the brief.
        $this->assertSame($brief['objective']['statement'], $fresh->concept['objective']);
        $this->assertCount(3, $fresh->concept['sample_posts']);

        $this->assertTrue($fresh->brief()->isComplete(), implode(', ', $fresh->brief()->gaps()));
    }

    public function test_job_filters_out_sample_posts_with_unsupported_platforms(): void
    {
        $business = $this->dashboardUser()->business;

        $campaign = Campaign::create([
            'business_id' => $business->id,
            'name'        => 'Filtered Platforms Campaign',
            'type'        => 'social',
            'status'      => 'generating',
        ]);

        $brief = $this->sampleBrief();
        // AI hallucinates an unsupported platform — content_calendar's DB enum
        // has no 'youtube', so this must be dropped rather than crash on accept.
        $brief['deliverables']['items'][] = ['platform' => 'youtube', 'draft' => 'A youtube post.', 'hashtags' => []];

        $this->mock(AiTierService::class, function ($mock) use ($brief) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('chat')->once()->andReturn($brief);
        });

        (new GenerateCampaignConceptJob($campaign->id))->handle(
            app(AiTierService::class),
            app(BusinessProfileService::class),
        );

        $fresh = $campaign->fresh();
        $this->assertSame('review', $fresh->status);
        $this->assertCount(3, $fresh->concept['sample_posts']);
        foreach ($fresh->concept['sample_posts'] as $post) {
            $this->assertNotSame('youtube', $post['platform']);
        }
    }

    public function test_job_failure_reverts_status_to_draft(): void
    {
        $business = $this->dashboardUser()->business;

        $campaign = Campaign::create([
            'business_id' => $business->id,
            'name'        => 'Will Fail Campaign',
            'type'        => 'social',
            'status'      => 'generating',
        ]);

        $job = new GenerateCampaignConceptJob($campaign->id);
        $job->failed(new \RuntimeException('upstream failure'));

        $this->assertSame('draft', $campaign->fresh()->status);
    }

    // ─── POST /dashboard/api/campaigns/{id}/accept ───────────────────────────

    public function test_accept_creates_pending_calendar_drafts_and_activates_campaign(): void
    {
        $business = $this->dashboardUser()->business;

        $campaign = Campaign::create([
            'business_id' => $business->id,
            'name'        => 'Ready For Review',
            'type'        => 'social',
            'status'      => 'review',
            'concept'     => $this->sampleConcept(),
        ]);

        $response = $this->dashboardPost("/dashboard/api/campaigns/{$campaign->id}/accept", []);

        $response->assertOk()->assertJsonFragment(['status' => 'active']);
        $this->assertSame('active', $campaign->fresh()->status);

        $entries = ContentCalendar::withoutGlobalScopes()->where('campaign_id', $campaign->id)->get();
        $this->assertCount(3, $entries);
        foreach ($entries as $entry) {
            $this->assertSame($business->id, $entry->business_id);
            $this->assertSame('pending', $entry->moderation_status);
            $this->assertSame('campaign_brief', $entry->metadata['source']);
        }
    }

    public function test_accept_rejects_a_campaign_not_awaiting_review(): void
    {
        $business = $this->dashboardUser()->business;

        $campaign = Campaign::create([
            'business_id' => $business->id,
            'name'        => 'Still Drafting',
            'type'        => 'social',
            'status'      => 'draft',
        ]);

        $response = $this->dashboardPost("/dashboard/api/campaigns/{$campaign->id}/accept", []);

        $response->assertStatus(422);
        $this->assertSame('draft', $campaign->fresh()->status);
    }

    // ─── POST /dashboard/api/campaigns/{id}/improve ──────────────────────────

    public function test_improve_appends_revision_and_redispatches_generation(): void
    {
        Bus::fake();
        $business = $this->dashboardUser()->business;

        $campaign = Campaign::create([
            'business_id' => $business->id,
            'name'        => 'Needs Tweaks',
            'type'        => 'social',
            'status'      => 'review',
            'concept'     => $this->sampleConcept(),
        ]);

        $response = $this->dashboardPost("/dashboard/api/campaigns/{$campaign->id}/improve", [
            'comments' => 'Make the hooks punchier and drop the twitter post.',
        ]);

        $response->assertOk()->assertJsonFragment(['status' => 'generating']);

        $fresh = $campaign->fresh();
        $this->assertSame('generating', $fresh->status);
        $this->assertCount(1, $fresh->concept['revisions']);
        $this->assertSame(
            'Make the hooks punchier and drop the twitter post.',
            $fresh->concept['revisions'][0]['comments'],
        );
        $this->assertSame(
            $this->sampleConcept()['objective'],
            $fresh->concept['revisions'][0]['concept_snapshot']['objective'],
        );

        Bus::assertDispatched(GenerateCampaignConceptJob::class, fn ($job) => $job->campaignId === $campaign->id);
    }

    public function test_improve_requires_comments(): void
    {
        $business = $this->dashboardUser()->business;

        $campaign = Campaign::create([
            'business_id' => $business->id,
            'name'        => 'Needs Comments',
            'type'        => 'social',
            'status'      => 'review',
            'concept'     => $this->sampleConcept(),
        ]);

        $response = $this->dashboardPost("/dashboard/api/campaigns/{$campaign->id}/improve", []);

        $response->assertStatus(422)->assertJsonValidationErrors(['comments']);
    }

    // ─── POST /dashboard/api/campaigns/{id}/deny ─────────────────────────────

    public function test_deny_archives_campaign_with_reason(): void
    {
        $business = $this->dashboardUser()->business;

        $campaign = Campaign::create([
            'business_id' => $business->id,
            'name'        => 'Not Aligned',
            'type'        => 'social',
            'status'      => 'review',
            'concept'     => $this->sampleConcept(),
        ]);

        $response = $this->dashboardPost("/dashboard/api/campaigns/{$campaign->id}/deny", [
            'reason' => 'Wrong audience for this quarter.',
        ]);

        $response->assertOk()->assertJsonFragment(['status' => 'archived']);

        $fresh = $campaign->fresh();
        $this->assertSame('archived', $fresh->status);
        $this->assertSame('Wrong audience for this quarter.', $fresh->concept['denied']['reason']);
    }
}
