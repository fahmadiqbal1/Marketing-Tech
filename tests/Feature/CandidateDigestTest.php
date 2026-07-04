<?php

namespace Tests\Feature;

use App\Jobs\SendCandidateDigest;
use App\Models\Business;
use App\Models\Candidate;
use App\Models\JobPosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * The daily digest is a prioritisation layer: it surfaces the top 5 candidates
 * per job by fit score, but marks ALL new candidates digested (nobody is hidden).
 */
class CandidateDigestTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: Business, 1: JobPosting, 2: Collection} */
    private function sevenScreenedCandidates(): array
    {
        $business = Business::factory()->create();

        $job = JobPosting::create([
            'business_id' => $business->id,
            'title'       => 'Dental Assistant',
            'description' => 'Support the dentist.',
            'status'      => 'active',
        ]);

        // Distinct scores so the ordering is deterministic.
        $scores = [95, 90, 85, 80, 75, 70, 65];
        $candidates = collect($scores)->map(function ($score, $i) use ($business, $job) {
            $n = $i + 1;

            return Candidate::withoutGlobalScopes()->create([
                'business_id'    => $business->id,
                'applied_job_id' => $job->id,
                'name'           => "Candidate {$n}",
                'score'          => $score,
                'pipeline_stage' => 'screening',
                'pipeline_notes' => "Auto-screened rationale {$n}",
            ]);
        });

        return [$business, $job, $candidates];
    }

    public function test_running_the_job_marks_all_seven_digested(): void
    {
        [$business, , $candidates] = $this->sevenScreenedCandidates();

        (new SendCandidateDigest($business->id))->handle(
            app(\App\Services\Telegram\TelegramBotService::class),
            app(\App\Services\ApiCredentialService::class),
        );

        foreach ($candidates as $c) {
            $this->assertNotNull($c->fresh()->digested_at, "candidate {$c->name} should be digested");
        }
    }

    public function test_compose_contains_exactly_the_top_five_in_score_order(): void
    {
        [, $job, $candidates] = $this->sevenScreenedCandidates();

        $section = SendCandidateDigest::composeJobDigest($job, $candidates);

        // Top 5 present, in descending-score order (1..5).
        foreach (['Candidate 1', 'Candidate 2', 'Candidate 3', 'Candidate 4', 'Candidate 5'] as $name) {
            $this->assertStringContainsString($name, $section);
        }
        // Bottom 2 excluded.
        $this->assertStringNotContainsString('Candidate 6', $section);
        $this->assertStringNotContainsString('Candidate 7', $section);

        // Ordering: each surfaced name appears before the next.
        $positions = array_map(fn ($n) => strpos($section, "Candidate {$n}"), [1, 2, 3, 4, 5]);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions, 'candidates must be listed in descending score order');

        // Header reflects "top 5 of 7".
        $this->assertStringContainsString('top 5 of 7', $section);
    }
}
