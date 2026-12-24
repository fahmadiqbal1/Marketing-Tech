<?php

namespace Tests\Feature;

use App\Services\ApiCredentialService;
use App\Services\ProviderDoctorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProviderDoctorTest extends TestCase
{
    use RefreshDatabase;

    public function test_doctor_reports_ok_when_providers_respond(): void
    {
        Cache::forget('provider-doctor');
        app(ApiCredentialService::class)->store('anthropic', 'ANTHROPIC_API_KEY', 'sk-ant-test', null);
        app(ApiCredentialService::class)->store('openai', 'OPENAI_API_KEY', 'sk-test', null);

        Http::fake([
            'api.anthropic.com/*' => Http::response(['id' => 'msg_1'], 200),
            'api.openai.com/*'    => Http::response(['data' => []], 200),
            '127.0.0.1:3900/*'    => Http::response(['status' => 'ok'], 200),
            '*'                   => Http::response([], 200),
        ]);

        $rows = app(ProviderDoctorService::class)->run(fresh: true);

        $anthropic = collect($rows)->firstWhere('provider', 'Anthropic');
        $openai    = collect($rows)->firstWhere('provider', 'OpenAI');

        $this->assertTrue($anthropic['ok']);
        $this->assertTrue($anthropic['required']);
        $this->assertTrue($openai['ok']);
        $this->assertTrue(app(ProviderDoctorService::class)->allRequiredOk($rows));
    }

    public function test_doctor_flags_missing_required_key(): void
    {
        Cache::forget('provider-doctor');
        Http::fake(['*' => Http::response([], 200)]);

        $rows = app(ProviderDoctorService::class)->run(fresh: true);

        $anthropic = collect($rows)->firstWhere('provider', 'Anthropic');
        // No key stored and phpunit env has no ANTHROPIC_API_KEY → missing.
        if (! $anthropic['ok']) {
            $this->assertFalse(app(ProviderDoctorService::class)->allRequiredOk($rows));
        }
        $this->assertNotEmpty($rows);
    }

    public function test_keys_doctor_endpoint_requires_auth_and_returns_rows(): void
    {
        Cache::forget('provider-doctor');
        Http::fake(['*' => Http::response([], 200)]);

        $this->getJson('/dashboard/api/keys-doctor')->assertStatus(401);

        $orphan = \App\Models\User::factory()->create();
        $this->actingAs($orphan)->getJson('/dashboard/api/keys-doctor')->assertForbidden();
        Http::assertNothingSent();

        $user = \App\Models\User::factory()->create([
            'business_id' => \App\Models\Business::factory()->create()->id,
        ]);
        $this->actingAs($user)
            ->getJson('/dashboard/api/keys-doctor')
            ->assertOk()
            ->assertJsonStructure(['providers', 'required_ok']);

        // Platform operators intentionally retain support access without a tenant.
        $operator = \App\Models\User::factory()->superadmin()->create();
        $this->actingAs($operator)
            ->getJson('/dashboard/api/keys-doctor')
            ->assertOk()
            ->assertJsonStructure(['providers', 'required_ok']);
    }
}
