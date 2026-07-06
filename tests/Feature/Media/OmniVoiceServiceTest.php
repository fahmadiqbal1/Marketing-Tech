<?php

namespace Tests\Feature\Media;

use App\Models\SystemEvent;
use App\Services\Media\OmniVoiceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * OmniVoice-Studio replaced ElevenLabs as the TTS backend (see CLAUDE.md
 * "Media resilience" + docs/media-services.md). Covers the two contracts
 * that matter for every caller of MediaGenerationService::generateVoiceover():
 *   - a healthy OmniVoice call stores audio and returns the documented shape
 *   - an unreachable OmniVoice never throws — callers must be able to
 *     tolerate a null return and continue without a voiceover
 */
class OmniVoiceServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    public function test_speak_stores_audio_and_returns_expected_shape_on_success(): void
    {
        Http::fake([
            '*/v1/audio/speech' => Http::response('FAKE_MP3_BYTES', 200),
        ]);

        $result = app(OmniVoiceService::class)->speak('Welcome to Aviva Healthcare.');

        $this->assertIsArray($result);
        $this->assertTrue($result['success']);
        $this->assertSame('omnivoice', $result['source']);
        $this->assertSame('alloy', $result['voice']);
        $this->assertNotEmpty($result['storage_key']);
        $this->assertStringStartsWith('generated/audio/', $result['storage_key']);
        $this->assertStringEndsWith('.mp3', $result['storage_key']);

        Storage::disk('local')->assertExists($result['storage_key']);
        $this->assertSame('FAKE_MP3_BYTES', Storage::disk('local')->get($result['storage_key']));
    }

    public function test_speak_returns_null_and_never_throws_when_connection_is_refused(): void
    {
        Http::fake(function () {
            throw new ConnectionException('Connection refused');
        });

        $result = app(OmniVoiceService::class)->speak('Welcome to Aviva Healthcare.');

        $this->assertNull($result);

        $this->assertDatabaseHas('system_events', [
            'event_type' => 'media.omnivoice.unavailable',
            'severity'   => 'warning',
        ]);
    }

    public function test_speak_returns_null_without_calling_http_when_disabled(): void
    {
        config(['media.omnivoice.enabled' => false]);
        Http::fake(); // any call would fail the test via assertNothingSent below

        $result = app(OmniVoiceService::class)->speak('Welcome to Aviva Healthcare.');

        $this->assertNull($result);
        Http::assertNothingSent();
    }

    public function test_health_returns_true_when_backend_reports_ok(): void
    {
        Http::fake([
            '*/health' => Http::response(['status' => 'ok', 'version' => '0.3.6'], 200),
        ]);

        $this->assertTrue(app(OmniVoiceService::class)->health());
    }

    public function test_health_returns_false_on_failure(): void
    {
        Http::fake([
            '*/health' => Http::response(null, 500),
        ]);

        $this->assertFalse(app(OmniVoiceService::class)->health());
    }
}
