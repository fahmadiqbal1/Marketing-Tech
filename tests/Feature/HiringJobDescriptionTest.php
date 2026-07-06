<?php

namespace Tests\Feature;

use App\Services\AI\AiTierService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Generate with AI" on the Post-a-job card — drafts a job description from
 * just the title (+ optional department/location/employment type) so the
 * operator has something to edit rather than a blank textarea.
 */
class HiringJobDescriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_generates_a_job_description(): void
    {
        $this->mock(AiTierService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('chat')->once()->andReturn([
                'description' => "You will own patient scheduling and front-desk operations.\n\nWhat you'll do:\n- Greet patients\n- Manage bookings",
            ]);
        });

        $response = $this->dashboardPost('/dashboard/api/job-postings/generate-description', [
            'title'      => 'Front Desk Coordinator',
            'department' => 'Operations',
            'location'   => 'Faisalabad',
        ]);

        $response->assertOk();
        $response->assertJsonStructure(['description']);
        $this->assertNotSame('', trim($response->json('description')));
        $this->assertStringContainsString('You will own', $response->json('description'));
    }

    public function test_requires_a_title(): void
    {
        $response = $this->dashboardPost('/dashboard/api/job-postings/generate-description', [
            'department' => 'Operations',
        ]);

        $response->assertStatus(422);
    }

    public function test_returns_error_when_ai_call_fails(): void
    {
        $this->mock(AiTierService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('chat')->andThrow(new \RuntimeException('upstream failure'));
        });

        $response = $this->dashboardPost('/dashboard/api/job-postings/generate-description', [
            'title' => 'Receptionist',
        ]);

        $response->assertStatus(500);
        $response->assertJsonStructure(['error']);
    }
}
