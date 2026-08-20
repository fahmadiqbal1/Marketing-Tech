<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\Skills\SkillExecutorService;
use App\Workflows\WorkflowTaskRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Gate 0 containment: the legacy executable skills system (skill_exec) is
 * retired pending a governed skill framework, and must be genuinely
 * unreachable — not merely believed unreachable.
 *
 * It WAS believed unreachable on the grounds that its only producer
 * (WorkflowDispatcher::dispatch()) has no callers. An adversarial audit
 * (2026-08-21) showed that reasoning was incomplete: WorkflowStateMachine's
 * LLM planner prompt explicitly offered skill_exec as an available task
 * type, so the planner could emit one and WorkflowTaskRunner would run it.
 *
 * Enforcement now sits at two independent layers, so a stored plan, a legacy
 * row, or any future producer still hits the retirement decision.
 */
class ExecutableSkillsDisabledTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_planner_prompt_no_longer_offers_skill_exec(): void
    {
        $prompt = (new \ReflectionClass(\App\Workflows\WorkflowStateMachine::class))
            ->getFileName();
        $source = file_get_contents($prompt);

        // The prompt block that lists available task types must not advertise
        // skill_exec to the model.
        $this->assertStringNotContainsString(
            '- skill_exec: execute a registered skill',
            $source,
            'Planner prompt must not offer skill_exec while executable skills are retired.'
        );
        $this->assertStringNotContainsString('"agent_run|skill_exec|media_process"', $source);
    }

    public function test_the_service_refuses_to_execute_a_skill_while_disabled(): void
    {
        $this->assertFalse(config('agents.executable_skills_enabled'), 'must default to disabled');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Executable skills are disabled/');

        app(SkillExecutorService::class)->execute('any_skill', []);
    }

    public function test_a_skill_exec_task_fails_rather_than_running(): void
    {
        Queue::fake();

        $business = Business::factory()->create();
        $workflow = Workflow::create([
            'business_id'   => $business->id,
            'name'          => 'Legacy plan',
            'type'          => 'agent_dag',
            'status'        => Workflow::STATUS_TASK_EXECUTION,
            'user_id'       => 0,
            'chat_id'       => 0,
            'input_payload' => ['instruction' => 'do the thing'],
        ]);

        // A skill_exec task arriving from a stored/legacy plan — exactly the
        // case the prompt change alone would not cover.
        $task = WorkflowTask::create([
            'business_id' => $business->id,
            'workflow_id' => $workflow->id,
            'name'        => 'Legacy skill task',
            'type'        => 'skill_exec',
            'skill_name'  => 'some_registered_skill',
            'status'      => 'pending',
            'sequence'    => 0,
            'max_retries' => 0,
        ]);

        app(WorkflowTaskRunner::class)->execute($task, $workflow);

        $task->refresh();
        $this->assertSame('failed', $task->status);
        $this->assertStringContainsString('skill_exec is disabled', (string) $task->error_message);
    }
}
