<?php

namespace Tests\Feature;

use App\Jobs\AssessBusinessProfileJob;
use App\Jobs\UnderstandBusinessJob;
use App\Models\Business;
use App\Models\KnowledgeBase;
use App\Services\AI\AiTierService;
use App\Services\BusinessProfileService;
use App\Services\Knowledge\VectorStoreService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression test for a real production defect: UnderstandBusinessJob read
 * json_decode($resp['content'] ?? '', true), but AnthropicService::chat() with
 * a jsonSchema returns the decoded structured array DIRECTLY (see
 * AnthropicService::chat()'s tool_use unwrap, and how every other job —
 * GenerateCampaignConceptJob, AssessBusinessProfileJob — consumes $resp).
 *
 * $resp['content'] was therefore always null, json_decode('', true) always
 * null, and the job always logged "AI returned unusable payload" and returned
 * early. Every business ever onboarded with a website URL got NO automated
 * profile enrichment — discovered by actually creating a real client
 * (Aviva Healthcare) through the operator UI and checking the result, not by
 * reading the code.
 */
class UnderstandBusinessJobTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::factory()->create(['is_active' => true]);

        $profile = app(BusinessProfileService::class)->for($this->business);
        $profile->assessment_metadata = ['sources' => ['website' => 'https://example-clinic.test']];
        $profile->save();

        // Real page content, long enough to clear the 200-char scrape floor.
        Http::fake([
            'example-clinic.test/*' => Http::response(
                '<html><body>' . str_repeat('<p>Quality healthcare services in Faisalabad. </p>', 20) . '</body></html>',
                200,
            ),
        ]);
    }

    private function structuredResponse(): array
    {
        return [
            'description'   => 'A multi-service clinic in Faisalabad offering diagnostics and specialist care.',
            'services'      => ['General Physician', 'Cardiology', 'Laboratory'],
            'audience'      => 'Local families seeking accessible healthcare',
            'tone_of_voice' => 'Warm, reassuring, professional',
            'key_facts'     => ['Located in Faisalabad', 'Multiple specialities under one roof'],
        ];
    }

    public function test_a_realistic_structured_response_populates_the_profile(): void
    {
        Bus::fake([AssessBusinessProfileJob::class]);

        $this->mock(AiTierService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            // This IS the real return shape: the decoded array directly, no
            // 'content' wrapper key. Reproduces the bug precisely.
            $mock->shouldReceive('chat')->once()->andReturn($this->structuredResponse());
        });

        (new UnderstandBusinessJob($this->business->id))->handle(
            app(BusinessProfileService::class),
            app(AiTierService::class),
            app(VectorStoreService::class),
        );

        $profile = app(BusinessProfileService::class)->for($this->business->fresh());

        $this->assertSame(
            'A multi-service clinic in Faisalabad offering diagnostics and specialist care.',
            $profile->identity['description'],
        );
        $this->assertSame(['General Physician', 'Cardiology', 'Laboratory'], $profile->services['scraped_list']);
        $this->assertSame('Local families seeking accessible healthcare', $profile->target_audience['scraped']);
        $this->assertSame('Warm, reassuring, professional', $profile->brand_voice['scraped_tone']);
        $this->assertNotNull($profile->assessment_metadata['last_website_scan'] ?? null);
    }

    public function test_it_writes_business_scoped_knowledge_for_rag(): void
    {
        Bus::fake([AssessBusinessProfileJob::class]);

        $this->mock(AiTierService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('chat')->once()->andReturn($this->structuredResponse());
        });

        (new UnderstandBusinessJob($this->business->id))->handle(
            app(BusinessProfileService::class),
            app(AiTierService::class),
            app(VectorStoreService::class),
        );

        $entry = KnowledgeBase::withoutGlobalScopes()
            ->where('business_id', $this->business->id)
            ->where('category', 'business-context')
            ->first();

        $this->assertNotNull($entry, 'website scan must leave a business-context knowledge entry');
        $this->assertStringContainsString('Faisalabad', $entry->content);
    }

    public function test_it_chains_assess_business_profile_job(): void
    {
        Bus::fake([AssessBusinessProfileJob::class]);

        $this->mock(AiTierService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            $mock->shouldReceive('chat')->once()->andReturn($this->structuredResponse());
        });

        (new UnderstandBusinessJob($this->business->id))->handle(
            app(BusinessProfileService::class),
            app(AiTierService::class),
            app(VectorStoreService::class),
        );

        Bus::assertDispatched(AssessBusinessProfileJob::class, fn ($job) => $job->businessId === $this->business->id);
    }

    public function test_a_genuinely_malformed_response_is_still_rejected(): void
    {
        Bus::fake([AssessBusinessProfileJob::class]);

        $this->mock(AiTierService::class, function ($mock) {
            $mock->shouldReceive('forBusiness')->andReturnSelf();
            // Missing 'description' entirely — must still be treated as unusable.
            $mock->shouldReceive('chat')->once()->andReturn(['services' => ['X']]);
        });

        (new UnderstandBusinessJob($this->business->id))->handle(
            app(BusinessProfileService::class),
            app(AiTierService::class),
            app(VectorStoreService::class),
        );

        Bus::assertNotDispatched(AssessBusinessProfileJob::class);
        $this->assertNull(
            app(BusinessProfileService::class)->for($this->business->fresh())->identity['description'] ?? null,
        );
    }
}
