<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_cannot_access_operator_console(): void
    {
        $business = Business::factory()->create();
        $user = User::factory()->create(['business_id' => $business->id, 'role' => 'admin']);

        $this->actingAs($user)->get('/admin')->assertNotFound();
    }

    public function test_superadmin_can_access_operator_console(): void
    {
        $business = Business::factory()->create();
        $admin = User::factory()->create(['business_id' => $business->id, 'role' => 'superadmin']);

        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_suspended_tenant_is_blocked_from_dashboard(): void
    {
        $business = Business::factory()->create(['is_active' => false]);
        $user = User::factory()->create(['business_id' => $business->id, 'role' => 'admin']);

        // EnsureActiveBusiness logs the user out and redirects to /login.
        $this->actingAs($user)->get('/dashboard')->assertRedirect('/login');
    }
}
