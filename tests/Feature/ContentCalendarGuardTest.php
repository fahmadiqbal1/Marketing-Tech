<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\ContentCalendar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The permanent backstop for the "empty draft tasks" bug: ContentCalendar must
 * never persist an ownerless row, nor an empty draft that isn't explicitly
 * awaiting enrichment.
 */
class ContentCalendarGuardTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_without_business_id_throws(): void
    {
        $this->expectException(\DomainException::class);

        // No auth context → business_id stays null → guard fires.
        ContentCalendar::create([
            'title'         => 'Orphan',
            'platform'      => 'instagram',
            'content_type'  => 'post',
            'draft_content' => 'Some real content',
            'status'        => 'draft',
        ]);
    }

    public function test_empty_draft_without_pending_flag_throws(): void
    {
        $business = Business::factory()->create();

        $this->expectException(\DomainException::class);

        ContentCalendar::create([
            'business_id'   => $business->id,
            'title'         => 'Empty draft',
            'platform'      => 'instagram',
            'content_type'  => 'post',
            'draft_content' => '',
            'status'        => 'draft',
        ]);
    }

    public function test_empty_draft_allowed_with_pending_enrichment_flag(): void
    {
        $business = Business::factory()->create();

        $entry = ContentCalendar::create([
            'business_id'   => $business->id,
            'title'         => 'Deferred draft',
            'platform'      => 'instagram',
            'content_type'  => 'post',
            'draft_content' => '',
            'status'        => 'draft',
            'metadata'      => ['pending_enrichment' => true],
        ]);

        $this->assertDatabaseHas('content_calendar', ['id' => $entry->id]);
    }

    public function test_valid_owned_entry_with_content_is_created(): void
    {
        $business = Business::factory()->create();

        $entry = ContentCalendar::create([
            'business_id'   => $business->id,
            'title'         => 'Good entry',
            'platform'      => 'instagram',
            'content_type'  => 'post',
            'draft_content' => 'A complete caption ready to publish.',
            'status'        => 'draft',
            'moderation_status' => 'auto_approved',
        ]);

        $this->assertDatabaseHas('content_calendar', ['id' => $entry->id]);
    }
}
