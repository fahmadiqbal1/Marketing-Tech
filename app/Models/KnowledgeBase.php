<?php

namespace App\Models;

use App\Models\Scopes\TenantOrSharedScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class KnowledgeBase extends Model
{
    use HasUuids, SoftDeletes;

    /**
     * Universal doctrines/frameworks/playbooks live as shared rows
     * (business_id = NULL) so every tenant inherits the platform's brain.
     * Tenant-specific knowledge (brand profile, voice, own services, own
     * lessons) stays scoped via business_id. TenantOrSharedScope exposes both
     * to the owner; queue workers (no auth) see all.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(new TenantOrSharedScope);
        static::creating(function (self $model) {
            // Only auto-tenant the row if the caller didn't pass anything. Passing
            // null explicitly (shared) is honoured.
            if (! array_key_exists('business_id', $model->getAttributes())
                && auth()->check() && auth()->user()->business_id) {
                $model->business_id = auth()->user()->business_id;
            }
        });
    }

    protected $table = 'knowledge_base';

    protected $fillable = ['title', 'content', 'category', 'tags', 'source', 'embedding', 'chunk_index', 'parent_id', 'content_hash', 'index_tree', 'node_id', 'business_id', 'ragflow_dataset_id', 'ragflow_doc_id', 'access_count'];

    protected $casts = ['tags' => 'array', 'index_tree' => 'array'];

    public static function semanticSearch(
        array $embedding, int $topK = 5,
        ?string $category = null, array $categories = [],
        ?string $businessId = null,
    ): Collection {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return collect();
        }

        // Sanitize: cast every value to float to prevent injection via non-numeric values.
        // PDO does not support parameterized pgvector literals, so we sanitize explicitly.
        $safeFloats = array_map('floatval', $embedding);
        $vec = '['.implode(',', $safeFloats).']';

        $query = DB::table('knowledge_base')
            ->selectRaw('*, 1 - (embedding <=> ?::vector) as similarity', [$vec])
            ->whereRaw('1 - (embedding <=> ?::vector) >= 0.65', [$vec])
            ->where(function ($query) use ($businessId) {
                $query->whereNull('business_id');
                if ($businessId !== null) {
                    $query->orWhere('business_id', $businessId);
                }
            })
            ->orderByRaw('embedding <=> ?::vector', [$vec])
            ->limit($topK);
        if (! empty($categories)) {
            $query->whereIn('category', $categories);
        } elseif ($category) {
            $query->where('category', $category);
        }

        return $query->get();
    }
}
