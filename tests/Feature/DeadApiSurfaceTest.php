<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The /api/v1 Sanctum API was registered but unreachable: Sanctum is not installed, so every
 * route answered 500 ("Auth guard [sanctum] is not defined"). It is removed, so a future
 * re-introduction has to bring its guard (and tenant scoping) with it.
 */
class DeadApiSurfaceTest extends TestCase
{
    public function test_the_unreachable_sanctum_api_is_not_routed(): void
    {
        $this->getJson('/api/v1/health', ['Authorization' => 'Bearer x'])->assertNotFound();
        $this->getJson('/api/v1/workflows')->assertNotFound();
    }

    public function test_the_webhook_routes_are_still_registered(): void
    {
        $names = collect(app('router')->getRoutes()->getRoutesByName())->keys();

        $this->assertTrue($names->contains('telegram.webhook'));
        $this->assertTrue($names->contains('stripe.webhook'));
        $this->assertTrue($names->contains('careers.inbound-email'));
    }

    public function test_the_geocoder_provider_comes_from_config_not_a_raw_env_read(): void
    {
        $this->assertSame('nominatim', config('services.geocoder.provider'));
    }
}
