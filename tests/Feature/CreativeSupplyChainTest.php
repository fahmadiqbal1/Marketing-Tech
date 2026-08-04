<?php

namespace Tests\Feature;

use App\Artifacts\ArtifactKind;
use App\Governance\AutonomyLevel;
use App\Models\Artifact;
use App\Models\Business;
use App\Models\ContentCalendar;
use App\Models\Scopes\BusinessScope;
use App\Models\User;
use App\Services\Creative\CreativeSupplyChain;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Turns one approved idea into governed platform-native variants, tracks
 * lineage, and learns at component level."
 */
class CreativeSupplyChainTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $user;
    private CreativeSupplyChain $chain;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = $this->makePublishReady(Business::factory()->create([
            'autonomy_level' => AutonomyLevel::ApprovalRequired->value,
            'settings'       => ['onboarding_completed' => true],
        ]));
        $this->user  = User::where('business_id', $this->business->id)->first();
        $this->chain = app(CreativeSupplyChain::class);
    }

    private function approvedIdea(array $attrs = []): ContentCalendar
    {
        return ContentCalendar::create(array_merge([
            'business_id'       => $this->business->id,
            'title'             => 'Saturday hours',
            'platform'          => 'instagram',
            'content_type'      => 'post',
            'draft_content'     => "Waiting weeks for an appointment?\nOurs average three days. Book online.",
            'status'            => 'draft',
            'moderation_status' => 'approved',
            'hashtags'          => ['clinic', 'health', 'faisalabad', 'family', 'care', 'booking', 'gp', 'saturday'],
        ], $attrs));
    }

    // ── Fan-out ───────────────────────────────────────────────────

    public function test_one_idea_becomes_platform_variants(): void
    {
        $source = $this->approvedIdea();

        $result = $this->chain->fanOut($source, ['linkedin', 'facebook']);

        $this->assertCount(2, $result['created']);

        $variants = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->whereIn('id', $result['created'])->get();

        $this->assertEqualsCanonicalizing(['linkedin', 'facebook'], $variants->pluck('platform')->all());
    }

    public function test_each_variant_needs_its_own_approval(): void
    {
        $source = $this->approvedIdea();

        $result = $this->chain->fanOut($source, ['linkedin']);

        $variant = ContentCalendar::withoutGlobalScope(BusinessScope::class)->find($result['created'][0]);

        // Approving for Instagram is not approval to publish to LinkedIn.
        $this->assertSame('pending', $variant->moderation_status);
        $this->assertNotEmpty($variant->metadata['policy']['reason']);
    }

    public function test_variants_are_flagged_for_the_existing_enrichment_pipeline(): void
    {
        $source = $this->approvedIdea();
        $result = $this->chain->fanOut($source, ['twitter']);

        $variant = ContentCalendar::withoutGlobalScope(BusinessScope::class)->find($result['created'][0]);

        // The real platform-native rewrite is EnrichCalendarEntryJob's job —
        // it already owns brand voice, compliance and the self-critique pass.
        $this->assertTrue($variant->metadata['pending_enrichment']);
    }

    public function test_the_source_platform_is_skipped(): void
    {
        $result = $this->chain->fanOut($this->approvedIdea(), ['instagram']);

        $this->assertSame([], $result['created']);
        $this->assertStringContainsString('Same platform', $result['skipped'][0]['reason']);
    }

    public function test_an_unsupported_platform_is_refused_not_crashed_on(): void
    {
        $result = $this->chain->fanOut($this->approvedIdea(), ['youtube']);

        $this->assertSame([], $result['created']);
        $this->assertStringContainsString('not supported', $result['skipped'][0]['reason']);
    }

    public function test_fanning_out_twice_does_not_duplicate_a_platform(): void
    {
        $source = $this->approvedIdea();

        $this->chain->fanOut($source, ['linkedin']);
        $second = $this->chain->fanOut($source->fresh(), ['linkedin']);

        $this->assertSame([], $second['created']);
        $this->assertStringContainsString('already exists', $second['skipped'][0]['reason']);
    }

    // ── Lineage ───────────────────────────────────────────────────

    public function test_lineage_links_the_family_from_either_end(): void
    {
        $source = $this->approvedIdea();
        $result = $this->chain->fanOut($source, ['linkedin', 'facebook']);

        $lineage = $this->chain->lineage($result['lineage_id']);

        // Source + 2 variants.
        $this->assertCount(3, $lineage);
        $this->assertSame('source', $source->fresh()->metadata['lineage_role']);

        $variant = ContentCalendar::withoutGlobalScope(BusinessScope::class)->find($result['created'][0]);
        $this->assertSame($source->id, $variant->metadata['derived_from']);
    }

    public function test_lineage_is_recorded_as_a_parented_artifact(): void
    {
        $source = $this->approvedIdea();
        $result = $this->chain->fanOut($source, ['linkedin']);

        $artifact = Artifact::where('business_id', $this->business->id)
            ->ofKind(ArtifactKind::Draft)
            ->firstOrFail();

        $this->assertSame($source->id, $artifact->payload['derived_from']);
        $this->assertSame($result['lineage_id'], $artifact->metadata['lineage_id']);
    }

    // ── Component-level learning ──────────────────────────────────

    public function test_variants_carry_component_tags_for_learning(): void
    {
        $source = $this->approvedIdea();
        $result = $this->chain->fanOut($source, ['linkedin']);

        $components = ContentCalendar::withoutGlobalScope(BusinessScope::class)
            ->find($result['created'][0])->metadata['components'];

        // The opening line ends in "?" — the reusable piece is the hook type,
        // which is what PatternDistiller groups by.
        $this->assertSame('question', $components['hook_type']);
        $this->assertArrayHasKey('format', $components);
        $this->assertGreaterThan(0, $components['length']);
    }

    public function test_hook_types_are_classified_structurally(): void
    {
        $cases = [
            // A question mark wins outright, even with an interrogative opener.
            "Why do so many clinics run late?\nOurs does not."    => 'question',
            // Interrogative opener WITHOUT a question mark is the explainer form.
            "How we cut waiting times to three days.\nHere is what changed." => 'explainer',
            "3 days is our average wait.\nBook online."           => 'number',
            "We are open Saturday mornings.\nBook online."        => 'statement',
        ];

        foreach ($cases as $body => $expected) {
            $source = $this->approvedIdea(['title' => Str_limit($body), 'draft_content' => $body]);
            $result = $this->chain->fanOut($source, ['linkedin']);

            $this->assertSame(
                $expected,
                ContentCalendar::withoutGlobalScope(BusinessScope::class)
                    ->find($result['created'][0])->metadata['components']['hook_type'],
                "Failed for: {$body}",
            );
        }
    }

    public function test_hashtags_are_trimmed_to_platform_convention(): void
    {
        $source = $this->approvedIdea(); // 8 hashtags
        $result = $this->chain->fanOut($source, ['twitter']);

        $variant = ContentCalendar::withoutGlobalScope(BusinessScope::class)->find($result['created'][0]);

        $this->assertCount(3, $variant->hashtags, 'twitter convention is 2-3 tags');
    }

    public function test_tiktok_variants_become_reels(): void
    {
        $result = $this->chain->fanOut($this->approvedIdea(), ['tiktok']);

        $this->assertSame(
            'reel',
            ContentCalendar::withoutGlobalScope(BusinessScope::class)->find($result['created'][0])->content_type,
        );
    }

    // ── HTTP surface ──────────────────────────────────────────────

    public function test_endpoint_fans_out_an_approved_idea(): void
    {
        $source = $this->approvedIdea();

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/content-calendar/{$source->id}/fan-out", ['platforms' => ['linkedin']])
            ->assertCreated()
            ->assertJsonStructure(['created', 'skipped', 'lineage_id']);
    }

    public function test_endpoint_refuses_an_unapproved_idea(): void
    {
        $draft = $this->approvedIdea(['moderation_status' => 'pending']);

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/content-calendar/{$draft->id}/fan-out", ['platforms' => ['linkedin']])
            ->assertStatus(422);
    }

    public function test_endpoint_rejects_an_unsupported_platform_at_validation(): void
    {
        $source = $this->approvedIdea();

        $this->actingAs($this->user)
            ->postJson("/dashboard/api/content-calendar/{$source->id}/fan-out", ['platforms' => ['youtube']])
            ->assertStatus(422);
    }
}

/** Tiny helper so the data-driven test above stays readable. */
function Str_limit(string $s): string
{
    return \Illuminate\Support\Str::limit(str_replace("\n", ' ', $s), 60, '');
}
