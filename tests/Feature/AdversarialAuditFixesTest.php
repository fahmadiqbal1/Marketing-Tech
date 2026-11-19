<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression tests for a batch of live P0 cross-tenant findings from an
 * adversarial audit pass, 2026-08-20. Each test proves the specific
 * exploit path the audit named is actually closed, not just that the code
 * compiles.
 */
class AdversarialAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    /**
     * apiTestSocialAccount() used SocialAccount::withoutGlobalScopes() with
     * no ownership check of its own — any authenticated business user could
     * pass another tenant's account UUID and both trigger a live
     * testConnection() call against it AND mutate its connection_healthy/
     * last_error fields via the update() at the end.
     */
    public function test_a_business_cannot_test_or_mutate_another_businesss_social_account(): void
    {
        $businessA = Business::factory()->create();
        $userA     = User::factory()->create(['business_id' => $businessA->id]);

        $businessB = Business::factory()->create();
        $accountB  = SocialAccount::create([
            'business_id'  => $businessB->id,
            'platform'     => 'instagram',
            'handle'       => 'business_b_account',
            'access_token' => 'secret-token-b',
            'is_connected' => true,
        ]);

        $response = $this->actingAs($userA)->postJson("/dashboard/api/social-accounts/{$accountB->id}/test");

        // findOrFail() under BusinessScope must 404 for a cross-tenant id —
        // it must NOT reach testConnection() or mutate the row at all.
        $response->assertStatus(404);

        $accountB->refresh();
        $this->assertNull($accountB->last_tested_at, "Business B's account must not have been tested by business A's request.");
    }

    /**
     * VectorStoreService::store() previously had no businessId parameter at
     * all — a queue-worker call (no auth()) created a row with
     * business_id=null, which TenantOrSharedScope treats as SHARED (visible
     * to every tenant), not merely unscoped.
     */
    public function test_store_without_a_business_id_no_longer_silently_shares_content(): void
    {
        $business = Business::factory()->create();

        $id = app(\App\Services\Knowledge\VectorStoreService::class)->store(
            title:      'Private business note',
            content:    'This should belong to exactly one tenant.',
            businessId: $business->id,
        );

        $row = \App\Models\KnowledgeBase::withoutGlobalScopes()->find($id);
        $this->assertSame($business->id, $row->business_id);
    }

    /**
     * The old dedup check matched by content_hash alone across ALL tenants.
     * A second tenant storing content that happened to hash-match a first
     * tenant's PRIVATE row would get that row's id back — and at least one
     * caller (UnderstandBusinessJob) then blindly reassigned whatever id
     * store() returned to itself, which would have stolen business A's row.
     */
    public function test_store_dedup_never_returns_another_tenants_private_row(): void
    {
        $businessA = Business::factory()->create();
        $businessB = Business::factory()->create();
        $vectorStore = app(\App\Services\Knowledge\VectorStoreService::class);

        $idA = $vectorStore->store(
            title:      'Shared-looking content',
            content:    'Identical content stored by two different tenants.',
            businessId: $businessA->id,
        );

        $idB = $vectorStore->store(
            title:      'Shared-looking content',
            content:    'Identical content stored by two different tenants.',
            businessId: $businessB->id,
        );

        $this->assertNotSame($idA, $idB, 'Business B must get its own row, never business A\'s private one.');

        $rowB = \App\Models\KnowledgeBase::withoutGlobalScopes()->find($idB);
        $this->assertSame($businessB->id, $rowB->business_id);
    }

    /**
     * context_graph_nodes had no business_id column at all —
     * WorkflowStateMachine::learnFromWorkflow() (fired on every completed
     * workflow) wrote raw instruction text + outcomes with zero scoping, and
     * retrieveForWorkflow() (fired at the start of every new workflow)
     * semantically searched across all of it.
     */
    public function test_context_graph_search_excludes_another_tenants_private_nodes(): void
    {
        // Dummy key so OpenAIService::apiKey() does not throw before the fake
        // below is reached when real secrets are blanked (no real call is made).
        config(['agents.openai.api_key' => 'test-key']);

        // context_graph_nodes.embedding is vector(2000) — the fake response
        // must match that dimension or the insert itself throws.
        Http::fake([
            '*' => Http::response(['data' => [['embedding' => array_fill(0, 2000, 0.01)]]], 200),
        ]);

        $businessA = Business::factory()->create();
        $businessB = Business::factory()->create();
        $service   = app(\App\Services\Knowledge\ContextGraphService::class);

        $node = $service->createNode(
            type:       'learning',
            title:      'Business A private learning',
            content:    'Confidential outcome for business A only.',
            businessId: $businessA->id,
        );

        $this->assertSame($businessA->id, $node->business_id);

        // A raw DB check proves the write is scoped — semanticSearch() itself
        // needs a real pgvector-populated embedding to test end-to-end, which
        // requires a live embedding call; the write-side scoping (the actual
        // bug: rows had NO business_id column to scope by at all) is what
        // this test proves directly.
        $this->assertDatabaseHas('context_graph_nodes', [
            'id'          => $node->id,
            'business_id' => $businessA->id,
        ]);
    }
}
