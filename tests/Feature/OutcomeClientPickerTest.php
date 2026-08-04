<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A superadmin's account has no home business by design (they operate the
 * agency, not one client) — but Outcomes is a single-client P&L view. Before
 * this fix, visiting /dashboard/outcomes as that account 422'd on every API
 * call: exactly the primary operator login hit in production. This must be an
 * explicit "pick a client" state, never a bare error.
 */
class OutcomeClientPickerTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;
    private Business $clientA;
    private Business $clientB;

    protected function setUp(): void
    {
        parent::setUp();

        $hq = Business::factory()->create(['settings' => ['onboarding_completed' => true]]);
        $this->operator = User::factory()->create(['business_id' => $hq->id, 'role' => 'superadmin']);

        // The operator's own account still has business_id set on the hq row
        // above — force the scenario that actually broke production: a
        // superadmin with NO business at all.
        $this->operator->forceFill(['business_id' => null])->save();

        $this->clientA = Business::factory()->create(['name' => 'Client A']);
        $this->clientB = Business::factory()->create(['name' => 'Client B']);
    }

    // ── The bug: no business → no error ─────────────────────────────

    public function test_a_business_less_superadmin_gets_a_picker_not_a_422(): void
    {
        $response = $this->actingAs($this->operator)
            ->getJson('/dashboard/api/outcomes')
            ->assertSuccessful() // NOT 422 — this was the production bug
            ->json();

        $this->assertTrue($response['needs_selection']);
        // At least the two real clients — the picker lists every Business row,
        // which also includes the operator's own now-unlinked "hq" row.
        $this->assertGreaterThanOrEqual(2, count($response['businesses']));
    }

    public function test_the_picker_lists_every_client_by_name(): void
    {
        $names = collect(
            $this->actingAs($this->operator)
                ->getJson('/dashboard/api/outcomes')
                ->json('businesses')
        )->pluck('name');

        $this->assertContains('Client A', $names);
        $this->assertContains('Client B', $names);
    }

    public function test_a_real_tenant_user_with_no_business_still_gets_a_hard_error(): void
    {
        // Distinct from the superadmin case: a normal user with no business at
        // all indicates BusinessScope let something through it should not have.
        $orphan = User::factory()->create(['business_id' => null, 'role' => 'user']);

        $this->actingAs($orphan)
            ->getJson('/dashboard/api/outcomes')
            ->assertStatus(422);
    }

    // ── Choosing a client ────────────────────────────────────────────

    public function test_choosing_a_client_returns_its_outcomes(): void
    {
        $response = $this->actingAs($this->operator)
            ->getJson('/dashboard/api/outcomes?business_id=' . $this->clientA->id)
            ->assertSuccessful()
            ->json();

        $this->assertArrayNotHasKey('needs_selection', $response);
        $this->assertSame($this->clientA->id, $response['business']['id']);
        $this->assertSame('Client A', $response['business']['name']);
    }

    public function test_an_unknown_business_id_falls_back_to_the_picker_not_a_crash(): void
    {
        $response = $this->actingAs($this->operator)
            ->getJson('/dashboard/api/outcomes?business_id=' . \Illuminate\Support\Str::uuid())
            ->assertSuccessful()
            ->json();

        $this->assertTrue($response['needs_selection']);
    }

    public function test_superadmin_can_record_an_outcome_against_a_chosen_client(): void
    {
        $this->actingAs($this->operator)
            ->postJson('/dashboard/api/outcomes', [
                'stage'       => 'revenue',
                'value_usd'   => 250,
                'business_id' => $this->clientA->id,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('outcome_events', [
            'business_id' => $this->clientA->id,
            'stage'       => 'revenue',
        ]);
    }

    public function test_recording_without_choosing_a_client_is_refused(): void
    {
        $this->actingAs($this->operator)
            ->postJson('/dashboard/api/outcomes', ['stage' => 'revenue', 'value_usd' => 250])
            ->assertStatus(422);
    }

    // ── The page itself ──────────────────────────────────────────────

    public function test_the_page_renders_for_a_business_less_superadmin(): void
    {
        $this->actingAs($this->operator)
            ->get('/dashboard/outcomes')
            ->assertSuccessful()
            ->assertSee('Client A')
            ->assertSee('Client B');
    }

    public function test_a_normal_tenant_user_never_sees_a_picker(): void
    {
        $tenantUser = User::factory()->create([
            'business_id' => $this->clientA->id,
        ]);
        Business::whereKey($this->clientA->id)->update(['settings' => ['onboarding_completed' => true]]);

        $body = $this->actingAs($tenantUser)
            ->getJson('/dashboard/api/outcomes')
            ->assertSuccessful()
            ->getContent();

        // Their own client's outcomes load directly — no picker noise.
        $this->assertStringNotContainsString('needs_selection', $body);
        $this->assertStringContainsString($this->clientA->id, $body);
    }
}
