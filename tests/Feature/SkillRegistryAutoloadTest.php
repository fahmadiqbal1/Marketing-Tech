<?php

namespace Tests\Feature;

use App\Models\SkillRegistry;
use App\Services\AI\AIRouter;
use App\Services\Skills\SkillExecutorService;
use App\Skills\SkillInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionClass;
use Tests\TestCase;

class SkillRegistryAutoloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_configured_skills_resolve_to_individual_psr4_files(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $classes = config('skills.registered');
        $names = [];
        foreach ($classes as $class) {
            $skill = app($class);
            $this->assertInstanceOf(SkillInterface::class, $skill);
            $relative = str_replace('\\', '/', substr($class, strlen('App\\'))) . '.php';
            $this->assertSame(realpath(app_path($relative)), realpath((new ReflectionClass($class))->getFileName()));
            $names[] = $skill->getName();
            $this->assertIsArray($skill->getInputSchema());
        }
        $this->assertCount(count($classes), array_unique($names));
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_individual_text_skill_executes_through_registry_with_fake_provider(): void
    {
        Http::preventStrayRequests();
        Queue::fake();
        $this->mock(AIRouter::class, function ($mock) {
            $mock->shouldReceive('complete')->once()->andReturn('Synthetic text output');
        });
        // Use a valid existing synthetic registry row, mirroring an already registered skill.
        // Fresh registry seeding has a separate FAH-82 defect: category is NOT NULL.
        $skill = app(\App\Skills\LlmGenerateTextSkill::class);
        SkillRegistry::create([
            'name' => $skill->getName(), 'class' => $skill::class, 'category' => 'content',
            'description' => $skill->getDescription(), 'input_schema' => $skill->getInputSchema(), 'is_active' => true,
        ]);
        $executor = app(SkillExecutorService::class);
        $result = $executor->execute('llm_generate_text', ['prompt' => 'Synthetic test only']);
        $this->assertSame('Synthetic text output', $result['text']);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }
}
