<?php

namespace App\Models;

use App\Models\Scopes\BusinessScope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class AiRequest extends Model
{
    /**
     * ai_requests.id is a uuid primary key with no DB-level default (see the
     * 2024_01_01_000013 migration) — without HasUuids, every create() throws
     * a NOT NULL violation on id. AIRouter::logRequest() wraps its create()
     * in try/catch, so this was failing SILENTLY on every real AI call —
     * Gate 4's cost-attribution work (business_id binding, forBusiness()
     * threading) was correctly reaching this line but the row was never
     * actually landing in the table. Found 2026-08-20 the first time this
     * session ran the suite against a real Postgres instead of reading code
     * (AiCostAttributionTest::test_ai_router_stamps_business_id_onto_ai_requests
     * failed with the swallowed insert masked behind a follow-on "transaction
     * aborted" error on the next query in the same test).
     */
    use HasUuids;

    protected $table = 'ai_requests';

    // ai_requests has no updated_at column
    const UPDATED_AT = null;
    protected $fillable = [
        'agent_run_id',
        'agent_task_id',
        'workflow_id',
        'business_id',
        'provider',
        'model',
        'request_type',
        'tokens_in',
        'tokens_out',
        'cost_usd',
        'duration_ms',
        'status',
        'http_status',
        'error_message',
        'retry_number',
        'used_fallback',
        'fallback_model',
        'request_metadata',
        'requested_at',
    ];

    protected $casts = [
        'request_metadata' => 'array',
        'used_fallback'    => 'boolean',
        'cost_usd'         => 'float',
        'requested_at'     => 'datetime',
    ];

    // Use requested_at as the created_at equivalent
    const CREATED_AT = 'requested_at';

    /**
     * Scoped in authenticated HTTP contexts exactly like every other tenant
     * model — no-ops in queue-worker code (agent runs, AiCostTrackerService's
     * cap checks), which already filter business_id explicitly for that
     * reason. Added 2026-08-20 (Gate 6): the dashboard's AI-cost widgets and
     * Agent OS's "spend today" figures had no filter of their own and were
     * summing every tenant's spend for any logged-in business user.
     */
    protected static function booted(): void
    {
        static::addGlobalScope(new \App\Models\Scopes\BusinessScope());
    }
}
