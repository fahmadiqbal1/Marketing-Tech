<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-shot (idempotent) re-classification: promote universal seeded knowledge
 * from a tenant scope to SHARED (business_id = NULL) so every tenant on the
 * platform inherits the platform's brain. A short whitelist of titles stays
 * tenant-scoped because the entry truly is brand-specific (Aviva profile,
 * voice, visual identity, own service list, branded doctrine).
 *
 * Touches three places in lock-step:
 *   - knowledge_base (the canonical rows)
 *   - knowledge_base where category=lesson + tag includes 'doctrine'
 *     (ReasoningBank mirrors of doctrines created by the seeder)
 *   - memory_embeddings rows whose source_id points at the promoted KB rows
 *
 * Only rows the seeder created (source IN seed:agent-kb / seed:doctrine /
 * reasoningbank) are touched — user-imported / agent-learned knowledge is
 * left alone.
 *
 *   php artisan knowledge:reclassify-shared <business_id>
 */
class ReclassifySharedKnowledgeCommand extends Command
{
    protected $signature   = 'knowledge:reclassify-shared {business_id : Tenant to promote FROM (rows currently scoped to this id)}';
    protected $description = 'Promote universal seeded knowledge to shared (business_id=NULL); keep brand-specific entries tenant-scoped.';

    /** Titles that MUST remain tenant-scoped — genuinely Aviva/brand-specific. */
    private const TENANT_TITLES = [
        'Aviva Healthcare — Brand Profile & Facts',
        'Aviva Brand Voice & Tone',
        'Aviva Visual Identity & Brand System',
        'Service-Specific Content Angles for Aviva',
        'Aviva AEO Doctrine: YouTube Wins AI Overviews — Top-Priority Discoverability Channel',
    ];

    public function handle(): int
    {
        $bid = (string) $this->argument('business_id');

        // 1) Knowledge entries seeded by the seeder (incl. doctrines): promote
        //    any whose title is NOT in the tenant whitelist.
        $promotedKb = DB::table('knowledge_base')
            ->where('business_id', $bid)
            ->whereIn('source', ['seed:agent-kb', 'seed:doctrine'])
            ->whereNotIn('title', self::TENANT_TITLES)
            ->update(['business_id' => null]);

        // 2) ReasoningBank lesson rows created for doctrines (LessonService::record
        //    stored these with category=lesson + source=reasoningbank + tag=doctrine).
        //    Promote unless the lesson mirrors the tenant-scoped brand doctrine.
        $tenantLessonTitles = array_map(fn ($t) => 'Doctrine: ' . $t, self::TENANT_TITLES);
        $promotedLessons = DB::table('knowledge_base')
            ->where('business_id', $bid)
            ->where('source', 'reasoningbank')
            ->whereRaw("tags::text LIKE ?", ['%doctrine%'])
            ->whereNotIn('title', $tenantLessonTitles)
            ->update(['business_id' => null]);

        // 3) Mirror onto memory_embeddings: any embedding whose source_id now points
        //    at a shared knowledge_base row is itself promoted to shared.
        $promotedEmb = DB::update(
            "UPDATE memory_embeddings SET business_id = NULL
             WHERE business_id = ?
               AND source_id IN (
                 SELECT id FROM knowledge_base
                 WHERE business_id IS NULL
                   AND source IN ('seed:agent-kb', 'seed:doctrine', 'reasoningbank')
               )",
            [$bid]
        );

        // Tally
        $stillTenant = DB::table('knowledge_base')
            ->where('business_id', $bid)
            ->whereIn('source', ['seed:agent-kb', 'seed:doctrine', 'reasoningbank'])
            ->count();
        $sharedKb = DB::table('knowledge_base')
            ->whereNull('business_id')
            ->whereIn('source', ['seed:agent-kb', 'seed:doctrine', 'reasoningbank'])
            ->count();
        $sharedEmb = DB::table('memory_embeddings')->whereNull('business_id')->count();
        $tenantEmb = DB::table('memory_embeddings')->where('business_id', $bid)->count();

        $this->info("Promoted (knowledge): {$promotedKb} rows.");
        $this->info("Promoted (lessons):   {$promotedLessons} rows.");
        $this->info("Promoted (embeddings):{$promotedEmb} rows.");
        $this->info("--");
        $this->info("Now tenant ({$bid}):  {$stillTenant} KB rows · {$tenantEmb} memory rows (Aviva-specific brand + own data)");
        $this->info("Now shared (NULL):    {$sharedKb} KB rows · {$sharedEmb} memory rows (universal brain — every tenant inherits this)");

        return self::SUCCESS;
    }
}
