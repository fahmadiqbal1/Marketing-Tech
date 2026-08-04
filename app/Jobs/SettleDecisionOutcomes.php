<?php

namespace App\Jobs;

use App\Governance\DecisionJournal;
use App\Models\ContentCalendar;
use App\Models\DecisionRecord;
use App\Models\OutcomeEvent;
use App\Models\Scopes\BusinessScope;
use App\Outcomes\OutcomeStage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Closes the decision journal's loop: attaches what actually happened to each
 * open decision, and states the lesson.
 *
 * A decision is only settled once enough time has passed for an outcome to
 * exist. Settling too early would record "no result" as the result, which is
 * worse than leaving it open.
 */
class SettleDecisionOutcomes implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 300;

    /** Give an approved post this long to actually produce something. */
    private const SETTLE_AFTER_DAYS = 7;

    public function __construct()
    {
        $this->onQueue('low');
    }

    public function handle(DecisionJournal $journal): void
    {
        $open = DecisionRecord::withoutGlobalScope(BusinessScope::class)
            ->open()
            ->where('subject_type', DecisionRecord::SUBJECT_CONTENT)
            ->where('occurred_at', '<', now()->subDays(self::SETTLE_AFTER_DAYS))
            ->limit(200)
            ->get();

        $settled = 0;

        foreach ($open as $record) {
            try {
                [$result, $lesson] = $this->outcomeFor($record);

                if ($journal->attachResult($record->subject_type, $record->subject_id, $result, $lesson)) {
                    $settled++;
                }
            } catch (\Throwable $e) {
                Log::warning('SettleDecisionOutcomes: could not settle', [
                    'decision_id' => $record->id,
                    'error'       => $e->getMessage(),
                ]);
            }
        }

        Log::info('SettleDecisionOutcomes complete', ['settled' => $settled, 'open' => $open->count()]);
    }

    /**
     * @return array{0: array, 1: ?string}
     */
    private function outcomeFor(DecisionRecord $record): array
    {
        $entry = ContentCalendar::withoutGlobalScope(BusinessScope::class)->find($record->subject_id);

        if (! $entry) {
            return [['status' => 'subject_deleted'], 'The content was deleted before an outcome could be measured.'];
        }

        if ($entry->status !== 'published') {
            return [
                ['status' => $entry->status, 'published' => false],
                match ($entry->status) {
                    'failed' => 'Approved but never published — publishing failed. Approval was not the constraint.',
                    'draft'  => 'Approved but returned to draft; it never shipped.',
                    default  => 'Approved but still not published a week later — check the schedule.',
                },
            ];
        }

        $events = OutcomeEvent::withoutGlobalScope(BusinessScope::class)
            ->where('content_calendar_id', $entry->id)
            ->get();

        $qty = fn (OutcomeStage $s) => (int) $events->where('stage', $s->value)->sum('quantity');

        $result = [
            'status'      => 'published',
            'published'   => true,
            'impressions' => $qty(OutcomeStage::Impression),
            'clicks'      => $qty(OutcomeStage::Click),
            'conversions' => $qty(OutcomeStage::Conversion),
        ];

        // The lesson has to be honest about measurement gaps, not invent a
        // verdict from missing data.
        $lesson = match (true) {
            $events->isEmpty() => 'Published, but no metrics were ever recorded against it — this decision cannot be judged.',
            $result['conversions'] > 0 => "Published and produced {$result['conversions']} conversion(s). Worth repeating.",
            $result['clicks'] > 0 => "Published and drew {$result['clicks']} click(s) but no recorded conversions — the content works, the path after the click may not.",
            default => 'Published but drew no measured engagement.',
        };

        return [$result, $lesson];
    }
}
