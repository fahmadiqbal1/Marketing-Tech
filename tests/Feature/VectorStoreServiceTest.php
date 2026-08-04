<?php

namespace Tests\Feature;

use App\Models\KnowledgeBase;
use App\Services\Knowledge\VectorStoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression test for a real production defect found via dogfooding (creating
 * a real client through the operator UI and checking what actually got stored).
 *
 * KnowledgeBase::$fillable does not include `id`. store() passed an explicit
 * 'id' into KnowledgeBase::create([...]), which mass assignment silently
 * dropped, so HasUuids::setUniqueIds() generated a DIFFERENT random id at
 * insert time. Two consequences, both silent:
 *
 *   1. store()'s return value never matched a real row — any caller using it
 *      to re-locate the parent afterwards (UnderstandBusinessJob's tenant
 *      scoping update; the content-hash dedup return path) operated on a
 *      phantom id and silently affected zero rows.
 *   2. Every multi-chunk document's child rows got `parent_id` set to that
 *      same phantom id instead of the real parent row's id — breaking parent/
 *      child grouping for every multi-chunk entry ever stored, project-wide
 *      (RAG retrieval, PageIndex search, RAGFlow dual-write linkage).
 */
class VectorStoreServiceTest extends TestCase
{
    use RefreshDatabase;

    private VectorStoreService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(VectorStoreService::class);
    }

    public function test_store_returns_the_id_of_a_row_that_actually_exists(): void
    {
        $id = $this->service->store(
            title:   'Short entry',
            content: 'A short piece of content, well under the chunk size.',
        );

        $this->assertDatabaseHas('knowledge_base', ['id' => $id]);
    }

    public function test_a_single_chunk_documents_id_is_its_own_row(): void
    {
        $id = $this->service->store(title: 'Solo', content: 'Short content.');

        $row = KnowledgeBase::withoutGlobalScopes()->findOrFail($id);

        $this->assertNull($row->parent_id);
        $this->assertSame($id, $row->id);
    }

    public function test_multi_chunk_children_point_at_the_real_parent_row(): void
    {
        // Comfortably over the 1200-char chunkSize so chunkText() splits it.
        $long = str_repeat('Faisalabad clinic services and patient care information. ', 60);
        $this->assertGreaterThan(1200, strlen($long));

        $parentId = $this->service->store(title: 'Long entry', content: $long);

        $rows = KnowledgeBase::withoutGlobalScopes()
            ->where('id', $parentId)->orWhere('parent_id', $parentId)
            ->get();

        // The whole point: at least one child chunk, and EVERY child's
        // parent_id resolves to a row that is actually the parent — not a
        // phantom id nothing points back to.
        $this->assertGreaterThan(1, $rows->count(), 'content this long must produce more than one chunk');

        $parent = $rows->firstWhere('id', $parentId);
        $this->assertNotNull($parent, 'store() must return the id of a row that really exists');
        $this->assertNull($parent->parent_id);

        $children = $rows->where('id', '!==', $parentId);
        $this->assertTrue($children->isNotEmpty());
        foreach ($children as $child) {
            $this->assertSame($parentId, $child->parent_id);
        }
    }

    public function test_content_hash_is_only_set_on_the_parent_row(): void
    {
        $long = str_repeat('Faisalabad clinic services and patient care information. ', 60);

        $parentId = $this->service->store(title: 'Hashed', content: $long);

        $rows = KnowledgeBase::withoutGlobalScopes()
            ->where('id', $parentId)->orWhere('parent_id', $parentId)
            ->get();

        $this->assertNotNull($rows->firstWhere('id', $parentId)->content_hash);
        foreach ($rows->where('id', '!==', $parentId) as $child) {
            $this->assertNull($child->content_hash);
        }
    }

    public function test_repeat_storage_of_identical_content_dedupes_to_a_real_row(): void
    {
        $content = 'Identical content stored twice.';

        $first  = $this->service->store(title: 'A', content: $content);
        $second = $this->service->store(title: 'A again', content: $content);

        $this->assertSame($first, $second);
        $this->assertDatabaseHas('knowledge_base', ['id' => $second]);
    }
}
