<?php

use App\Models\Business;
use Illuminate\Database\Migrations\Migration;

/**
 * ComplianceFilterService::resolveDomain() has always fallen back to
 * 'general' (empty ruleset) because nothing ever set
 * settings.compliance_domain — not for any tenant, including this
 * platform's one real production business, a Pakistani healthcare clinic,
 * for which the PMC-specific 'healthcare_pk' rule pack was fully built and
 * simply never turned on. Idempotent and safe to run against any DB: only
 * touches a business whose name/slug matches "aviva" and only if the
 * setting isn't already explicitly configured.
 */
return new class extends Migration
{
    public function up(): void
    {
        Business::query()
            ->where(function ($q) {
                $q->where('name', 'ilike', '%aviva%')
                  ->orWhere('slug', 'ilike', '%aviva%');
            })
            ->get()
            ->each(function (Business $business) {
                $settings = $business->settings ?? [];
                if (! empty($settings['compliance_domain'])) {
                    return;
                }
                $settings['compliance_domain'] = 'healthcare_pk';
                $business->update(['settings' => $settings]);
            });
    }

    public function down(): void
    {
        // Intentionally not reversed — this only ever sets a domain when one
        // was never configured; reversing could clobber a value an operator
        // has since set deliberately via the admin UI.
    }
};
