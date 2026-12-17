<?php

namespace Tests\Feature;

use App\Agents\AgentOrchestrator;
use App\Models\Business;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\AI\AIRouter;
use App\Workflows\PlanGraph;
use App\Workflows\WorkflowStateMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A plan's dependencies must resolve to real tasks, or the plan is refused. They used to be
 * copied verbatim into depends_on_task_id: an LLM writes a NAME (task ids do not exist yet), the
 * name matched nothing, the task was skipped, and review only counted `failed` tasks, so a
 * workflow that had dropped part of its own plan reported success.
 */
class PlanDependenciesTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::factory()->create();
        User::factory()->create(['business_id' => $this->business->id]);
    }

    private function task(string $name, $dependsOn = null, string $type = 'agent_run'): array
    {
        return ['name' => $name, 'type' => $type, 'agent_type' => 'content', 'depends_on' => $dependsOn];
    }

    // ── PlanGraph ────────────────────────────────────────────────────────

    public function test_a_dependency_by_name_resolves_to_its_position(): void
    {
        $deps = PlanGraph::fromNamedTasks([$this->task('research'), $this->task('write', 'research')]);

        $this->assertSame([null, 0], $deps);
    }

    public function test_a_numeric_looking_name_is_still_a_name(): void
    {
        $this->assertSame([null, 0], PlanGraph::fromNamedTasks([$this->task('1'), $this->task('2', '1')]));
    }

    public function test_a_dependency_by_position_resolves_too(): void
    {
        $this->assertSame([null, 0], PlanGraph::fromNamedTasks([$this->task('a'), $this->task('b', 0)]));
    }

    #[DataProvider('badPlans')]
    public function test_a_plan_whose_dependencies_do_not_resolve_is_refused(array $tasks, string $why): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("/{$why}/");

        PlanGraph::fromNamedTasks($tasks);
    }

    public static function badPlans(): array
    {
        $t = fn (string $n, $d = null, string $type = 'agent_run') => ['name' => $n, 'type' => $type, 'depends_on' => $d];

        return [
            'unknown name'     => [[$t('a'), $t('b', 'nope')], 'not a task in this plan'],
            'position too big' => [[$t('a'), $t('b', 7)], 'not a task in this plan'],
            'depends on self'  => [[$t('a', 'a')], 'depends on itself'],
            'cycle'            => [[$t('a', 'b'), $t('b', 'a')], 'depends on itself'],
            'duplicate names'  => [[$t('a'), $t('a')], 'used twice'],
            'no name'          => [[['type' => 'agent_run']], 'has no name'],
            'unknown type'     => [[$t('a', null, 'format_disk')], 'unknown type'],
            'empty plan'       => [[], 'no tasks'],
        ];
    }

    public function test_step_dependencies_are_validated_for_a_caller_supplied_dag(): void
    {
        $this->assertSame([null, 0], PlanGraph::fromSteps([
            ['agent_type' => 'content', 'instruction' => 'a'],
            ['agent_type' => 'content', 'instruction' => 'b', 'depends_on_step' => 0],
        ]));

        $this->expectException(InvalidArgumentException::class);
        PlanGraph::fromSteps([['agent_type' => 'content', 'instruction' => 'a', 'depends_on_step' => 5]]);
    }

    public function test_a_numeric_string_step_reference_is_accepted(): void
    {
        // The API validates depends_on_step as `integer`, which lets "0" through.
        $this->assertSame([null, 0], PlanGraph::fromSteps([
            ['agent_type' => 'content', 'instruction' => 'a'],
            ['agent_type' => 'content', 'instruction' => 'b', 'depends_on_step' => '0'],
        ]));
    }

    public function test_an_integral_float_step_reference_is_accepted_but_a_fractional_one_is_not(): void
    {
        // `integer` validation admits 1.0 (JSON "1.0"); 1.5 must still be refused.
        $steps = fn ($ref) => [
            ['agent_type' => 'content', 'instruction' => 'a'],
            ['agent_type' => 'content', 'instruction' => 'b', 'depends_on_step' => $ref],
        ];

        $this->assertSame([null, 0], PlanGraph::fromSteps($steps(0.0)));

        $this->expectException(InvalidArgumentException::class);
        PlanGraph::fromSteps($steps(0.5));
    }

    public function test_steps_that_are_not_a_plain_list_are_refused_rather_than_misattributed(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PlanGraph::fromSteps([
            1 => ['agent_type' => 'content', 'instruction' => 'second'],
            0 => ['agent_type' => 'content', 'instruction' => 'first', 'depends_on_step' => 1],
        ]);
    }

    // ── planner → tasks ──────────────────────────────────────────────────

    private function planWith(array $plan): Workflow
    {
        Queue::fake();
        $this->mock(AIRouter::class)->shouldReceive('complete')->andReturn(json_encode($plan));

        $workflow = Workflow::create([
            'business_id'      => $this->business->id,
            'name'             => 'Planned',
            'type'             => 'content',
            'status'           => Workflow::STATUS_PLANNING,
            'requires_approval' => true,   // stop after planning
            'user_id'          => 0,
            'chat_id'          => 0,
            'input_payload'    => ['instruction' => 'write and publish a post'],
        ]);

        app(WorkflowStateMachine::class)->advance($workflow);

        return $workflow->fresh();
    }

    public function test_planner_dependencies_become_real_task_ids(): void
    {
        $workflow = $this->planWith(['tasks' => [$this->task('research'), $this->task('write', 'research')]]);

        $research = WorkflowTask::where('workflow_id', $workflow->id)->where('name', 'research')->first();
        $write    = WorkflowTask::where('workflow_id', $workflow->id)->where('name', 'write')->first();

        $this->assertNull($research->depends_on_task_id);
        $this->assertSame($research->id, $write->depends_on_task_id);
    }

    public function test_an_unresolvable_plan_is_replaced_by_the_single_task_fallback_not_run_in_part(): void
    {
        $workflow = $this->planWith(['tasks' => [$this->task('research'), $this->task('write', 'does-not-exist')]]);

        $tasks = WorkflowTask::where('workflow_id', $workflow->id)->get();
        $this->assertCount(1, $tasks);
        $this->assertSame('execute_instruction', $tasks[0]->name);
        $this->assertNull($tasks[0]->depends_on_task_id);
        $this->assertTrue($workflow->logs()->where('event', 'state.plan_rejected')->exists(), 'the rejection is on record');
    }

    public function test_an_overlong_dependency_string_no_longer_breaks_planning(): void
    {
        // depends_on_task_id is varchar(36); a descriptive name used to be inserted into it.
        $long = 'gather_competitor_posts_and_summarise_them_for_the_writer';

        $workflow = $this->planWith(['tasks' => [$this->task($long), $this->task('write', $long)]]);

        $this->assertNotSame(Workflow::STATUS_FAILED, $workflow->status);
        $this->assertSame(2, WorkflowTask::where('workflow_id', $workflow->id)->count());
    }

    // ── review ───────────────────────────────────────────────────────────

    public function test_a_workflow_with_a_skipped_task_does_not_report_success(): void
    {
        Queue::fake();

        $workflow = Workflow::create([
            'business_id' => $this->business->id, 'name' => 'W', 'type' => 'agent_dag',
            'status' => Workflow::STATUS_REVIEW, 'user_id' => 0, 'chat_id' => 0,
            'input_payload' => ['instruction' => 'x'],
        ]);
        foreach ([['done', 'completed'], ['dropped', 'skipped']] as $i => [$name, $status]) {
            WorkflowTask::create([
                'business_id' => $workflow->business_id, 'workflow_id' => $workflow->id, 'name' => $name,
                'type' => 'agent_run', 'status' => $status, 'sequence' => $i, 'agent_type' => 'content', 'input' => [],
            ]);
        }

        app(WorkflowStateMachine::class)->advance($workflow);

        $fresh = $workflow->fresh();
        $this->assertSame(Workflow::STATUS_FAILED, $fresh->status);
        $this->assertStringContainsString('dropped (skipped)', (string) $fresh->error_message);
    }

    // ── caller-supplied DAG ──────────────────────────────────────────────

    public function test_a_dag_step_pointing_at_a_missing_step_is_refused_before_anything_is_created(): void
    {
        Queue::fake();

        try {
            app(AgentOrchestrator::class)->dispatchWorkflow(
                steps: [['agent_type' => 'content', 'instruction' => 'a', 'depends_on_step' => 9]],
                userId: 0,
                businessId: $this->business->id,
            );
            $this->fail('expected the DAG to be refused');
        } catch (InvalidArgumentException) {
            $this->assertSame(0, Workflow::withoutGlobalScopes()->count());
        }
    }

    public function test_the_api_answers_422_for_a_dag_with_a_bad_dependency(): void
    {
        Queue::fake();
        $user = User::factory()->create(['business_id' => $this->business->id]);

        $this->actingAs($user)->postJson('/agent/workflows', [
            'steps' => [['agent_type' => 'content', 'instruction' => 'a', 'depends_on_step' => 3]],
        ])->assertStatus(422);
    }

    public function test_a_valid_dag_is_wired_to_real_task_ids(): void
    {
        Queue::fake();

        $workflow = app(AgentOrchestrator::class)->dispatchWorkflow(
            steps: [
                ['agent_type' => 'content', 'instruction' => 'a'],
                ['agent_type' => 'content', 'instruction' => 'b', 'depends_on_step' => 0],
            ],
            userId: 0,
            businessId: $this->business->id,
        );

        $tasks = WorkflowTask::where('workflow_id', $workflow->id)->orderBy('sequence')->get();
        $this->assertSame($tasks[0]->id, $tasks[1]->depends_on_task_id);
    }
}
