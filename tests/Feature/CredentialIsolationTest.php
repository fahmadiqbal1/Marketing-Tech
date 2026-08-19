<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Services\ApiCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gate 1, G1-7: AI credential precedence must never fall through to another
 * tenant's credential. ApiCredentialService::retrieve()'s documented order is
 * business override -> platform default -> env — this proves that order holds
 * under adversarial two-tenant conditions, and that nothing in between (the
 * per-(envKey,businessId) cache key, the exact-match `forBusiness` scope)
 * lets one tenant's stored key leak into another's resolution.
 */
class CredentialIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Business $clientA;
    private Business $clientB;
    private ApiCredentialService $credentials;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clientA     = Business::factory()->create();
        $this->clientB     = Business::factory()->create();
        $this->credentials = app(ApiCredentialService::class);
    }

    public function test_each_tenants_override_resolves_to_their_own_value_only(): void
    {
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-a-secret', $this->clientA->id);
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-b-secret', $this->clientB->id);

        $this->assertSame('sk-client-a-secret', $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientA->id));
        $this->assertSame('sk-client-b-secret', $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientB->id));
    }

    public function test_a_tenant_with_no_override_falls_through_to_platform_default_not_another_tenants_key(): void
    {
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-a-secret', $this->clientA->id);
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-platform-default', null);

        // Client B has no override of its own.
        $this->assertSame('sk-platform-default', $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientB->id));
    }

    public function test_business_override_wins_over_platform_default_for_its_own_tenant_only(): void
    {
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-platform-default', null);
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-a-secret', $this->clientA->id);

        $this->assertSame('sk-client-a-secret', $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientA->id));
        // Client B still sees the platform default, never client A's override.
        $this->assertSame('sk-platform-default', $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientB->id));
    }

    public function test_cache_does_not_cross_contaminate_between_tenants(): void
    {
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-a-secret', $this->clientA->id);

        // Warm client A's cache entry first.
        $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientA->id);

        // Client B, same env key, must not read client A's cached value —
        // the cache key includes business_id, so this must miss (null: no
        // override, no platform default, no env var set in tests).
        $this->assertNull($this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientB->id));

        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-b-secret', $this->clientB->id);
        $this->assertSame('sk-client-b-secret', $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientB->id));

        // Client A's own cached value is unaffected by client B's write.
        $this->assertSame('sk-client-a-secret', $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientA->id));
    }

    public function test_source_reports_business_scope_correctly_per_tenant(): void
    {
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-platform-default', null);
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-a-secret', $this->clientA->id);

        $this->assertSame('business', $this->credentials->source('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientA->id));
        $this->assertSame('platform', $this->credentials->source('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientB->id));
    }

    public function test_forgetting_one_tenants_override_never_touches_another_tenants(): void
    {
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-a-secret', $this->clientA->id);
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-b-secret', $this->clientB->id);

        $this->credentials->forget('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientA->id);

        $this->assertNull($this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientA->id));
        $this->assertSame('sk-client-b-secret', $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientB->id));
    }

    public function test_invalidating_one_tenants_credential_never_touches_another_tenants(): void
    {
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-a-secret', $this->clientA->id);
        $this->credentials->store('anthropic', 'TEST_ISOLATION_ANTHROPIC_KEY', 'sk-client-b-secret', $this->clientB->id);

        $this->credentials->invalidate('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientA->id);

        $this->assertNull($this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientA->id));
        $this->assertSame('sk-client-b-secret', $this->credentials->retrieve('TEST_ISOLATION_ANTHROPIC_KEY', $this->clientB->id));
    }
}
