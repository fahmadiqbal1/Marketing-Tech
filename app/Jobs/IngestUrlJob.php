<?php

namespace App\Jobs;

use App\Models\Business;
use App\Services\AI\AiTierService;
use App\Services\AI\AnthropicService;
use App\Services\AiCostTrackerService;
use App\Services\Knowledge\VectorStoreService;
use App\Services\LessonService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Fetch a URL the owner shared, COMPREHEND it (not just store raw HTML), file
 * the understanding into the knowledge base, and distill reusable lessons about
 * what works — e.g. "what content medical facilities post on social media".
 *
 *   Article / web page → fetch HTML → strip to readable text → LLM analysis.
 *   Instagram URL      → extract og: meta (caption + preview image). If an
 *                        image is found, run Claude Vision on it. (IG blocks
 *                        full server-side scraping; og-meta is the best we get
 *                        without the owner screenshotting the post.)
 *
 * Output goes to:
 *   - knowledge_base (category 'research', business-scoped) for RAG retrieval
 *   - ReasoningBank lessons (shared by default — content patterns generalise)
 *   - a Telegram summary back to the owner so they see what was understood.
 */
class IngestUrlJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 120;

    public function __construct(
        public readonly string  $businessId,
        public readonly string  $url,
        public readonly ?int    $chatId  = null,   // to report back on Telegram
        public readonly ?string $purpose = null,   // why the owner shared it
    ) {
        $this->onQueue('low');
    }

    public function handle(
        AiTierService        $ai,
        AnthropicService     $anthropic,
        AiCostTrackerService $costs,
        VectorStoreService   $vectorStore,
        LessonService        $lessons,
    ): void {
        $business = Business::find($this->businessId);
        if (! $business) return;

        if ($costs->canSpend($business, 0.06) === 'capped') {
            $this->reply($business, '⚠️ AI budget cap reached — can\'t analyse that link right now.');
            return;
        }

        $isInstagram = (bool) preg_match('#instagram\.com#i', $this->url);

        try {
            $extracted = $isInstagram
                ? $this->extractInstagram($anthropic, $business)
                : $this->extractArticle();
        } catch (\Throwable $e) {
            Log::warning('[IngestUrl] fetch failed', ['url' => $this->url, 'error' => $e->getMessage()]);
            $this->reply($business, "⚠️ Couldn't read that link ({$e->getMessage()}). "
                . ($isInstagram ? "Instagram blocks scraping — screenshot the post and send it to me instead, I'll read the image." : ''));
            return;
        }

        if (trim($extracted['text']) === '') {
            $this->reply($business, $isInstagram
                ? "Instagram didn't return readable content for that link. Screenshot the post and send it to me — I'll analyse the image directly."
                : "That page returned no readable text.");
            return;
        }

        // Comprehend — analyse for marketing-content patterns, not just summarise.
        $purposeLine = $this->purpose ?: 'understand what content style/topics work for this kind of business on social media';

        // Pull EVERYTHING we already know (own + shared) so the model only
        // surfaces NOVEL patterns. Must be the full set, not an FTS-filtered
        // subset — otherwise reworded duplicates slip through.
        $alreadyKnown = $lessons->allInScope($business->id, 80);
        $knownBlock = empty($alreadyKnown)
            ? '(nothing yet)'
            : implode("\n", array_map(fn ($l) => "- {$l}", $alreadyKnown));

        $system = <<<SYS
You are a social-media content strategist analysing source material for
{$business->name} (a healthcare business). The owner shared this so we can
{$purposeLine}.

We ALREADY know these lessons — do NOT repeat any of them, even reworded. Only
surface genuinely NEW patterns/lessons not covered below:
{$knownBlock}

Analyse the content and return via the structured tool:
- summary: 2-4 sentences on what this source IS and its main substance.
- content_patterns: 3-6 concrete, reusable observations about the SOCIAL MEDIA
  CONTENT approach shown or described (post formats, hooks, tone, topics,
  CTAs, visual style, posting cadence). Be specific and actionable.
- applicable_lessons: 2-4 imperative lessons we should apply to OUR content,
  each one sentence (e.g. "Open patient-education posts with a relatable
  symptom question, not a service name.").
SYS;

        $schema = [
            'name'   => 'url_analysis',
            'schema' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'properties'           => [
                    'summary'            => ['type' => 'string'],
                    'content_patterns'   => ['type' => 'array', 'items' => ['type' => 'string']],
                    'applicable_lessons' => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required'             => ['summary', 'content_patterns', 'applicable_lessons'],
            ],
        ];

        try {
            $analysis = $ai->forBusiness($business->id)->chat(
                tier:         'standard',
                messages:     [['role' => 'user', 'content' => "URL: {$this->url}\n\nExtracted content:\n\"\"\"\n" . Str::limit($extracted['text'], 12000) . "\n\"\"\"" ]],
                systemPrompt: $system,
                maxTokens:    1500,
                temperature:  null,
                jsonSchema:   $schema,
            );
        } catch (\Throwable $e) {
            Log::warning('[IngestUrl] analysis failed: ' . $e->getMessage());
            $this->reply($business, '⚠️ Read the link but couldn\'t analyse it. Try again later.');
            return;
        }

        $summary  = $extracted['title'] ? "[{$extracted['title']}] " : '';
        $summary .= $analysis['summary'] ?? '';
        $patterns = $analysis['content_patterns']   ?? [];
        $applic   = $analysis['applicable_lessons'] ?? [];

        // 1) Store the comprehension in the knowledge base for RAG retrieval —
        //    but only once per source. Re-ingesting the same URL replaces the
        //    prior copy instead of piling up duplicates.
        try {
            // Business-scoped — was matching by category+source alone across
            // ALL tenants, so two clients ingesting the same URL (e.g. a
            // shared competitor page) would each delete the other's prior
            // research entry. Found live via adversarial audit, 2026-08-20.
            \App\Models\KnowledgeBase::withoutGlobalScopes()
                ->where('category', 'research')
                ->where('source', $this->url)
                ->where('business_id', $this->businessId)
                ->get(['id'])
                ->each(function ($r) {
                    \App\Models\KnowledgeBase::withoutGlobalScopes()
                        ->where('id', $r->id)->orWhere('parent_id', $r->id)->forceDelete();
                });

            $vectorStore->store(
                title:      'Research: ' . ($extracted['title'] ?: parse_url($this->url, PHP_URL_HOST)),
                content:    "Source: {$this->url}\n\n{$summary}\n\nContent patterns observed:\n- " . implode("\n- ", $patterns),
                tags:       ['research', 'social_media', 'competitor_or_reference'],
                category:   'research',
                source:     $this->url,
                businessId: $this->businessId,
            );
        } catch (\Throwable $e) {
            Log::info('[IngestUrl] vectorStore.store skipped: ' . $e->getMessage());
        }

        // 2) Distill applicable lessons into the ReasoningBank (shared — content
        //    patterns for healthcare social media generalise across clinics).
        //    Semantic novelty filter first: only record lessons not already
        //    covered (in meaning) by existing ones, so overlapping links don't
        //    duplicate knowledge.
        // Scope = shared (null); authenticate the novelty LLM with the ingesting
        // tenant's key so it doesn't fall back to a stale env key.
        $novel = $lessons->filterNovel(null, $applic, $this->businessId);
        foreach ($novel as $lesson) {
            $lessons->record(
                businessId: null, // shared skill
                signalType: 'research',
                title:      Str::limit($lesson, 60),
                lesson:     $lesson,
                tags:       ['social_media', 'healthcare', 'from_url'],
            );
        }
        $applic = $novel; // report only what was actually newly learned

        // 3) Report back to the owner.
        $reply  = "✅ *Studied that link.*\n\n";
        $reply .= "*What it is:* " . Str::limit($summary, 400) . "\n\n";
        if ($patterns) {
            $reply .= "*Content patterns I noticed:*\n" . collect($patterns)->take(5)->map(fn ($p) => "• {$p}")->implode("\n") . "\n\n";
        }
        if ($applic) {
            $reply .= "*Lessons I'll apply to our posts:*\n" . collect($applic)->take(4)->map(fn ($l) => "→ {$l}")->implode("\n");
        }
        $this->reply($business, $reply);

        Log::info('[IngestUrl] done', [
            'business'  => $business->slug,
            'url'       => $this->url,
            'instagram' => $isInstagram,
            'lessons'   => count($applic),
        ]);
    }

    /** Fetch a normal web page and reduce to readable text. */
    private function extractArticle(): array
    {
        $resp = Http::withHeaders([
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36',
            'Accept'     => 'text/html,application/xhtml+xml',
        ])->timeout(30)->get($this->url);

        if ($resp->failed()) {
            throw new \RuntimeException('HTTP ' . $resp->status());
        }
        $html = $resp->body();

        // Title
        $title = '';
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) {
            $title = trim(html_entity_decode(strip_tags($m[1])));
        }

        // Strip script/style/nav/footer, then tags → text.
        $html = preg_replace('#<(script|style|noscript|svg|head|nav|footer|header)[^>]*>.*?</\1>#is', ' ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);
        $text = preg_replace('/\s+/', ' ', $text);

        return ['title' => $title, 'text' => trim($text)];
    }

    /** Best-effort Instagram extraction via og: meta + Vision on the preview image. */
    private function extractInstagram(AnthropicService $anthropic, Business $business): array
    {
        $resp = Http::withHeaders([
            'User-Agent' => 'Mozilla/5.0 (compatible; facebookexternalhit/1.1)',
        ])->timeout(20)->get($this->url);

        $html  = $resp->ok() ? $resp->body() : '';
        $title = $this->ogTag($html, 'og:title');
        $desc  = $this->ogTag($html, 'og:description'); // often the caption
        $image = $this->ogTag($html, 'og:image');

        $text = trim(($title ? "Title: {$title}\n" : '') . ($desc ? "Caption/desc: {$desc}\n" : ''));

        // If we got a preview image, let Claude Vision read it for content cues.
        if ($image) {
            try {
                $bytes = Http::timeout(20)->get($image)->body();
                if ($bytes) {
                    $vision = $anthropic->forBusiness($business->id)->visionDescribe(
                        base64Image: base64_encode($bytes),
                        mediaType:   'image/jpeg',
                        businessName: $business->name,
                    );
                    if (! empty($vision['description'])) {
                        $text .= "\nVisual (from preview image): " . $vision['description'];
                    }
                }
            } catch (\Throwable $e) {
                Log::info('[IngestUrl] IG image vision skipped: ' . $e->getMessage());
            }
        }

        return ['title' => $title ?: 'Instagram post', 'text' => $text];
    }

    private function ogTag(string $html, string $property): string
    {
        if (preg_match('#<meta[^>]+property=["\']' . preg_quote($property, '#') . '["\'][^>]+content=["\'](.*?)["\']#is', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
        }
        if (preg_match('#<meta[^>]+content=["\'](.*?)["\'][^>]+property=["\']' . preg_quote($property, '#') . '["\']#is', $html, $m)) {
            return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5));
        }
        return '';
    }

    private function reply(Business $business, string $text): void
    {
        if (! $this->chatId) return;
        try {
            app(\App\Services\Telegram\TelegramBotService::class)
                ->forBusiness($business, app(\App\Services\ApiCredentialService::class))
                ->sendMessage($this->chatId, $text, [], 'Markdown');
        } catch (\Throwable $e) {
            Log::info('[IngestUrl] reply failed: ' . $e->getMessage());
        }
    }
}
