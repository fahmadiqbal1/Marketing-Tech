<?php

namespace App\Console\Commands;

use App\Services\ProviderDoctorService;
use Illuminate\Console\Command;

/**
 * keys:doctor — live-verify every configured AI/media/social provider with
 * minimal or free API calls. Exit 1 when a REQUIRED provider (Anthropic)
 * fails; optional providers only warn. Run after every deploy.
 */
class KeysDoctor extends Command
{
    protected $signature   = 'keys:doctor {--fresh : Bypass the 5-minute cache}';
    protected $description = 'Verify all configured provider API keys and local media services are working.';

    public function handle(ProviderDoctorService $doctor): int
    {
        $rows = $doctor->run(fresh: (bool) $this->option('fresh'));

        $this->table(
            ['Provider', 'Source', 'Status', 'Detail'],
            array_map(fn ($r) => [
                $r['provider'],
                $r['source'],
                $r['ok'] ? '<info>OK</info>' : ($r['required'] ? '<error>FAIL</error>' : '<comment>WARN</comment>'),
                $r['detail'],
            ], $rows),
        );

        if (! $doctor->allRequiredOk($rows)) {
            $this->error('A required provider is failing — content generation is impaired.');

            return self::FAILURE;
        }

        $warns = collect($rows)->where('ok', false)->count();
        $this->info($warns === 0 ? 'All providers healthy.' : "Healthy, with {$warns} optional provider(s) degraded.");

        return self::SUCCESS;
    }
}
