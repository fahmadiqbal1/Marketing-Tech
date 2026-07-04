<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\SystemEvent;
use App\Services\TenantPurgeService;
use Illuminate\Console\Command;

/**
 * Permanently delete a client business and all its data — fresh-start tooling.
 *
 * Without --force this is a dry run: it prints the per-table row counts that
 * WOULD be deleted. With --force it transactionally deletes everything and
 * emits a SystemEvent audit. Superadmins are never deleted.
 *
 *   php artisan tenant:purge aviva-healthcare          # dry run
 *   php artisan tenant:purge aviva-healthcare --force   # actually delete
 */
class TenantPurge extends Command
{
    protected $signature   = 'tenant:purge {business : Business id or slug} {--force : Actually delete (otherwise dry run)}';
    protected $description = 'Permanently delete a client business and every row keyed to it (fresh start).';

    public function handle(TenantPurgeService $purge): int
    {
        $ref = (string) $this->argument('business');

        // id is uuid — querying it with a slug string makes Postgres throw 22P02.
        $business = \Illuminate\Support\Str::isUuid($ref)
            ? Business::find($ref)
            : Business::where('slug', $ref)->first();
        if (! $business) {
            $this->error("No business found matching id or slug: {$ref}");
            return self::FAILURE;
        }

        $this->line("Target: <info>{$business->name}</info> ({$business->slug}) — {$business->id}");

        if (! $this->option('force')) {
            $counts = $purge->preview($business);
            $this->newLine();
            $this->warn('DRY RUN — nothing deleted. Rows that WOULD be deleted:');
            $this->table(
                ['Table', 'Rows'],
                collect($counts)->map(fn ($n, $t) => [$t, $n])->values()->all()
            );
            $this->line('Total rows: <comment>' . array_sum($counts) . '</comment>');
            $this->newLine();
            $this->line("Re-run with <info>--force</info> to permanently delete this client.");
            return self::SUCCESS;
        }

        $name = $business->name;
        $id   = $business->id;

        $deleted = $purge->purge($business);

        SystemEvent::emit(
            'tenant.purged',
            "Purged tenant {$name} ({$id}) via CLI — " . array_sum($deleted) . ' rows deleted',
            'warning',
            'console',
            null,
            Business::class,
            ['business_id' => $id, 'deleted' => $deleted],
        );

        $this->info("Purged {$name}. Deleted " . array_sum($deleted) . ' rows across ' . count($deleted) . ' tables.');

        return self::SUCCESS;
    }
}
