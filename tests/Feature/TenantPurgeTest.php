<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Candidate;
use App\Models\ContentCalendar;
use App\Models\User;
use App\Services\ApiCredentialService;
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

    /**
     * Production reality this guards against: a superadmin saved their
     * ANTHROPIC_API_KEY while scoped to a business that later got purged for
     * a fresh start. Without re-scoping, that key (and the whole app's only
     * copy of it) would be hard-deleted along with the rest of the tenant's
     * data, and the superadmin's business_id would dangle forever.
     */
    public function test_purge_rescopes_core_credentials_and_clears_superadmin_business_id(): void
    {
        $business   = Business::factory()->create();
        $superadmin = User::factory()->create(['business_id' => $business->id, 'role' => 'superadmin']);

        app(ApiCredentialService::class)->store('anthropic', 'ANTHROPIC_API_KEY', 'sk-ant-real-secret-key', $business->id);

        app(TenantPurgeService::class)->purge($business);

        $this->assertDatabaseMissing('businesses', ['id' => $business->id]);

        // Credential survives, re-scoped to platform level (business_id null).
        $this->assertDatabaseHas('api_credentials', [
            'env_key'     => 'ANTHROPIC_API_KEY',
            'business_id' => null,
        ]);
        $this->assertSame(
            'sk-ant-real-secret-key',
            app(ApiCredentialService::class)->retrieve('ANTHROPIC_API_KEY', null)
        );

        // Superadmin survives (existing guarantee) and no longer points at
        // the deleted business.
        $superadmin->refresh();
        $this->assertNull($superadmin->business_id);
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
