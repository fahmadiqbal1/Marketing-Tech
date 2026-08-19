<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tenancy: business_id = tenant OR NULL — same "own + shared" model as
 * memory_embeddings, not the strict single-tenant BusinessScope most models
 * use. NULL is a deliberate value (a platform-wide server available to every
 * tenant's agents, e.g. the OmniVoice server `media:register-mcp` registers),
 * not an unowned row to be backfilled. Deliberately NOT using the generic
 * BusinessScope class here: it no-ops outside an authenticated HTTP request
 * (see its own docblock), which would silently un-scope every execution-path
 * lookup from a queue worker — the same reason SocialPublisher filters
 * business_id manually instead of relying on it. Every read/write path
 * (DashboardController::apiMcpServers* and McpToolService::resolveServer())
 * must filter "business_id = caller's tenant OR business_id IS NULL"
 * explicitly, in both HTTP and queue-worker contexts.
 */
class McpServer extends Model
{
    use HasUuids;

    protected $table = 'mcp_servers';

    protected $fillable = [
        'business_id',
        'name',
        'transport',
        'command',
        'url',
        'args',
        'env_vars',
        'is_active',
        'capabilities',
        'last_synced_at',
    ];

    protected $casts = [
        'args'           => 'array',
        'env_vars'       => 'array',
        'capabilities'   => 'array',
        'is_active'      => 'boolean',
        'last_synced_at' => 'datetime',
    ];
}
