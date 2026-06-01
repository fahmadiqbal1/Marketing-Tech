<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reconcile memory_embeddings whose source_id no longer points at a
 * knowledge_base row. Orphans typically appear when auto-dedupe removes a KB
 * row whose embedding had already been created, OR when the seeder is re-run
 * (content_hash dedup keeps the old embedding; the new KB row gets a new UUID).
 *
 * For each orphan we:
 *   1. Look for a CURRENT KB row whose title is a prefix of the orphan's
 *      content (precise: the seeder writes "<title>\n<content>" into the
 *      embedding's content field, so title-prefix matching is exact).
 *   2. If a sibling embedding already exists for that KB row + source_type
 *      → the orphan is a true duplicate → DELETE it.
 *   3. If no sibling exists → RE-LINK the orphan to that KB row, inheriting
 *      its business_id (shared if KB is shared) and recomputing content_hash
 *      so future remember() calls dedupe correctly.
 *   4. If no KB row matches → KEEP it (unique content we don't want to lose).
 *
 * Defaults to --dry-run for safety. Use --execute to actually modify rows.
 *
 *   php artisan memory:cleanup-orphans               # report only
 *   php artisan memory:cleanup-orphans --execute     # do it
 */
class CleanupOrphanEmbeddingsCommand extends Command
{
    protected $signature   = 'memory:cleanup-orphans {--execute : Apply changes (default is dry-run)} {--verbose-rows : Print every orphan decision}';
    protected $description = 'Re-link or safely delete memory_embeddings whose source_id points at no current knowledge_base row.';

    public function handle(): int
    {
        $execute = (bool) $this->option('execute');
        $verbose = (bool) $this->option('verbose-rows');

        $orphans = DB::table('memory_embeddings as me')
            ->whereNotNull('me.source_id')
            ->whereNotExists(function ($q) {
                $q->select(DB::raw(1))->from('knowledge_base')->whereColumn('id', 'me.source_id');
            })
            ->get(['id', 'business_id', 'source_type', 'source_id', 'content', 'content_hash']);

        $this->line(($execute ? '' : '[DRY-RUN] ') . "Found {$orphans->count()} orphan embeddings.");

        $relinked = 0; $deleted = 0; $kept = 0;
        $relinkedShared = 0; $relinkedTenant = 0;

        foreach ($orphans as $orphan) {
            $prefix = mb_substr((string) $orphan->content, 0, 200, 'UTF-8');

            // Find a current KB row whose title is a prefix of the orphan
            // content (case-insensitive). Largest title wins on ties.
            $kb = DB::selectOne(
                "SELECT id, business_id, title FROM knowledge_base
                 WHERE parent_id IS NULL
                   AND ? ILIKE (title || '%')
                 ORDER BY length(title) DESC
                 LIMIT 1",
                [$prefix]
            );

            if (! $kb) {
                $kept++;
                if ($verbose) {
                    $this->warn(" · KEEP orphan {$orphan->id} (no KB match) — '" . mb_substr($prefix, 0, 80) . "…'");
                }
                continue;
            }

            // Does a sibling already exist for this KB row + source_type?
            $siblingExists = DB::table('memory_embeddings')
                ->where('source_id', $kb->id)
                ->where('source_type', $orphan->source_type)
                ->where('id', '!=', $orphan->id)
                ->exists();

            if ($siblingExists) {
                $deleted++;
                if ($verbose) {
                    $this->info(" · DELETE orphan {$orphan->id} (duplicate of {$kb->id} '{$kb->title}')");
                }
                if ($execute) {
                    DB::table('memory_embeddings')->where('id', $orphan->id)->delete();
                }
            } else {
                $relinked++;
                $kb->business_id === null ? $relinkedShared++ : $relinkedTenant++;
                if ($verbose) {
                    $scope = $kb->business_id === null ? 'shared' : 'tenant';
                    $this->info(" · RELINK orphan {$orphan->id} → {$kb->id} '{$kb->title}' ({$scope})");
                }
                if ($execute) {
                    // Recompute content_hash with the destination scope so future
                    // remember() calls dedupe against this row correctly.
                    $normalised = mb_substr(strtolower(preg_replace('/\s+/', ' ', (string) $orphan->content)), 0, 1000, 'UTF-8');
                    $newHash    = md5(($kb->business_id ?? 'shared') . '|' . $orphan->source_type . '|' . $normalised);
                    DB::table('memory_embeddings')->where('id', $orphan->id)->update([
                        'source_id'    => $kb->id,
                        'business_id'  => $kb->business_id,
                        'content_hash' => $newHash,
                    ]);
                }
            }
        }

        $this->line('');
        $this->info(($execute ? 'Applied' : '[DRY-RUN] Would apply') . ":");
        $this->info("  · re-link to existing KB:   {$relinked}  ({$relinkedShared} shared, {$relinkedTenant} tenant)");
        $this->info("  · delete as true duplicate: {$deleted}");
        $this->info("  · keep (no match — unique): {$kept}");

        if (! $execute) {
            $this->line('');
            $this->warn("This was a DRY-RUN. Add --execute to apply.");
        }
        return self::SUCCESS;
    }
}
