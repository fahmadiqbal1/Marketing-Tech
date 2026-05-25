<?php

namespace App\Console\Commands;

use App\Services\Media\MediaGenerationService;
use Illuminate\Console\Command;

/**
 * Test command: render a branded video locally without going through the
 * calendar / agent pipeline. Useful for verifying VPS install and tweaking
 * Remotion template props.
 *
 * Usage:
 *   php artisan video:render ClinicStatsCard
 *   php artisan video:render ClinicStatsCard --props='{"businessName":"X",...}'
 */
class RenderBrandedVideoCommand extends Command
{
    protected $signature = 'video:render
                            {template : Composition id (e.g. ClinicStatsCard)}
                            {--props= : JSON props payload. If omitted, uses template defaults.}
                            {--business= : Business id for tenant key resolution (optional).}';

    protected $description = 'Render a Remotion branded video template to MinIO and print the storage key.';

    public function handle(MediaGenerationService $media): int
    {
        $template = $this->argument('template');
        $propsRaw = $this->option('props');
        $props    = [];

        if ($propsRaw) {
            $props = json_decode($propsRaw, true);
            if (! is_array($props)) {
                $this->error('Invalid --props JSON.');
                return self::FAILURE;
            }
        } else {
            // Sensible default for Aviva so the command works out-of-the-box
            $props = [
                'businessName'    => 'Aviva Healthcare',
                'tagline'         => 'Comprehensive care under one roof',
                'stats'           => [
                    ['label' => 'Services',          'value' => '15+'],
                    ['label' => 'On-site labs',      'value' => '24/7'],
                    ['label' => 'In-house pharmacy', 'value' => 'Yes'],
                ],
                'subtitleUrdu'    => 'Aap ki sehat, hamari zimmedari',
                'ctaText'         => 'Visit AvivaHealthcare.org',
                'logoUrl'         => null,
                'primaryColor'    => '#0d9488',
                'accentColor'     => '#10b981',
                'backgroundColor' => '#0f172a',
            ];
        }

        if ($biz = $this->option('business')) {
            $media->forBusiness($biz);
        }

        $this->info("Rendering [{$template}] — this takes 45-90s on the VPS...");
        $result = $media->renderBrandedVideo($template, $props);

        if (! ($result['success'] ?? false)) {
            $this->error('Render failed: ' . ($result['error'] ?? 'unknown'));
            return self::FAILURE;
        }

        $this->info('Render succeeded.');
        $this->table(['key', 'value'], collect($result)->map(fn ($v, $k) => [$k, is_scalar($v) ? (string) $v : json_encode($v)])->values()->all());

        return self::SUCCESS;
    }
}
