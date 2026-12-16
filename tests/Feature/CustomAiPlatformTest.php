<?php

namespace Tests\Feature;

use App\Jobs\IngestAiPlatformCapabilities;
use App\Models\CustomAiPlatform;
use App\Models\User;
use App\Services\ApiCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The custom-platform form used to demand an ENV VAR NAME while inviting the
 * user to paste an actual API key (the Groq bug — pasted keys were silently
 * discarded because they never matched the ^[A-Z0-9_]+$ pattern, or were saved
 * as a useless string under `api_key_env` with no key stored anywhere).
 *
 * Fixed contract: the form takes the real key; the controller derives the
 * internal env-key pointer from the platform name and stores the key,
 * encrypted, via ApiCredentialService at platform level (business_id NULL).
 */
class CustomAiPlatformTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // IngestAiPlatformCapabilities dispatches synchronously under
        // QUEUE_CONNECTION=sync in tests and would otherwise make a real
        // outbound HTTP call to the platform's /models endpoint.
        Queue::fake();
    }

    /** The custom-platform registry is platform-wide, so only an operator may write to it. */
    private function operatorPost(string $uri, array $data)
    {
        return $this->actingAs(User::factory()->superadmin()->create())->postJson($uri, $data);
    }

    public function test_creating_a_custom_platform_stores_the_real_api_key_encrypted(): void
    {
        $response = $this->operatorPost('/dashboard/api/custom-platforms', [
            'name'          => 'Groq',
            'website_url'   => 'https://groq.com',
            'api_base_url'  => 'https://api.groq.com/openai/v1',
            'default_model' => 'llama-3.3-70b-versatile',
            'api_key'       => 'gsk_realsecretkeyvalue1234',
            'auth_type'     => 'bearer',
        ]);

        $response->assertCreated();
        $response->assertJson(['created' => true]);

        $platform = CustomAiPlatform::where('name', 'Groq')->first();
        $this->assertNotNull($platform);
        $this->assertSame('CUSTOM_GROQ_API_KEY', $platform->api_key_env);

        // The key must be retrievable via the credential service — platform
        // scoped (business_id null) — and must round-trip to the exact value
        // the user pasted (proves it's encrypted-stored, not the env name).
        $stored = app(ApiCredentialService::class)->retrieve('CUSTOM_GROQ_API_KEY', null);
        $this->assertSame('gsk_realsecretkeyvalue1234', $stored);

        Queue::assertPushed(IngestAiPlatformCapabilities::class);
    }

    public function test_rejects_derived_env_key_collision(): void
    {
        CustomAiPlatform::create([
            'name'          => 'Together AI',
            'api_base_url'  => 'https://api.together.xyz/v1',
            'default_model' => 'llama-3-8b',
            'api_key_env'   => 'CUSTOM_TOGETHER_AI_API_KEY',
            'auth_type'     => 'bearer',
        ]);

        // A different name that slugifies to the same derived env-key.
        $response = $this->operatorPost('/dashboard/api/custom-platforms', [
            'name'          => 'Together-AI',
            'api_base_url'  => 'https://api.together.xyz/v2',
            'default_model' => 'llama-3-70b',
            'api_key'       => 'together-real-secret-key',
            'auth_type'     => 'bearer',
        ]);

        $response->assertStatus(422);
    }

    public function test_requires_a_plausible_api_key(): void
    {
        $response = $this->operatorPost('/dashboard/api/custom-platforms', [
            'name'          => 'ShortKeyPlatform',
            'api_base_url'  => 'https://api.example.com/v1',
            'default_model' => 'model-x',
            'api_key'       => 'short',
            'auth_type'     => 'bearer',
        ]);

        $response->assertStatus(422);
        $this->assertNull(CustomAiPlatform::where('name', 'ShortKeyPlatform')->first());
    }
}
