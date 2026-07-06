<?php

namespace Tests\Feature\Media;

use App\Services\Media\OpenMontageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * OpenMontage replaced Replicate as the video backend (see CLAUDE.md
 * "Media resilience" + docs/media-services.md). OpenMontage has no
 * non-interactive full-pipeline entry point, so renderShortClip() never
 * actually shells out to render a video in these tests — it should bail
 * out gracefully (null) before touching the filesystem/Process at all,
 * either because the feature flag is off or because the install path
 * doesn't exist.
 */
class OpenMontageServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_render_returns_null_when_video_gen_is_disabled(): void
    {
        config(['media.openmontage.enabled' => false]);
        Process::fake();

        $result = app(OpenMontageService::class)->renderShortClip([
            'prompt' => 'A calm clinic reception, 5 seconds, no text overlay.',
        ]);

        $this->assertNull($result);
        Process::assertNothingRan();
    }

    public function test_render_returns_null_and_emits_system_event_when_install_path_is_missing(): void
    {
        config([
            'media.openmontage.enabled' => true,
            'media.openmontage.path'    => '/tmp/definitely-not-a-real-openmontage-install-' . uniqid(),
        ]);
        Process::fake();

        $result = app(OpenMontageService::class)->renderShortClip([
            'prompt' => 'A calm clinic reception, 5 seconds, no text overlay.',
        ]);

        $this->assertNull($result);
        Process::assertNothingRan();

        $this->assertDatabaseHas('system_events', [
            'event_type' => 'media.openmontage.not_installed',
            'severity'   => 'info',
        ]);
    }

    public function test_render_returns_null_for_an_empty_prompt(): void
    {
        config(['media.openmontage.enabled' => true]);
        Process::fake();

        $result = app(OpenMontageService::class)->renderShortClip(['prompt' => '   ']);

        $this->assertNull($result);
        Process::assertNothingRan();
    }
}
