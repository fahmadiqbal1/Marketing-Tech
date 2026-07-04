<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_creates_business_with_trial_and_user(): void
    {
        $response = $this->post('/register', [
            'business_name'         => 'Acme Clinic',
            'name'                  => 'Owner',
            'email'                 => 'owner@acme.test',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ]);

        $response->assertRedirect('/onboarding');

        $user = User::where('email', 'owner@acme.test')->first();
        $this->assertNotNull($user);
        $this->assertSame('admin', $user->role);

        $business = Business::find($user->business_id);
        $this->assertNotNull($business);
        $this->assertNotNull($business->trial_ends_at, 'signup should grant an app-level trial');
    }

    public function test_login_locks_out_after_repeated_failures(): void
    {
        $user = User::factory()->create([
            'email'    => 'lock@acme.test',
            'password' => 'correct-horse',
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'lock@acme.test', 'password' => 'wrong']);
        }

        $response = $this->post('/login', ['email' => 'lock@acme.test', 'password' => 'wrong']);
        $response->assertSessionHasErrors('email');
        $this->assertStringContainsString('Too many login attempts', session('errors')->first('email'));
    }

    public function test_forgot_password_page_renders(): void
    {
        $this->get('/forgot-password')->assertOk();
    }

    public function test_register_is_disabled_when_self_serve_signup_off(): void
    {
        // Operator-run agency model: public signup 404s unless explicitly enabled.
        config(['platform.self_serve_signup' => false]);

        $this->get('/register')->assertNotFound();

        $this->post('/register', [
            'business_name'         => 'Acme Clinic',
            'name'                  => 'Owner',
            'email'                 => 'owner@acme.test',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ])->assertNotFound();
    }
}
