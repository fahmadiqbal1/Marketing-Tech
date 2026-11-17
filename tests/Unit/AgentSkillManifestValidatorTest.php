<?php

namespace Tests\Unit;

use App\Services\AgentSkillManifestValidator;
use Database\Seeders\AgentSkillsSeeder;
use InvalidArgumentException;
use ReflectionMethod;
use Tests\TestCase;

class AgentSkillManifestValidatorTest extends TestCase
{
    public function test_every_deployed_agent_manifest_is_valid_and_versioned(): void
    {
        $method = new ReflectionMethod(AgentSkillsSeeder::class, 'buildManifests');
        $manifests = $method->invoke(new AgentSkillsSeeder);
        $validator = app(AgentSkillManifestValidator::class);

        $this->assertEqualsCanonicalizing(array_keys(config('agents.agents')), array_keys($manifests));

        foreach ($manifests as $agentId => $manifest) {
            $validated = $validator->validate($agentId, $manifest);
            $this->assertGreaterThanOrEqual(1, $validated['version']);
        }
    }

    public function test_it_accepts_a_versioned_manifest_for_a_configured_agent(): void
    {
        config()->set('agents.agents', ['content' => []]);

        $result = app(AgentSkillManifestValidator::class)->validate('content', $this->validManifest());

        $this->assertSame('agent.content', $result['agent_id']);
        $this->assertSame(2, $result['version']);
    }

    public function test_it_rejects_a_manifest_missing_a_required_field(): void
    {
        config()->set('agents.agents', ['content' => []]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('EVALUATION_CRITERIA');

        app(AgentSkillManifestValidator::class)->validate(
            'content',
            str_replace("EVALUATION_CRITERIA: quality\n", '', $this->validManifest()),
        );
    }

    public function test_it_rejects_a_manifest_for_an_unknown_agent(): void
    {
        config()->set('agents.agents', ['content' => []]);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('no configured agent');

        app(AgentSkillManifestValidator::class)->validate('unknown', $this->validManifest());
    }

    private function validManifest(): string
    {
        return <<<'MANIFEST'
ROLE: writer
TOOLS: draft
INPUTS: brief
OUTPUTS: post
CONSTRAINTS: accurate
PRIORITY_KNOWLEDGE_TOPICS: brand
EVALUATION_CRITERIA: quality
VERSION: 2
MANIFEST;
    }
}
