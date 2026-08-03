<?php

namespace Tests\Feature;

use App\Governance\AutonomyLevel;
use App\Governance\ClientReadinessService;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\ExecutionReceipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PortfolioCockpitTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $home = Business::factory()->create(['name' => 'Agency HQ', 'settings' => ['onboarding_completed' => true]]);
        $this->operator = User::factory()->create(['business_id' => $home->id, 'role' => 'superadmin']);
    }

    private function client(string $name, array $attrs = []): Business
    {
        $b = Business::factory()->create(array_merge(['name' => $name], $attrs));
        app(ClientReadinessService::class)->forget($b);

        return $b;
    }

    public function test_page_is_superadmin_only(): void
    {
        $tenantUser = User::factory()->create(['business_id' => $this->client('Some client')->id]);

        $this->actingAs($tenantUser)->get('/admin/portfolio')->assertNotFound();
    }

    public function test_page_renders_for_the_operator(): void
    {
        $this->actingAs($this->operator)->get('/admin/portfolio')->assertSuccessful()->assertSee('Portfolio');
    }

    public function test_overview_lists_every_client_with_autonomy_and_readiness(): void
    {
        $this->client('Client One');
        $this->client('Client Two');

        $body = $this->actingAs($this->operator)
            ->getJson('/admin/portfolio/overview')
            ->assertSuccessful()
            ->assertJsonStructure([
                'clients'   => [['id', 'name', 'autonomy', 'readiness_score', 'pending_approvals', 'health']],
                'totals'    => ['clients', 'pending_approvals', 'scheduled_24h', 'ai_spend_mtd'],
                'attention' => [],
            ])
            ->json();

        $names = array_column($body['clients'], 'name');
        $this->assertContains('Client One', $names);
        $this->assertContains('Client Two', $names);
    }

    public function test_pending_approvals_are_counted_per_client(): void
    {
        $client = $this->client('Busy Client');

        ContentCalendar::create([
            'business_id'       => $client->id,
            'title'             => 'Waiting',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Body',
            'status'            => 'draft',
            'moderation_status' => 'pending',
        ]);

        $body = $this->actingAs($this->operator)->getJson('/admin/portfolio/overview')->json();
        $row  = collect($body['clients'])->firstWhere('name', 'Busy Client');

        $this->assertSame(1, $row['pending_approvals']);
        $this->assertGreaterThanOrEqual(1, $body['totals']['pending_approvals']);
    }

    public function test_suspended_client_is_top_of_the_attention_list(): void
    {
        $this->client('Dormant Client', ['is_active' => false]);

        $attention = $this->actingAs($this->operator)->getJson('/admin/portfolio/overview')->json('attention');

        $this->assertSame('Dormant Client', $attention[0]['client']);
        $this->assertSame('error', $attention[0]['severity']);
    }

    public function test_unverified_publish_marks_the_client_unhealthy(): void
    {
        $client = $this->client('At-risk Client');

        ExecutionReceipt::claim('pf-key', ExecutionReceipt::KIND_SOCIAL_PUBLISH, $client->id);

        $body = $this->actingAs($this->operator)->getJson('/admin/portfolio/overview')->json();
        $row  = collect($body['clients'])->firstWhere('name', 'At-risk Client');

        $this->assertSame(1, $row['unverified_publishes']);
        $this->assertSame('error', $row['health']);
    }

    public function test_a_client_configured_above_its_readiness_is_flagged_as_capped(): void
    {
        $this->client('Over-configured', ['autonomy_level' => AutonomyLevel::GuardedAuto->value]);

        $body = $this->actingAs($this->operator)->getJson('/admin/portfolio/overview')->json();
        $row  = collect($body['clients'])->firstWhere('name', 'Over-configured');

        $this->assertTrue($row['autonomy_downgraded']);
        $this->assertNotSame(AutonomyLevel::GuardedAuto->value, $row['autonomy']);
    }

    public function test_a_silent_client_is_flagged_even_though_nothing_failed(): void
    {
        $this->client('Quiet Client');

        $attention = $this->actingAs($this->operator)->getJson('/admin/portfolio/overview')->json('attention');

        $quiet = collect($attention)->firstWhere('client', 'Quiet Client');

        $this->assertNotNull($quiet);
        $this->assertStringContainsString('gone quiet', collect($attention)
            ->where('client', 'Quiet Client')->pluck('reason')->implode(' '));
    }
}
