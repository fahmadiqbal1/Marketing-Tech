<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

/**
 * Tenant + shared visibility scope.
 *
 * Used by models that should expose BOTH the current tenant's own rows AND
 * shared/global rows (business_id IS NULL). KnowledgeBase is the primary user —
 * universal doctrines, frameworks and playbooks live as shared (NULL) so every
 * tenant inherits the platform's accumulated brain, while tenant-specific items
 * (brand profile, voice, custom services) stay scoped to one business.
 *
 * Parity with BusinessScope:
 *   - In queue/worker contexts (no auth) the scope is a no-op so agents see all rows.
 *   - Superadmins are not narrowed.
 */
class TenantOrSharedScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (Auth::check() && Auth::user()->business_id && ! Auth::user()->isSuperAdmin()) {
            $bid   = Auth::user()->business_id;
            $table = $model->getTable();
            $builder->where(function ($q) use ($table, $bid) {
                $q->where($table . '.business_id', $bid)
                  ->orWhereNull($table . '.business_id');
            });
        }
    }
}
