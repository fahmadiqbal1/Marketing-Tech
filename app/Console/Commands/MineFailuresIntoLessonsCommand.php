<?php

namespace App\Console\Commands;

use App\Jobs\DistillLessonJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Mines the failed_jobs table for recurring errors and distills each distinct
 * failure signature into a SHARED ReasoningBank lesson — so the system learns
 * from its own mistakes (e.g. "TikTok API host is open.tiktokapis.com, not
 * open.tiktok.com — the latter 404s"). Runs on a schedule; only processes
 * failures newer than the last run.
 */
class MineFailuresIntoLessonsCommand extends Command
{
    protected $signature = 'lessons:mine-failures {--since= : ISO timestamp override}';
    protected $description = 'Distill recurring queue failures into shared ReasoningBank lessons.';

    private const CURSOR_KEY = 'lessons:failures:last_mined_at';

    public function handle(): int
    {
        $since = $this->option('since')
            ?: Cache::get(self::CURSOR_KEY, now()->subDays(7)->toIso8601String());

        $rows = DB::table('failed_jobs')
            ->where('failed_at', '>', $since)
            ->orderBy('failed_at')
            ->limit(500)
            ->get(['payload', 'exception', 'failed_at']);

        if ($rows->isEmpty()) {
            $this->info('No new failures to mine.');
            Cache::put(self::CURSOR_KEY, now()->toIso8601String());
            return self::SUCCESS;
        }

        // Group by a normalised exception signature so we distill each distinct
        // recurring problem ONCE, not per-occurrence.
        $clusters = [];
        foreach ($rows as $r) {
            $firstLine = strtok((string) $r->exception, "\n");
            // Strip volatile bits (ids, line numbers, hashes) for grouping.
            $sig = preg_replace('/[0-9a-f]{8,}|\d+/i', '#', (string) $firstLine);
            $sig = mb_substr(trim($sig), 0, 200);
            $job = $this->jobNameFrom($r->payload);
            $key = $job . '|' . $sig;
            $clusters[$key] ??= ['count' => 0, 'job' => $job, 'example' => $firstLine];
            $clusters[$key]['count']++;
        }

        $dispatched = 0;
        foreach ($clusters as $cluster) {
            // Distill as a SHARED lesson (mistakes are platform-level, not tenant).
            DistillLessonJob::dispatch(
                businessId: null,
                signalType: 'mistake',
                rawSignal:  "A queue job failed {$cluster['count']}x.\nJob: {$cluster['job']}\nError: {$cluster['example']}\n"
                          . "Distill the root-cause avoidance rule a developer/agent should remember.",
                scopeHint:  'shared',
            );
            $dispatched++;
        }

        Cache::put(self::CURSOR_KEY, now()->toIso8601String());
        $this->info("Mined {$rows->count()} failures → {$dispatched} distinct lesson(s) dispatched.");
        return self::SUCCESS;
    }

    private function jobNameFrom(string $payload): string
    {
        $data = json_decode($payload, true);
        return $data['displayName'] ?? ($data['data']['commandName'] ?? 'unknown_job');
    }
}
