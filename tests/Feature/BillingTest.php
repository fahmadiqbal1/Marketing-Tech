<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\PlanGate;
use Database\Seeders\PlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanSeeder::class);
    }

    public function test_plan_catalogue_is_seeded(): void
    {
        $this->assertGreaterThanOrEqual(4, Plan::count());
        $this->assertNotNull(Plan::where('slug', 'free')->first());
        $this->assertNotNull(Plan::where('slug', 'pro')->first());
    }

    public function test_business_without_subscription_falls_back_to_free_plan(): void
    {
        $business = Business::factory()->create();

        $this->assertSame('free', $business->planSlug());
        $this->assertSame(1, $business->planLimit('max_social_accounts'));
    }

    public function test_plan_gate_does_not_enforce_by_default(): void
    {
        config(['billing.enforce_limits' => false]);
        $business = Business::factory()->create();
        $gate = app(PlanGate::class);

        $this->assertFalse($gate->enforcing());
        $this->assertTrue($gate->feature($business, 'image_generation')); // pass-through
        $this->assertTrue($gate->withinLimit($business, 'max_social_accounts', 999));
    }

    public function test_plan_gate_enforces_when_enabled(): void
    {
        config(['billing.enabled' => true, 'billing.enforce_limits' => true]);
        $business = Business::factory()->create(); // free plan: 1 social account, no image gen
        $gate = app(PlanGate::class);

        $this->assertTrue($gate->enforcing());
        $this->assertFalse($gate->feature($business, 'image_generation'));
        $this->assertFalse($gate->withinLimit($business, 'max_social_accounts', 1)); // at limit
        $this->assertTrue($gate->withinLimit($business, 'max_social_accounts', 0));
    }

    public function test_stripe_webhook_rejects_invalid_signature(): void
    {
        $response = $this->postJson('/api/webhook/stripe', ['type' => 'checkout.session.completed']);
        $response->assertStatus(400);
    }

    public function test_authenticated_user_can_view_pricing(): void
    {
        config(['billing.enabled' => true]);
        $business = Business::factory()->create();
        $user = User::factory()->create(['business_id' => $business->id]);

        $this->actingAs($user)->get('/billing')->assertOk();
    }

    public function test_billing_routes_404_when_billing_disabled(): void
    {
        config(['billing.enabled' => false]);
        $business = Business::factory()->create();
        $user = User::factory()->create(['business_id' => $business->id]);
        $plan = Plan::where('slug', 'pro')->firstOrFail(); // seeded in setUp()

        $this->actingAs($user)->get('/billing')->assertNotFound();
        $this->actingAs($user)->get("/billing/checkout/{$plan->slug}")->assertNotFound();
        $this->actingAs($user)->get('/billing/portal')->assertNotFound();
    }
}
