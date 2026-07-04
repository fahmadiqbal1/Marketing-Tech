<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Candidate;
use App\Models\ContentCalendar;
use App\Models\User;
use App\Services\TenantPurgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * TenantPurgeService wipes a client and everything keyed to it, but never a
 * superadmin (agency operator), even if one is attached to the business.
 */
class TenantPurgeTest extends TestCase
{
    use RefreshDatabase;

    public function test_purge_deletes_tenant_and_data_but_keeps_superadmins(): void
    {
        $business = Business::factory()->create();

        $owner  = User::factory()->create(['business_id' => $business->id, 'role' => 'admin']);
        // A regular (non-superadmin) staff user — must be deleted with the tenant.
        $member = User::factory()->create(['business_id' => $business->id, 'role' => 'user']);
        // A superadmin who happens to be attached to this business must SURVIVE.
        $superadmin = User::factory()->create(['business_id' => $business->id, 'role' => 'superadmin']);

        $entry = ContentCalendar::create([
            'business_id'       => $business->id,
            'title'             => 'Test entry',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => 'Real content here',
            'status'            => 'draft',
            'moderation_status' => 'auto_approved',
        ]);

        $candidate = Candidate::create([
            'business_id' => $business->id,
            'name'        => 'Jane Applicant',
        ]);

        app(TenantPurgeService::class)->purge($business);

        // Business row gone
        $this->assertDatabaseMissing('businesses', ['id' => $business->id]);

        // Owner + member gone
        $this->assertDatabaseMissing('users', ['id' => $owner->id]);
        $this->assertDatabaseMissing('users', ['id' => $member->id]);

        // Superadmin survives
        $this->assertDatabaseHas('users', ['id' => $superadmin->id]);

        // Tenant-scoped data gone (hard-deleted, bypassing SoftDeletes)
        $this->assertDatabaseMissing('content_calendar', ['id' => $entry->id]);
        $this->assertDatabaseMissing('candidates', ['id' => $candidate->id]);
    }

    public function test_preview_counts_rows_without_deleting(): void
    {
        $business = Business::factory()->create();
        User::factory()->create(['business_id' => $business->id, 'role' => 'admin']);
        Candidate::create(['business_id' => $business->id, 'name' => 'Preview Candidate']);

        $counts = app(TenantPurgeService::class)->preview($business);

        $this->assertSame(1, $counts['businesses'] ?? null);
        $this->assertGreaterThanOrEqual(1, $counts['candidates'] ?? 0);

        // Dry run must not delete anything.
        $this->assertDatabaseHas('businesses', ['id' => $business->id]);
        $this->assertDatabaseHas('candidates', ['name' => 'Preview Candidate']);
    }
}
