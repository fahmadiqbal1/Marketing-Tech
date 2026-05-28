<?php

namespace App\Jobs;

use App\Services\AI\AiTierService;
use App\Services\LessonService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Turns a raw signal (an error, an owner correction, a performance result) into
 * a concise, reusable lesson and stores it in the ReasoningBank. Uses the cheap
 * AI tier — distillation is classification-grade work, not creative writing.
 *
 * The model also decides SCOPE:
 *   - 'shared'   → a generalizable rule (applies to any business) → business_id NULL
 *   - 'business' → specific to this tenant → business_id kept
 */
class DistillLessonJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 60;

    public function __construct(
        public readonly ?string $businessId,
        public readonly string  $signalType,   // mistake | owner_feedback | performance
        public readonly string  $rawSignal,
        public readonly ?string $scopeHint = null, // 'shared' | 'business' | null
    ) {
        $this->onQueue('low');
    }

    public function handle(AiTierService $ai, LessonService $lessons): void
    {
        $signalType = $this->signalType;
        $scopeHintLine = $this->scopeHint
            ? "Strong hint: this lesson is likely '{$this->scopeHint}' scope."
            : '';

        $system = <<<SYS
You distill raw signals from a marketing automation platform into ONE concise,
reusable lesson that will be injected into future AI prompts to make the system
smarter.

Signal type: {$signalType}
{$scopeHintLine}

Rules:
- The lesson must be a single actionable rule or insight, 1-2 sentences, written
  imperatively ("Do X because Y" / "Avoid X — it caused Y").
- Make it GENERAL enough to reuse, but keep any concrete specifics that matter
  (platform names, regulators, error fixes).
- Decide scope:
    'shared'   = a rule true for ANY business on the platform (technical fixes,
                 platform quirks, universal best practices).
    'business' = specific to THIS business (their preferences, their market,
                 their corrections about themselves).
- title: <=8 words, a memorable handle.
- tags: 2-5 short topic tags.
- If the signal is noise / not worth remembering, return should_keep=false.

Return via the structured tool.
SYS;

        $schema = [
            'name'   => 'distilled_lesson',
            'schema' => [
                'type'                 => 'object',
                'additionalProperties' => false,
                'properties'           => [
                    'should_keep' => ['type' => 'boolean'],
                    'title'       => ['type' => 'string'],
                    'lesson'      => ['type' => 'string'],
                    'scope'       => ['type' => 'string', 'enum' => ['shared', 'business']],
                    'tags'        => ['type' => 'array', 'items' => ['type' => 'string']],
                ],
                'required'             => ['should_keep', 'title', 'lesson', 'scope', 'tags'],
            ],
        ];

        try {
            $resp = $ai->forBusiness($this->businessId)->chat(
                tier:         'cheap',
                messages:     [['role' => 'user', 'content' => "Raw signal:\n\"\"\"\n{$this->rawSignal}\n\"\"\"" ]],
                systemPrompt: $system,
                maxTokens:    400,
                temperature:  null,
                jsonSchema:   $schema,
            );
        } catch (\Throwable $e) {
            Log::warning('[DistillLesson] failed: ' . $e->getMessage());
            return;
        }

        if (! ($resp['should_keep'] ?? false) || empty($resp['lesson'])) {
            return;
        }

        // 'shared' → store global (business_id null); 'business' → keep tenant.
        $scopeBusinessId = ($resp['scope'] ?? 'business') === 'shared' ? null : $this->businessId;

        $lessons->record(
            businessId: $scopeBusinessId,
            signalType: $signalType,
            title:      $resp['title']  ?? 'Lesson',
            lesson:     $resp['lesson'],
            tags:       $resp['tags']   ?? [],
        );

        Log::info('[DistillLesson] stored', [
            'signal' => $signalType,
            'scope'  => $resp['scope'] ?? 'business',
            'title'  => $resp['title'] ?? null,
        ]);
    }
}
