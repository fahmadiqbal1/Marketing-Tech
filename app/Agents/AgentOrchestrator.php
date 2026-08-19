<?php

namespace App\Agents;

use App\Jobs\ProcessWorkflowJob;
use App\Jobs\RunAgentJob;
use App\Models\AgentJob;
use App\Models\Workflow;
use App\Models\WorkflowTask;
use App\Services\AI\OpenAIService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AgentOrchestrator
{
    private array $agentMap = [
        'marketing' => MarketingAgent::class,
        'content'   => ContentAgent::class,
        'media'     => MediaAgent::class,
        'hiring'    => HiringAgent::class,
        'growth'    => GrowthAgent::class,
        'knowledge' => KnowledgeAgent::class,
    ];

    public function __construct(
        private readonly OpenAIService $openai,
    ) {}

    /**
     * Dispatch a task to a specific agent type.
     *
     * $businessId is required, not optional — a tenant-less job is exactly
     * the bug class the 2026-08-03 tenant-spine hardening, and the
     * 2026-08-19 Gate 1 (tenant execution envelope) work, both exist to
     * close. Every real call site resolves it from already-bound identity
     * (the tenant established once at the webhook boundary — see
     * TelegramBotService::getBusiness()) and refuses to call dispatch() at
     * all when it's missing, rather than passing null through.
     *
     * @throws \InvalidArgumentException if $businessId is empty.
     */
    public function dispatch(
        string $agentType,
        string $instruction,
        int    $chatId,
        int    $userId,
        string $businessId,
    ): AgentJob {
        if (empty($businessId)) {
            throw new \InvalidArgumentException(
                'AgentOrchestrator::dispatch() requires a non-empty businessId — dispatching a '
                . 'client-facing agent job with no tenant is the exact bug class Gate 1 (tenant '
                . 'execution envelope) exists to close. Resolve the business before calling dispatch(), '
                . 'and handle "no business found" as a distinct user-facing case, not a null passthrough.'
            );
        }

        $agentClass = $this->agentMap[$agentType] ?? null;

        if (! $agentClass) {
            throw new \InvalidArgumentException("Unknown agent type: {$agentType}");
        }

        $job = AgentJob::create([
            'id'                => (string) Str::uuid(),
            'business_id'       => $businessId,
            'agent_type'        => $agentType,
            'agent_class'       => $agentClass,
            'instruction'       => $instruction,
            'short_description' => Str::limit($instruction, 80),
            'status'            => 'pending',
            'chat_id'           => $chatId,
            'user_id'           => $userId,
            'metadata'          => [],
        ]);

        $queue = config("agents.agents.{$agentType}.queue", 'default');

        RunAgentJob::dispatch($job->id)->onQueue($queue);

        Log::info("Agent job dispatched", [
            'job_id'     => $job->id,
            'agent_type' => $agentType,
            'chat_id'    => $chatId,
        ]);

        return $job;
    }

    /**
     * Dispatch from a free-form Telegram message — auto-route to best agent.
     *
     * @throws \InvalidArgumentException if $businessId is empty (see dispatch()).
     */
    public function dispatchFromTelegram(
        string $instruction,
        int    $chatId,
        int    $userId,
        ?int   $messageId,
        string $businessId,
    ): AgentJob {
        $agentType = $this->classifyInstruction($instruction);

        Log::info("Auto-routed instruction", [
            'agent'       => $agentType,
            'business_id' => $businessId,
            'instruction' => Str::limit($instruction, 100),
        ]);

        return $this->dispatch(
            agentType:   $agentType,
            instruction: $instruction,
            chatId:      $chatId,
            userId:      $userId,
            businessId:  $businessId,
        );
    }

    /**
     * Dispatch a multi-step agent workflow with optional DAG dependencies.
     *
     * Each step: ['agent_type' => string, 'instruction' => string, 'depends_on_step' => ?int (0-indexed)]
     *
     * The DAG is now a PLAN, not a second orchestrator: this method only builds
     * the Workflow + WorkflowTask rows and hands control to the state machine,
     * which owns scheduling, review, execution, observation, learning and
     * completion for every workflow path. Concurrency is unchanged — the state
     * machine dispatches all unblocked tasks in one pass.
     *
     * $businessId is required for the same reason as dispatch() — see its
     * docblock. This is the last of the four orchestrator entrypoints to gain
     * the guard (Gate 1); the former caller (the retired /agent Studio API,
     * which had no session/tenant to resolve one from) is the reason the
     * previous nullable default existed at all.
     *
     * @throws \InvalidArgumentException if $businessId is empty.
     */
    public function dispatchWorkflow(
        array   $steps,
        int     $userId,
        string  $businessId,
        int     $chatId = 0,
        string  $name = '',
        ?string $actorUserId = null,
    ): Workflow {
        if (empty($businessId)) {
            throw new \InvalidArgumentException(
                'AgentOrchestrator::dispatchWorkflow() requires a non-empty businessId — a tenant-less '
                . 'workflow is the same bug class dispatch() guards against.'
            );
        }

        $workflow = Workflow::create([
            'id'            => (string) Str::uuid(),
            'business_id'   => $businessId,
            'name'          => $name ?: 'Workflow ' . now()->format('Y-m-d H:i'),
            'type'          => 'agent_dag',
            'status'        => Workflow::STATUS_TASK_EXECUTION,
            'user_id'       => $userId,
            'actor_user_id' => $actorUserId,
            'chat_id'       => $chatId,
            'input_payload' => ['steps' => $steps],
            'plan'          => ['tasks' => $steps, 'source' => 'caller_supplied_dag'],
            'started_at'    => now(),
        ]);

        // First pass: create all WorkflowTask rows and collect task IDs by step index
        $taskIdsByStep = [];

        foreach ($steps as $index => $step) {
            $agentType = $step['agent_type'] ?? 'content';
            $task = WorkflowTask::create([
                'business_id' => $workflow->business_id,
                'workflow_id' => $workflow->id,
                'name'        => "Step {$index}: {$agentType}",
                'type'        => 'agent_run',
                'status'      => 'pending',
                'sequence'    => $index,
                'agent_type'  => $agentType,
                'input'       => ['instruction' => $step['instruction'] ?? ''],
            ]);
            $taskIdsByStep[$index] = $task->id;
        }

        // Second pass: wire dependencies. Nothing is dispatched here — the state
        // machine schedules every unblocked task on its first tick.
        foreach ($steps as $index => $step) {
            $dependsOnStep = $step['depends_on_step'] ?? null;

            if ($dependsOnStep !== null && isset($taskIdsByStep[$dependsOnStep])) {
                WorkflowTask::where('id', $taskIdsByStep[$index])
                    ->update(['depends_on_task_id' => $taskIdsByStep[$dependsOnStep]]);
            }
        }

        ProcessWorkflowJob::dispatch($workflow->id)
            ->onQueue(config('agents.agents.content.queue', 'default'));

        Log::info('Workflow DAG dispatched', [
            'workflow_id' => $workflow->id,
            'business_id' => $businessId,
            'steps'       => count($steps),
        ]);

        return $workflow;
    }

    /**
     * Turn one WorkflowTask into a queued AgentJob.
     * Called by WorkflowTaskRunner; tenant identity always comes from the workflow.
     */
    public function dispatchWorkflowStep(
        Workflow $workflow,
        string   $taskId,
        array    $step,
        ?int     $userId = null,
        ?int     $chatId = null,
        ?int     $attemptNumber = null,
    ): AgentJob {
        $agentType  = $step['agent_type'] ?? 'content';
        $agentClass = $this->agentMap[$agentType] ?? ContentAgent::class;
        $queue      = config("agents.agents.{$agentType}.queue", 'default');

        $envelope = $workflow->envelope()->withTask(WorkflowTask::find($taskId));

        $job = AgentJob::create([
            'id'                => (string) Str::uuid(),
            'business_id'       => $workflow->business_id,
            'workflow_id'       => $workflow->id,
            'agent_type'        => $agentType,
            'agent_class'       => $agentClass,
            'instruction'       => $step['instruction'] ?? '',
            'short_description' => Str::limit($step['instruction'] ?? '', 80),
            'status'            => 'pending',
            'chat_id'           => $chatId ?? $workflow->chat_id ?? 0,
            'user_id'           => $userId ?? $workflow->user_id ?? 0,
            'actor_user_id'     => $workflow->actor_user_id,
            'metadata'          => [
                'workflow_task_id'      => $taskId,
                // ADR-0004 decision 3 — carried back by RunAgentJob so a late
                // callback from a since-superseded attempt is a no-op.
                'workflow_task_attempt' => $attemptNumber,
                'envelope'              => $envelope->toArray(),
            ],
        ]);

        WorkflowTask::where('id', $taskId)->update([
            'business_id' => $workflow->business_id,
            'status'      => 'running',
            'started_at'  => now(),
            'metadata'    => ['agent_job_id' => $job->id],
        ]);

        RunAgentJob::dispatch($job->id)->onQueue($queue);

        return $job;
    }

    /**
     * Handle file upload from Telegram — route to media agent.
     *
     * @throws \InvalidArgumentException if $businessId is empty (see dispatch()).
     */
    public function handleFileUpload(
        int    $chatId,
        int    $userId,
        string $fileId,
        string $fileName,
        string $mimeType,
        ?string $caption,
        string $businessId,
    ): AgentJob {
        $instruction = $caption
            ? "Process uploaded file: {$fileName} (MIME: {$mimeType}). Instruction: {$caption}"
            : "Process and store uploaded file: {$fileName} (MIME: {$mimeType})";

        return $this->dispatch(
            agentType:   'media',
            instruction: $instruction,
            chatId:      $chatId,
            userId:      $userId,
            businessId:  $businessId,
        );
    }

    /**
     * Use GPT-4o to classify which agent should handle this instruction.
     * Uses a fast classification call with strict JSON output.
     */
    private function classifyInstruction(string $instruction): string
    {
        $prompt = <<<PROMPT
You are a routing classifier. Given a user instruction, determine which agent type should handle it.

Agent types and their responsibilities:
- marketing: email campaigns, ads, A/B tests, campaign analysis
- content: writing blog posts, social media, ad copy, newsletters, scripts
- media: video/image processing, transcoding, OCR, file handling
- hiring: CV parsing, candidate scoring, job posts, outreach emails, pipeline
- growth: experiments, analytics, conversion funnels, metrics, reports
- knowledge: storing or retrieving information, facts, company knowledge

User instruction: "{$instruction}"

Respond with ONLY a JSON object:
{"agent": "one of: marketing, content, media, hiring, growth, knowledge"}
PROMPT;

        try {
            $response = $this->openai->complete(
                prompt:      $prompt,
                model:       'gpt-4o-mini',
                maxTokens:   50,
                temperature: 0.0,
                jsonMode:    true,
            );

            $data = json_decode($response, true);
            $agent = $data['agent'] ?? 'content';

            return isset($this->agentMap[$agent]) ? $agent : 'content';
        } catch (\Throwable $e) {
            Log::warning("Agent classification failed, defaulting to content", ['error' => $e->getMessage()]);
            return 'content';
        }
    }
}
