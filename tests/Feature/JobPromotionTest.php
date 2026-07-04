<?php

namespace Tests\Feature;

use App\Models\ContentCalendar;
use App\Models\JobPosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Promoting a job to social creates pending-moderation ContentCalendar drafts
 * (one per platform) that flow through the normal approval pipeline — never
 * published directly.
 */
class JobPromotionTest extends TestCase
{
    use RefreshDatabase;

    public function test_promoting_a_job_creates_pending_calendar_entries(): void
    {
        $user = $this->dashboardUser();
        $business = $user->business;

        $job = JobPosting::create([
            'business_id'     => $business->id,
            'title'           => 'Physiotherapist',
            'department'      => 'Rehab',
            'location'        => 'Faisalabad',
            'employment_type' => 'full_time',
            'level'           => 'mid',
            'description'     => 'Help patients recover mobility. Join a supportive team.',
            'status'          => 'active',
        ]);

        $response = $this->actingAs($user)->postJson('/dashboard/api/job-postings/' . $job->id . '/promote', [
            'platforms' => ['linkedin', 'facebook'],
            'note'      => 'Urgent hire',
        ]);

        $response->assertCreated();
        $response->assertJson(['success' => true, 'created' => 2]);

        foreach (['linkedin', 'facebook'] as $platform) {
            $entry = ContentCalendar::withoutGlobalScopes()
                ->where('business_id', $business->id)
                ->where('platform', $platform)
                ->first();

            $this->assertNotNull($entry, "expected a {$platform} draft");
            $this->assertSame('pending', $entry->moderation_status);
            $this->assertSame($business->id, $entry->business_id);
            $this->assertNotSame('', trim((string) $entry->draft_content));
            $this->assertStringContainsString('Physiotherapist', $entry->draft_content);
            $this->assertSame('job_promotion', $entry->metadata['source'] ?? null);
            $this->assertSame($job->id, $entry->metadata['job_posting_id'] ?? null);
        }
    }

    public function test_promote_rejects_unknown_platforms(): void
    {
        $user = $this->dashboardUser();
        $job = JobPosting::create([
            'business_id' => $user->business_id,
            'title'       => 'Receptionist',
            'description' => 'Front desk role.',
            'status'      => 'active',
        ]);

        $this->actingAs($user)->postJson('/dashboard/api/job-postings/' . $job->id . '/promote', [
            'platforms' => ['tiktok'],
        ])->assertStatus(422);
    }
}
