<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\KnowledgeBase;
use App\Models\McpServer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Cross-tenant guards on the dashboard API: a client may touch only its own
 * knowledge and MCP servers, and the platform-wide intelligence tables (which
 * carry no tenant column) are operator-only.
 */
class TenantScopeGuardsTest extends TestCase
{
    use RefreshDatabase;

    private Business $a;
    private Business $b;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = Business::factory()->create();
        $this->b = Business::factory()->create();
    }

    private function ownerOf(Business $business): User
    {
        return User::factory()->create(['business_id' => $business->id, 'role' => 'admin']);
    }

    private function operator(): User
    {
        return User::factory()->superadmin()->create();
    }

    private function knowledge(?string $businessId, string $title = 'doc', ?string $parentId = null): KnowledgeBase
    {
        return KnowledgeBase::withoutGlobalScopes()->create([
            'title'       => $title,
            'content'     => 'body',
            'category'    => 'test',
            'business_id' => $businessId,
            'parent_id'   => $parentId,
        ]);
    }

    private function mcp(?string $businessId, string $name): McpServer
    {
        return McpServer::create([
            'business_id' => $businessId,
            'name'        => $name,
            'transport'   => 'sse',
            'url'         => 'https://mcp.example.com/' . $name,
            'is_active'   => true,
        ]);
    }

    // ── Knowledge delete ──────────────────────────────────────────

    public function test_tenant_can_delete_its_own_knowledge_and_its_chunks(): void
    {
        $parent = $this->knowledge($this->a->id, 'parent');
        $chunk  = $this->knowledge($this->a->id, 'chunk', $parent->id);

        $this->actingAs($this->ownerOf($this->a))
            ->deleteJson("/dashboard/api/knowledge/{$parent->id}")
            ->assertOk()->assertJson(['deleted' => true]);

        $this->assertSoftDeleted('knowledge_base', ['id' => $parent->id]);
        $this->assertSoftDeleted('knowledge_base', ['id' => $chunk->id]);
    }

    public function test_tenant_cannot_delete_shared_platform_knowledge(): void
    {
        $shared = $this->knowledge(null, 'platform doctrine');
        $chunk  = $this->knowledge(null, 'platform chunk', $shared->id);

        $this->actingAs($this->ownerOf($this->a))
            ->deleteJson("/dashboard/api/knowledge/{$shared->id}")
            ->assertOk()->assertJson(['deleted' => false]);

        $this->assertNotSoftDeleted('knowledge_base', ['id' => $shared->id]);
        $this->assertNotSoftDeleted('knowledge_base', ['id' => $chunk->id]);
    }

    public function test_tenant_cannot_delete_another_tenants_knowledge(): void
    {
        $theirs = $this->knowledge($this->b->id, 'b doc');

        $this->actingAs($this->ownerOf($this->a))
            ->deleteJson("/dashboard/api/knowledge/{$theirs->id}")
            ->assertOk()->assertJson(['deleted' => false]);

        $this->assertNotSoftDeleted('knowledge_base', ['id' => $theirs->id]);
    }

    public function test_a_user_with_no_business_cannot_delete_shared_knowledge(): void
    {
        $shared = $this->knowledge(null, 'platform doctrine');
        $orphan = User::factory()->create(['business_id' => null, 'role' => 'admin']);

        $this->actingAs($orphan)
            ->deleteJson("/dashboard/api/knowledge/{$shared->id}")
            ->assertOk()->assertJson(['deleted' => false]);

        $this->assertNotSoftDeleted('knowledge_base', ['id' => $shared->id]);
    }

    public function test_operator_can_delete_shared_knowledge(): void
    {
        $shared = $this->knowledge(null, 'platform doctrine');

        $this->actingAs($this->operator())
            ->deleteJson("/dashboard/api/knowledge/{$shared->id}")
            ->assertOk()->assertJson(['deleted' => true]);

        $this->assertSoftDeleted('knowledge_base', ['id' => $shared->id]);
    }

    // ── MCP servers ───────────────────────────────────────────────

    public function test_created_mcp_server_is_stamped_with_the_tenant(): void
    {
        Queue::fake();

        $this->actingAs($this->ownerOf($this->a))
            ->postJson('/dashboard/api/mcp-servers', [
                'name' => 'mine', 'transport' => 'http', 'url' => 'https://mcp.example.com',
            ])
            ->assertCreated();

        $this->assertSame($this->a->id, McpServer::where('name', 'mine')->value('business_id'));
    }

    public function test_a_login_without_a_business_cannot_create_a_platform_wide_mcp_server(): void
    {
        Queue::fake();
        $orphan = User::factory()->create(['business_id' => null, 'role' => 'admin']);

        $this->actingAs($orphan)
            ->postJson('/dashboard/api/mcp-servers', [
                'name' => 'sneaky', 'transport' => 'http', 'url' => 'https://mcp.example.com',
            ])
            ->assertForbidden();

        $this->assertSame(0, McpServer::count());

        // An operator, by contrast, may provision a platform-wide one.
        $this->actingAs($this->operator())
            ->postJson('/dashboard/api/mcp-servers', [
                'name' => 'shared', 'transport' => 'http', 'url' => 'https://mcp.example.com',
            ])
            ->assertCreated();

        $this->assertNull(McpServer::where('name', 'shared')->value('business_id'));
    }

    public function test_mcp_list_shows_own_and_platform_servers_but_not_another_tenants(): void
    {
        $this->mcp($this->a->id, 'own');
        $this->mcp(null, 'platform');
        $this->mcp($this->b->id, 'theirs');

        $names = collect($this->actingAs($this->ownerOf($this->a))
            ->getJson('/dashboard/api/mcp-servers')->assertOk()->json())->pluck('name')->all();

        sort($names);
        $this->assertSame(['own', 'platform'], $names);
    }

    public function test_operator_sees_every_mcp_server_it_may_delete(): void
    {
        $this->mcp($this->a->id, 'a-own');
        $this->mcp($this->b->id, 'b-own');
        $this->mcp(null, 'platform');

        $names = collect($this->actingAs($this->operator())
            ->getJson('/dashboard/api/mcp-servers')->assertOk()->json())->pluck('name')->sort()->values()->all();

        $this->assertSame(['a-own', 'b-own', 'platform'], $names);
    }

    public function test_capability_ingestion_keeps_each_tenants_tool_entries_separate(): void
    {
        \Illuminate\Support\Facades\Http::fake([
            '*' => \Illuminate\Support\Facades\Http::response(['tools' => [['name' => 'search', 'description' => 'find things']]]),
        ]);

        $serverA = $this->mcp($this->a->id, 'shared-name');
        $serverB = $this->mcp($this->b->id, 'shared-name');

        (new \App\Jobs\IngestMcpServerCapabilities($serverA->id))->handle();
        (new \App\Jobs\IngestMcpServerCapabilities($serverB->id))->handle();

        $rows = KnowledgeBase::withoutGlobalScopes()->where('title', 'MCP: shared-name: search')->pluck('business_id')->sort()->values()->all();

        $this->assertSame(collect([$this->a->id, $this->b->id])->sort()->values()->all(), $rows);
    }

    public function test_tenant_can_delete_its_own_mcp_server(): void
    {
        $own = $this->mcp($this->a->id, 'own');

        $this->actingAs($this->ownerOf($this->a))
            ->deleteJson("/dashboard/api/mcp-servers/{$own->id}")
            ->assertOk();

        $this->assertDatabaseMissing('mcp_servers', ['id' => $own->id]);
    }

    public function test_tenant_cannot_delete_a_platform_or_another_tenants_mcp_server(): void
    {
        $platform = $this->mcp(null, 'platform');
        $theirs   = $this->mcp($this->b->id, 'theirs');

        $owner = $this->ownerOf($this->a);

        $this->actingAs($owner)->deleteJson("/dashboard/api/mcp-servers/{$platform->id}")->assertNotFound();
        $this->actingAs($owner)->deleteJson("/dashboard/api/mcp-servers/{$theirs->id}")->assertNotFound();

        $this->assertDatabaseHas('mcp_servers', ['id' => $platform->id]);
        $this->assertDatabaseHas('mcp_servers', ['id' => $theirs->id]);
    }

    public function test_operator_can_delete_a_platform_mcp_server(): void
    {
        $platform = $this->mcp(null, 'platform');

        $this->actingAs($this->operator())
            ->deleteJson("/dashboard/api/mcp-servers/{$platform->id}")
            ->assertOk();

        $this->assertDatabaseMissing('mcp_servers', ['id' => $platform->id]);
    }

    // ── Intelligence (platform-wide tables, no tenant column) ─────

    public function test_intelligence_is_operator_only(): void
    {
        // Past the onboarding redirect, so the page itself is what answers.
        $this->a->update(['settings' => ['onboarding_completed' => true]]);

        foreach ([$this->ownerOf($this->a), User::factory()->create(['business_id' => $this->a->id, 'role' => 'user'])] as $user) {
            $this->actingAs($user)->getJson('/dashboard/api/intelligence/stats')->assertNotFound();
            $this->actingAs($user)->get('/dashboard/intelligence')->assertNotFound();
        }

        $this->actingAs($this->operator())->getJson('/dashboard/api/intelligence/stats')->assertOk();
    }
}
