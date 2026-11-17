<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ContextGraphNode extends Model
{
    use HasUuids;

    protected $fillable = [
        'business_id', 'type', 'category', 'title', 'content', 'attributes', 'tags',
        'importance', 'access_count', 'relevance_decay', 'last_accessed_at', 'embedding',
    ];

    protected $casts = ['attributes' => 'array', 'tags' => 'array', 'last_accessed_at' => 'datetime'];

    public function outEdges()
    {
        return $this->hasMany(ContextGraphEdge::class, 'source_node_id');
    }

    public function inEdges()
    {
        return $this->hasMany(ContextGraphEdge::class, 'target_node_id');
    }

    /**
     * Context-graph nodes contain workflow instructions and outcomes, so there
     * is no implicit shared tier: results are restricted to the explicit
     * tenant. Legacy NULL rows predate tenancy and are quarantined. This is a raw
     * DB::table() query (pgvector distance ops aren't Eloquent-expressible),
     * so no Eloquent global scope can protect it — the caller MUST pass
     * $businessId explicitly. Passing null returns no results.
     */
    public static function semanticSearch(array $embedding, int $topK = 10, ?string $type = null, ?string $category = null, ?string $businessId = null): Collection
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return collect();
        }
        if ($businessId === null) {
            return collect();
        }

        $safeFloats = array_map('floatval', $embedding);
        $vec = '['.implode(',', $safeFloats).']';
        $query = DB::table('context_graph_nodes')
            ->selectRaw('*, 1 - (embedding <=> ?::vector) as similarity', [$vec])
            ->whereRaw('1 - (embedding <=> ?::vector) >= 0.6', [$vec])
            ->where('business_id', $businessId)
            ->orderByRaw('embedding <=> ?::vector', [$vec])
            ->limit($topK);
        if ($type) {
            $query->where('type', $type);
        }
        if ($category) {
            $query->where('category', $category);
        }

        return $query->get();
    }

    public function markAccessed(): void
    {
        $this->increment('access_count');
        $this->update(['last_accessed_at' => now()]);
    }
}
