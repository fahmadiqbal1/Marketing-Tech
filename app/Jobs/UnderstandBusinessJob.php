<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\SystemEvent;
use App\Services\AI\AiTierService;
use App\Services\BusinessProfileService;
use App\Services\Knowledge\VectorStoreService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * UnderstandBusinessJob — scrapes the client's website (+ social page metadata)
 * and turns it into structured business understanding:
 *   - raw material merged into BusinessProfile dimensions (marked as scraped)
 *   - a business-scoped knowledge_base entry (category 'business-context') so
 *     every agent retrieves it via RAG
 *   - then AssessBusinessProfileJob re-scores confidence + generates the next
 *     interview questions from the new material (existing Telegram nudge flow)
 *
 * Dispatched when the operator supplies a website URL at client creation, or
 * from the /admin tenant page "Re-scan website" button.
 */
class UnderstandBusinessJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;
    public int $timeout = 120;

    private const SUBPAGES = ['/about', '/about-us', '/services'];
    private const MAX_PAGE_CHARS = 8000;

    public function __construct(public readonly string $businessId)
    {
        $this->onQueue('low');
    }

    public function handle(
        BusinessProfileService $profileSvc,
        AiTierService          $ai,
        VectorStoreService     $vectorStore,
    ): void {
        $business = Business::find($this->businessId);
        if (! $business || ! $business->is_active) {
            return;
        }

        $profile = $profileSvc->for($business);
        $sources = (array) data_get($profile->assessment_metadata, 'sources', []);
        $website = (string) ($sources['website'] ?? '');
        if ($website === '') {
            return;
        }

        $scraped = $this->scrapeWebsite($website);
        $scraped .= $this->scrapeSocialMeta($sources);

        if (mb_strlen(trim($scraped)) < 200) {
            SystemEvent::emit(
                type:       'understand_business.scrape_thin',
                message:    "UnderstandBusiness [{$business->name}]: scrape yielded too little text from {$website} — skipped AI understanding.",
                severity:   'warning',
                source:     'onboarding',
                businessId: $business->id,
            );
            return;
        }

        $resp = $ai->forBusiness($business->id)->chat(
            tier: 'standard',
            messages: [[
                'role'    => 'user',
                'content' => "Scraped website/social text for the business \"{$business->name}\":\n\n{$scraped}",
            ]],
            systemPrompt: 'You analyse a business website and return ONLY structured facts actually present in the text. Never invent services, claims, or numbers.',
            maxTokens: 1200,
            temperature: null,
            jsonSchema: [
                'name'   => 'business_understanding',
                'schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'description'   => ['type' => 'string'],
                        'services'      => ['type' => 'array', 'items' => ['type' => 'string']],
                        'audience'      => ['type' => 'string'],
                        'tone_of_voice' => ['type' => 'string'],
                        'key_facts'     => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                    'required' => ['description', 'services', 'audience', 'tone_of_voice', 'key_facts'],
                ],
            ],
        );

        // AnthropicService::chat() with jsonSchema returns the decoded structured
        // array DIRECTLY (see AnthropicService::chat()'s tool_use unwrap) — $resp
        // has no 'content' key to re-decode. Every previous run of this job hit
        // json_decode('', true) === null and silently no-opped: the automated
        // website-understanding step has never populated a profile.
        $data = $resp;
        if (! is_array($data) || empty($data['description'])) {
            Log::warning('[UnderstandBusiness] AI returned unusable payload', ['business' => $business->slug]);
            return;
        }

        // Merge as raw scraped material — the assessor synthesises + scores it.
        $profile->identity        = array_merge((array) $profile->identity, array_filter([
            'description'    => data_get($profile->identity, 'description') ?: $data['description'],
            'scraped_facts'  => $data['key_facts'],
        ]));
        $profile->services        = array_merge((array) $profile->services, ['scraped_list' => $data['services']]);
        $profile->target_audience = array_merge((array) $profile->target_audience, ['scraped' => $data['audience']]);
        $profile->brand_voice     = array_merge((array) $profile->brand_voice, ['scraped_tone' => $data['tone_of_voice']]);
        $profile->assessment_metadata = array_merge((array) $profile->assessment_metadata, [
            'last_website_scan' => now()->toIso8601String(),
        ]);
        $profile->save();

        // Business-scoped knowledge so every agent run retrieves this via RAG.
        // store() now takes businessId directly — the old pattern (store()
        // first, then a follow-up update() to retroactively tenant-scope the
        // row) left a real window where the row existed as SHARED
        // (business_id=null, visible to every tenant), and if store()'s
        // content-hash dedup ever matched another tenant's existing row, this
        // blind update() would have reassigned THAT tenant's row to this
        // business — found live via adversarial audit, 2026-08-20.
        $vectorStore->store(
            title:      "Business context: {$business->name} (website scan)",
            content:    "DESCRIPTION: {$data['description']}\n\nSERVICES:\n- " . implode("\n- ", $data['services'])
                      . "\n\nAUDIENCE: {$data['audience']}\n\nTONE OF VOICE: {$data['tone_of_voice']}"
                      . "\n\nKEY FACTS:\n- " . implode("\n- ", $data['key_facts']),
            tags:       ['business-context', 'website-scan', $business->slug],
            category:   'business-context',
            source:     $website,
            businessId: $business->id,
        );

        SystemEvent::emit(
            type:       'understand_business.completed',
            message:    "UnderstandBusiness [{$business->name}]: website understood — profile enriched, business-context knowledge stored.",
            severity:   'info',
            source:     'onboarding',
            businessId: $business->id,
        );

        // Let the existing assessor re-score confidence + queue next questions.
        AssessBusinessProfileJob::dispatch($business->id);
    }

    private function scrapeWebsite(string $url): string
    {
        $base = rtrim($url, '/');
        $text = '';
        $fetched = 0;

        foreach (array_merge([''], self::SUBPAGES) as $path) {
            if ($fetched >= 4) {
                break;
            }
            try {
                $resp = Http::withHeaders(['User-Agent' => 'AvivaMarketingBot/1.0 (+business onboarding)'])
                    ->timeout(15)->connectTimeout(8)
                    ->withOptions(['allow_redirects' => ['max' => 3]])
                    ->get($base . $path);
                if ($resp->successful()) {
                    $fetched++;
                    $text .= "\n\n[PAGE {$base}{$path}]\n" . $this->htmlToText($resp->body());
                }
            } catch (\Throwable) {
                // Unreachable page — fine, try the next one.
            }
        }

        return $text;
    }

    /** Best-effort: many platforms block bots — title/meta tags are enough. */
    private function scrapeSocialMeta(array $sources): string
    {
        $text = '';
        foreach (['linkedin', 'facebook', 'instagram'] as $key) {
            $url = (string) ($sources[$key] ?? '');
            if ($url === '') {
                continue;
            }
            try {
                $body = Http::withHeaders(['User-Agent' => 'AvivaMarketingBot/1.0'])
                    ->timeout(10)->connectTimeout(5)->get($url)->body();
                preg_match('#<title[^>]*>(.*?)</title>#si', $body, $t);
                preg_match('#<meta[^>]+(?:name="description"|property="og:description")[^>]+content="([^"]*)"#si', $body, $d);
                $meta = trim(($t[1] ?? '') . ' — ' . ($d[1] ?? ''), " —");
                if ($meta !== '') {
                    $text .= "\n\n[SOCIAL {$key}] " . html_entity_decode(strip_tags($meta));
                }
            } catch (\Throwable) {
                // Blocked or unreachable — expected for some platforms.
            }
        }

        return $text;
    }

    private function htmlToText(string $html): string
    {
        $html = preg_replace('#<(script|style|nav|footer|svg)[^>]*>.*?</\1>#si', ' ', $html) ?? '';
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\s+/u', ' ', $text) ?? '';

        return mb_substr(trim($text), 0, self::MAX_PAGE_CHARS);
    }
}
