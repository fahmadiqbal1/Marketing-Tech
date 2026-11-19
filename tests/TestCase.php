<?php

namespace Tests;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\RateLimiter;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Every test must fake the HTTP it needs; an unfaked request throws
        // instead of reaching a real service.
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        // The array cache store persists within a process — flush per test so
        // cached credentials/locks never leak between tests.
        \Illuminate\Support\Facades\Cache::flush();
        RateLimiter::clear('api');
        // Disable throttle and CSRF middleware in tests
        $this->withoutMiddleware([
            \Illuminate\Routing\Middleware\ThrottleRequests::class,
            \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        ]);
    }

    /**
     * Return the Authorization header value for DashboardBasicAuth.
     *
     * Reads DASHBOARD_USERNAME / DASHBOARD_PASSWORD from the environment so the
     * value always matches what phpunit.xml injects (no hard-coded duplication).
     */
    protected function dashboardAuthHeader(): string
    {
        $user = env('DASHBOARD_USERNAME', 'testuser');
        $pass = env('DASHBOARD_PASSWORD', 'testpass');

        return 'Basic ' . base64_encode("{$user}:{$pass}");
    }

    /**
     * Lazily create one Business + admin User per test and authenticate as them
     * (session auth). The dashboard moved from Basic Auth to session `auth`
     * middleware, so dashboard requests must be authenticated this way. Reusing
     * a single user per test keeps tenant-scoped data consistent across calls.
     */
    protected ?User $dashboardUser = null;

    protected function dashboardUser(): User
    {
        if ($this->dashboardUser === null) {
            $business = Business::factory()->create();
            $this->dashboardUser = User::factory()->create(['business_id' => $business->id]);
        }

        return $this->dashboardUser;
    }

    /** Convenience wrapper: GET a dashboard route as an authenticated business user. */
    protected function dashboardGet(string $uri, array $headers = [])
    {
        return $this->actingAs($this->dashboardUser())->withHeaders($headers)->getJson($uri);
    }

    /** Convenience wrapper: POST a dashboard route as an authenticated business user. */
    protected function dashboardPost(string $uri, array $data = [], array $headers = [])
    {
        return $this->actingAs($this->dashboardUser())->withHeaders($headers)->postJson($uri, $data);
    }

    /** Convenience wrapper: PUT a dashboard route as an authenticated business user. */
    protected function dashboardPut(string $uri, array $data = [], array $headers = [])
    {
        return $this->actingAs($this->dashboardUser())->withHeaders($headers)->putJson($uri, $data);
    }

    /** Convenience wrapper: DELETE a dashboard route as an authenticated business user. */
    protected function dashboardDelete(string $uri, array $headers = [])
    {
        return $this->actingAs($this->dashboardUser())->withHeaders($headers)->deleteJson($uri);
    }

    /**
     * Create a Business + admin User and authenticate as them.
     * Useful for tests that need session-based authentication.
     */
    protected function asBusiness(?Business $business = null, ?User $user = null): static
    {
        $business ??= Business::factory()->create();
        $user     ??= User::factory()->create(['business_id' => $business->id]);

        return $this->actingAs($user);
    }

    /**
     * Give a business enough real setup to clear the readiness checks that gate
     * outbound actions.
     *
     * AutonomyPolicy caps a client's autonomy at what ClientReadinessService can
     * prove it is set up for, and a bare Business::factory() row caps out at
     * Draft Only — which correctly refuses to publish anything. Tests about
     * publishing mechanics need a client that is genuinely allowed to publish,
     * so they call this rather than weakening the gate.
     */
    protected function makePublishReady(Business $business): Business
    {
        if (! User::where('business_id', $business->id)->exists()) {
            User::factory()->create(['business_id' => $business->id]);
        }

        \App\Models\BusinessProfile::updateOrCreate(
            ['business_id' => $business->id],
            [
                'identity'    => ['name' => $business->name],
                'services'    => ['general'],
                'brand_voice' => ['operator_guidance' => 'Plain, warm English.'],
            ],
        );

        app(\App\Governance\ClientReadinessService::class)->forget($business);

        return $business->fresh();
    }
}
