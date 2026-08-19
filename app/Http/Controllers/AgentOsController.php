<?php

namespace App\Http\Controllers;

use App\Models\AgentJob;
use App\Models\AgentStep;
use App\Models\AiRequest;
use App\Models\Business;
use App\Models\BusinessQuestion;
use App\Models\ContentCalendar;
use App\Models\KnowledgeBase;
use App\Services\AI\AnthropicService;
use App\Services\AI\AIRouter;
use App\Services\AiCostTrackerService;
use App\Services\BusinessProfileService;
use App\Services\IterationEngineService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Agent OS — mission-control endpoints.
 *
 * Treats the platform as an operating system:
 *   processes (agent jobs), syscalls (tool calls / agent_steps), kernel modules
 *   (scheduler/memory/storage/tools/context/policy), capability sheets per agent,
 *   onboarding "boot" panel, and a semantic terminal that runs natural-language
 *   commands against live data via AnthropicService tool-use.
 *
 * Read endpoints are throttle:300,1. The terminal write endpoint is rate-limited
 * separately (see routes/web.php).
 */
class AgentOsController extends Controller
{
    /** ── Kernel status bar (the top strip) ───────────────────────────────── */
    public function overview(): \Illuminate\Http\JsonResponse
    {
        $bid = $this->bid();

        $queueDepth = $this->totalQueueDepth();
        $running    = AgentJob::query()->where('status', 'running')->count();
        $pending    = AgentJob::query()->where('status', 'pending')->count();
        $today      = today();
        $spendToday = (float) AiRequest::whereDate('requested_at', $today)->sum('cost_usd');
        [$inputToday, $readToday, $writeToday] = $this->cacheCountersForDay($today->toDateString());
        $hitRatio   = $this->ratio($readToday, $inputToday + $readToday);

        return response()->json([
            'status'          => 'ONLINE',
            'business_id'     => $bid,
            'business_name'   => $bid ? optional(Business::find($bid))->name : null,
            'kernel'          => [
                'queue_depth'      => $queueDepth,
                'running_jobs'     => $running,
                'pending_jobs'     => $pending,
                'spend_today_usd'  => round($spendToday, 4),
                'cache_hit_ratio'  => $hitRatio,
                'cache_read_today' => $readToday,
                'cache_write_today'=> $writeToday,
                'input_today'      => $inputToday,
                'jobs_today'       => AgentJob::query()->whereDate('created_at', $today)->count(),
                'steps_today'      => AgentStep::whereDate('created_at', $today)->count(),
            ],
            'generated_at'    => now()->toIso8601String(),
        ]);
    }

    /** ── PROCESSES — htop-style live agent jobs ──────────────────────────── */
    public function processes(): \Illuminate\Http\JsonResponse
    {
        $jobs = AgentJob::query()
            ->whereIn('status', ['running', 'pending'])
            ->orderByDesc('created_at')
            ->limit(40)
            ->get(['id', 'agent_type', 'status', 'created_at', 'started_at', 'steps_taken', 'total_tokens', 'last_tool', 'business_id', 'chat_id', 'workflow_id'])
            ->map(fn ($j) => [
                'pid'          => (string) ($j->id),
                'agent'        => $j->agent_type,
                'state'        => $j->status,
                'started_at'   => optional($j->started_at)->toIso8601String(),
                'queued_at'    => optional($j->created_at)->toIso8601String(),
                'wait_s'       => $j->started_at ? (int) $j->created_at->diffInSeconds($j->started_at) : (int) $j->created_at->diffInSeconds(now()),
                'run_s'        => $j->started_at ? (int) $j->started_at->diffInSeconds(now()) : 0,
                'steps'        => (int) ($j->steps_taken ?? 0),
                'tokens'       => (int) ($j->total_tokens ?? 0),
                'last_tool'    => $j->last_tool,
                'workflow_id'  => $j->workflow_id,
            ])->values();

        // Recently completed (last 10) — useful background for the process list.
        $recent = AgentJob::query()
            ->whereIn('status', ['completed', 'failed'])
            ->whereNotNull('completed_at')
            ->orderByDesc('completed_at')
            ->limit(10)
            ->get(['id', 'agent_type', 'status', 'started_at', 'completed_at', 'steps_taken', 'total_tokens'])
            ->map(fn ($j) => [
                'pid'        => (string) $j->id,
                'agent'      => $j->agent_type,
                'state'      => $j->status,
                'completed'  => optional($j->completed_at)->diffForHumans(),
                'run_s'      => ($j->started_at && $j->completed_at) ? (int) $j->started_at->diffInSeconds($j->completed_at) : null,
                'steps'      => (int) ($j->steps_taken ?? 0),
                'tokens'     => (int) ($j->total_tokens ?? 0),
            ])->values();

        return response()->json(['processes' => $jobs, 'recent' => $recent]);
    }

    /** ── SYSCALL STREAM — dmesg-style tail of tool calls / agent steps ──── */
    public function syscalls(Request $request): \Illuminate\Http\JsonResponse
    {
        $limit = max(5, min(80, (int) $request->query('limit', 30)));
        $since = $request->query('since');

        $q = AgentStep::query()
            ->whereIn('agent_job_id', AgentJob::query()->pluck('id'))
            ->orderByDesc('created_at')
            ->limit($limit);

        if ($since) {
            try { $q->where('created_at', '>', Carbon::parse($since)); } catch (\Throwable) {}
        }

        $rows = $q->get(['id', 'created_at', 'agent_name', 'action', 'thought', 'tool_success', 'tool_error', 'latency_ms', 'tokens_used', 'agent_job_id', 'from_cache', 'step_number']);

        return response()->json([
            'syscalls' => $rows->map(fn ($s) => [
                'id'         => $s->id,
                'ts'         => optional($s->created_at)->toIso8601String(),
                'agent'      => $s->agent_name,
                'syscall'    => $s->action,
                'thought'    => $s->thought ? Str::limit($s->thought, 160) : null,
                'ok'         => $s->tool_success,
                'err'        => $s->tool_error ? Str::limit($s->tool_error, 120) : null,
                'latency_ms' => (int) ($s->latency_ms ?? 0),
                'tokens'     => (int) ($s->tokens_used ?? 0),
                'cached'     => (bool) $s->from_cache,
                'pid'        => $s->agent_job_id,
                'step'       => (int) ($s->step_number ?? 0),
            ])->values(),
            'now'      => now()->toIso8601String(),
        ]);
    }

    /** ── KERNEL: Scheduler ──────────────────────────────────────────────── */
    public function kernelScheduler(): \Illuminate\Http\JsonResponse
    {
        $queueNames = ['default', 'agents', 'content', 'marketing', 'media', 'hiring', 'growth', 'knowledge', 'low', 'social'];
        $depths     = [];
        foreach ($queueNames as $name) {
            $depths[] = ['queue' => $name, 'depth' => $this->queueDepth($name)];
        }

        $processedLastHour = AgentJob::query()
            ->where('status', 'completed')
            ->where('completed_at', '>=', now()->subHour())
            ->count();

        $failedLastHour = AgentJob::query()
            ->where('status', 'failed')
            ->where('completed_at', '>=', now()->subHour())
            ->count();

        $p95LatencyMs = (int) (DB::selectOne(
            "SELECT percentile_cont(0.95) WITHIN GROUP (ORDER BY latency_ms) AS p
             FROM agent_steps WHERE created_at >= now() - interval '1 hour'"
        )->p ?? 0);

        // Throughput buckets — last 24h, hourly
        $throughput = DB::select(
            "SELECT date_trunc('hour', completed_at) AS bucket, count(*) AS n
             FROM agent_jobs WHERE status='completed' AND completed_at >= now() - interval '24 hours'
             GROUP BY 1 ORDER BY 1"
        );

        return response()->json([
            'queues'              => $depths,
            'processed_last_hour' => $processedLastHour,
            'failed_last_hour'    => $failedLastHour,
            'p95_latency_ms'      => $p95LatencyMs,
            'throughput_24h'      => array_map(fn ($r) => [
                'h' => Carbon::parse($r->bucket)->format('H:00'),
                'n' => (int) $r->n,
            ], $throughput),
        ]);
    }

    /** ── KERNEL: Memory (pgvector) ──────────────────────────────────────── */
    public function kernelMemory(): \Illuminate\Http\JsonResponse
    {
        $bid = $this->bid();

        $exists = Schema::hasTable('memory_embeddings');
        $total  = 0;
        $byType = [];
        $byScope = ['tenant' => 0, 'shared' => 0];
        $dim     = null;

        if ($exists) {
            $total = (int) DB::table('memory_embeddings')->count();
            foreach (DB::table('memory_embeddings')->selectRaw('source_type, count(*) as c')->groupBy('source_type')->get() as $r) {
                $byType[] = ['type' => $r->source_type, 'count' => (int) $r->c];
            }
            $byScope['tenant'] = (int) DB::table('memory_embeddings')->where('business_id', $bid)->count();
            $byScope['shared'] = (int) DB::table('memory_embeddings')->whereNull('business_id')->count();
            $dimRow = DB::selectOne("SELECT atttypmod AS d FROM pg_attribute
                JOIN pg_class ON pg_class.oid = pg_attribute.attrelid
                WHERE pg_class.relname='memory_embeddings' AND attname='embedding'");
            $dim = $dimRow ? (int) $dimRow->d : 1536;
        }

        return response()->json([
            'available'    => $exists,
            'total'        => $total,
            'by_type'      => $byType,
            'by_scope'     => $byScope,
            'vector_dim'   => $dim,
            'model'        => 'text-embedding-3-small',
            'index'        => 'hnsw (cosine)',
        ]);
    }

    /** ── KERNEL: Storage (knowledge base) ───────────────────────────────── */
    public function kernelStorage(): \Illuminate\Http\JsonResponse
    {
        $byCategory = KnowledgeBase::selectRaw('category, count(*) as c')
            ->groupBy('category')
            ->orderByDesc('c')
            ->get()
            ->map(fn ($r) => ['category' => $r->category, 'count' => (int) $r->c]);

        return response()->json([
            'total'       => (int) KnowledgeBase::count(),
            'parents'     => (int) KnowledgeBase::whereNull('parent_id')->count(),
            'by_category' => $byCategory,
        ]);
    }

    /** ── KERNEL: Tools — per-tool success rate + circuit-breaker state ──── */
    public function kernelTools(IterationEngineService $iterations): \Illuminate\Http\JsonResponse
    {
        $rows = DB::select(
            "SELECT action, count(*) AS calls,
                    sum(CASE WHEN tool_success THEN 1 ELSE 0 END) AS ok,
                    percentile_cont(0.5) WITHIN GROUP (ORDER BY latency_ms) AS p50,
                    sum(tokens_used) AS tokens
             FROM agent_steps
             WHERE created_at >= now() - interval '24 hours' AND action IS NOT NULL AND action <> 'finish'
             GROUP BY action ORDER BY calls DESC LIMIT 20"
        );

        $tools = [];
        foreach ($rows as $r) {
            $tools[] = [
                'tool'         => $r->action,
                'calls'        => (int) $r->calls,
                'success_rate' => $this->ratio((int) $r->ok, (int) $r->calls),
                'p50_ms'       => (int) ($r->p50 ?? 0),
                'tokens'       => (int) ($r->tokens ?? 0),
                'blocked'      => $iterations->isToolBlocked($r->action),
            ];
        }

        return response()->json(['tools' => $tools]);
    }

    /** ── KERNEL: Context — prompt caching ratio over last 7 days ─────────── */
    public function kernelContext(): \Illuminate\Http\JsonResponse
    {
        $series = [];
        for ($i = 6; $i >= 0; $i--) {
            $day = now()->subDays($i)->toDateString();
            [$input, $read, $write] = $this->cacheCountersForDay($day);
            $series[] = [
                'day'    => $day,
                'input'  => $input,
                'read'   => $read,
                'write'  => $write,
                'ratio'  => $this->ratio($read, $read + $input),
            ];
        }
        $today = end($series);

        return response()->json([
            'today'  => $today,
            'series' => $series,
            'notes'  => 'Hit ratio = cache_read / (cache_read + non-cached input). Cached reads bill at ~10%.',
        ]);
    }

    /** ── KERNEL: Policy — cost cap + rate-limit state ───────────────────── */
    public function kernelPolicy(AiCostTrackerService $costs): \Illuminate\Http\JsonResponse
    {
        $bid = $this->bid();
        $biz = $bid ? Business::find($bid) : null;

        $todaySpend  = (float) AiRequest::whereDate('requested_at', today())->sum('cost_usd');
        $dailyCap    = (float) (config('agents.cost_caps.daily_usd') ?? 5.0);
        $canSpendOne = $biz ? ($costs->canSpend($biz, 0.10) !== 'capped') : true;

        return response()->json([
            'today_spend_usd'     => round($todaySpend, 4),
            'daily_cap_usd'       => $dailyCap,
            'remaining_usd'       => max(0, round($dailyCap - $todaySpend, 4)),
            'can_dispatch'        => $canSpendOne,
            'rate_limit_minutes'  => 1,
            'business_id'         => $bid,
        ]);
    }

    /** ── CAPABILITY SHEETS — one row per agent (agent-os style) ─────────── */
    public function capabilities(): \Illuminate\Http\JsonResponse
    {
        $defs = config('agents.agents', []);

        $kbCounts = KnowledgeBase::selectRaw('category, count(*) as c')->groupBy('category')->pluck('c', 'category');
        $lessonCount = (int) KnowledgeBase::where('category', 'lesson')->count();

        $sheets = [];
        foreach ($defs as $name => $def) {
            $recent = AgentJob::query()
                ->where('agent_type', $name)
                ->orderByDesc('created_at')
                ->limit(50)
                ->get(['status', 'total_tokens', 'started_at', 'completed_at']);

            $ok    = $recent->where('status', 'completed')->count();
            $fail  = $recent->where('status', 'failed')->count();
            $tot   = max(1, $recent->count());
            $tokAvg = (int) $recent->avg('total_tokens');
            $running = AgentJob::query()->where('agent_type', $name)->where('status', 'running')->count();

            $sheets[] = [
                'name'             => $name,
                'model'            => $def['model']    ?? 'gpt-4o',
                'provider'         => $def['provider'] ?? 'openai',
                'max_steps'        => $def['max_steps']?? 15,
                'tools'            => array_values($def['tools'] ?? []),
                'knowledge_count'  => (int) ($kbCounts[$name] ?? 0),
                'lessons_visible'  => $lessonCount,
                'recent_success_rate' => $this->ratio($ok, $ok + $fail),
                'recent_avg_tokens'   => $tokAvg,
                'running'             => $running,
                'system_prompt_head'  => Str::limit((string) ($def['system_prompt'] ?? ''), 180),
            ];
        }

        return response()->json(['agents' => $sheets]);
    }

    /** ── ONBOARDING / BOOT — business profile confidence per dimension ─── */
    public function onboarding(BusinessProfileService $svc): \Illuminate\Http\JsonResponse
    {
        $bid = $this->bid();
        if (! $bid) {
            return response()->json(['available' => false]);
        }

        $profile = $svc->for($bid);
        $scores  = (array) ($profile->confidence_by_dimension ?? []);
        $open    = BusinessQuestion::withoutGlobalScopes()
            ->where('business_id', $bid)->whereNull('answered_at')->count();
        $answered = BusinessQuestion::withoutGlobalScopes()
            ->where('business_id', $bid)->whereNotNull('answered_at')->count();

        $dims = [];
        foreach ($scores as $dim => $val) {
            $val = (int) $val;
            $state = $val >= 80 ? 'OK' : ($val >= 50 ? 'DEGRADED' : ($val >= 20 ? 'WAITING' : 'COLD'));
            $dims[] = ['dimension' => $dim, 'score' => $val, 'state' => $state];
        }

        return response()->json([
            'available'           => true,
            'overall_confidence'  => (int) ($profile->overall_confidence ?? 0),
            'dimensions'          => $dims,
            'open_questions'      => $open,
            'answered_questions'  => $answered,
            'pending_drafts'      => ContentCalendar::query()->where('moderation_status', 'pending')->count(),
        ]);
    }

    /** ── SEMANTIC TERMINAL — natural-language commands → tools → answer ── */
    public function terminal(Request $request, AnthropicService $anthropic): \Illuminate\Http\JsonResponse
    {
        $prompt = trim((string) $request->input('prompt'));
        if ($prompt === '') {
            return response()->json(['ok' => false, 'error' => 'Empty prompt.'], 422);
        }

        $bid  = $this->bid();
        $name = $bid ? optional(Business::find($bid))->name : 'this workspace';
        $anthropic->forBusiness($bid);

        $system = <<<SYS
You are the SEMANTIC TERMINAL of the Marketing-Tech Agent Operating System for {$name}.
Treat each input like a shell command — read the user's intent, call the right
tool (or a couple), then return a concise, plain-text answer (≤6 lines).

Be precise and specific (numbers, IDs, agent names). When the user asks "what's
running", "what failed", "today's spend", "pending drafts", etc., always use a
tool — never guess. If a request needs an action you don't have a tool for, say
so clearly and suggest what's available.

Style: terse, technical, professional. No emoji. No marketing fluff.
SYS;

        $tools = $this->terminalTools();
        $messages = [['role' => 'user', 'content' => $prompt]];
        $final   = '';
        $callsRun = [];

        for ($i = 0; $i < 3; $i++) {
            try {
                $resp = $anthropic->chat(
                    messages:     $messages,
                    model:        (string) (config('ai_tiers.standard.model') ?? 'claude-sonnet-4-6'),
                    systemPrompt: $system,
                    tools:        $tools,
                    maxTokens:    700,
                    temperature:  null,
                );
            } catch (\Throwable $e) {
                Log::warning('[AgentOS terminal] chat failed: ' . $e->getMessage());
                return response()->json(['ok' => false, 'error' => 'Terminal LLM call failed.'], 500);
            }

            $content   = $resp['content'] ?? [];
            $toolCalls = [];
            $textPart  = '';
            foreach ($content as $b) {
                if (($b['type'] ?? '') === 'tool_use') $toolCalls[] = $b;
                if (($b['type'] ?? '') === 'text')     $textPart .= $b['text'] ?? '';
            }

            if (empty($toolCalls)) {
                $final = trim($textPart);
                break;
            }

            $messages[] = ['role' => 'assistant', 'content' => $content];

            $results = [];
            foreach ($toolCalls as $tc) {
                $out = $this->runTerminalTool((string) ($tc['name'] ?? ''), (array) ($tc['input'] ?? []));
                $callsRun[] = ['tool' => $tc['name'] ?? '', 'input' => $tc['input'] ?? [], 'preview' => Str::limit($out, 200)];
                $results[] = [
                    'type'        => 'tool_result',
                    'tool_use_id' => $tc['id'] ?? '',
                    'content'     => $out,
                ];
            }
            $messages[] = ['role' => 'user', 'content' => $results];
            $final = trim($textPart);
        }

        return response()->json([
            'ok'     => true,
            'output' => $final !== '' ? $final : '(no response)',
            'calls'  => $callsRun,
        ]);
    }

    // ─── helpers ──────────────────────────────────────────────────────────

    private function bid(): ?string
    {
        return auth()->user()->business_id ?? null;
    }

    private function ratio(int $n, int $d): float
    {
        return $d > 0 ? round($n / $d, 3) : 0.0;
    }

    private function queueDepth(string $name): int
    {
        try { return (int) Queue::size($name); } catch (\Throwable) { return 0; }
    }

    private function totalQueueDepth(): int
    {
        $sum = 0;
        foreach (['default','agents','content','marketing','media','hiring','growth','knowledge','low','social'] as $q) {
            $sum += $this->queueDepth($q);
        }
        return $sum;
    }

    /** @return array{0:int,1:int,2:int} [input, read, write] */
    private function cacheCountersForDay(string $day): array
    {
        $get = function (string $k) use ($day): int {
            try { return (int) Cache::get("ai:cache:{$day}:{$k}", 0); } catch (\Throwable) { return 0; }
        };
        return [$get('input'), $get('read'), $get('write')];
    }

    /** OpenAI-format tools the semantic terminal can call. Mostly read-only. */
    private function terminalTools(): array
    {
        $fn = fn (string $name, string $desc, array $props = [], array $req = []) => [
            'type'     => 'function',
            'function' => [
                'name'        => $name,
                'description' => $desc,
                'parameters'  => [
                    'type'       => 'object',
                    'properties' => (object) $props,
                    'required'   => $req,
                ],
            ],
        ];

        // Convert to Anthropic shape inline (AnthropicService takes Anthropic input_schema).
        $openai = [
            $fn('list_running_jobs', 'List currently running or pending agent jobs (id, agent, started, steps).'),
            $fn('count_pending_drafts', 'Count ContentCalendar entries awaiting approval.'),
            $fn('today_spend',     'Return today\'s total AI spend in USD.'),
            $fn('recent_failures', 'Return the most recent N failed agent jobs (id, agent, error, when).', [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20, 'description' => 'How many failures to return (default 5).'],
            ]),
            $fn('memory_stats', 'Return memory_embeddings totals and breakdown by source_type and scope.'),
            $fn('knowledge_by_category', 'Return knowledge_base counts grouped by category.'),
            $fn('cache_savings_today', 'Return today\'s prompt-cache read/write/input tokens and hit ratio.'),
            $fn('top_failed_tools', 'List the tools with the worst 24h success rate.', [
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 20],
            ]),
            $fn('approve_draft', 'Approve a ContentCalendar entry by its hex reference (the 8-char prefix shown on approval cards).', [
                'reference' => ['type' => 'string', 'description' => 'Hex draft reference, e.g. "a1b2c3d4".'],
            ], ['reference']),
        ];

        return array_map(fn ($t) => [
            'name'         => $t['function']['name'],
            'description'  => $t['function']['description'],
            'input_schema' => $t['function']['parameters'],
        ], $openai);
    }

    /** Execute a terminal tool. Always returns a string (fed back to the LLM). */
    private function runTerminalTool(string $name, array $args): string
    {
        try {
            switch ($name) {
                case 'list_running_jobs':
                    $jobs = AgentJob::query()
                        ->whereIn('status', ['running', 'pending'])
                        ->orderByDesc('created_at')
                        ->limit(15)
                        ->get(['id', 'agent_type', 'status', 'started_at', 'steps_taken'])
                        ->map(fn ($j) => [
                            'id' => substr((string) $j->id, 0, 8),
                            'agent' => $j->agent_type,
                            'state' => $j->status,
                            'started' => optional($j->started_at)?->diffForHumans(),
                            'steps' => (int) ($j->steps_taken ?? 0),
                        ])->all();
                    return json_encode(['running' => $jobs, 'count' => count($jobs)]);

                case 'count_pending_drafts':
                    $n = ContentCalendar::query()->where('moderation_status', 'pending')->count();
                    return json_encode(['pending_drafts' => (int) $n]);

                case 'today_spend':
                    $spend = (float) AiRequest::whereDate('requested_at', today())->sum('cost_usd');
                    return json_encode(['today_spend_usd' => round($spend, 4)]);

                case 'recent_failures':
                    $limit = max(1, min(20, (int) ($args['limit'] ?? 5)));
                    $rows = AgentJob::query()
                        ->where('status', 'failed')
                        ->orderByDesc('completed_at')
                        ->limit($limit)
                        ->get(['id', 'agent_type', 'error_message', 'completed_at'])
                        ->map(fn ($j) => [
                            'id'    => substr((string) $j->id, 0, 8),
                            'agent' => $j->agent_type,
                            'when'  => optional($j->completed_at)?->diffForHumans(),
                            'error' => $j->error_message ? Str::limit($j->error_message, 120) : null,
                        ])->all();
                    return json_encode(['failures' => $rows, 'count' => count($rows)]);

                case 'memory_stats':
                    if (! Schema::hasTable('memory_embeddings')) return json_encode(['available' => false]);
                    $total = (int) DB::table('memory_embeddings')->count();
                    $byType = DB::table('memory_embeddings')->selectRaw('source_type, count(*) c')->groupBy('source_type')->get();
                    $shared = (int) DB::table('memory_embeddings')->whereNull('business_id')->count();
                    $tenant = (int) DB::table('memory_embeddings')->where('business_id', $this->bid())->count();
                    return json_encode([
                        'total' => $total,
                        'by_type' => $byType->map(fn ($r) => ['type' => $r->source_type, 'count' => (int) $r->c])->all(),
                        'tenant' => $tenant, 'shared' => $shared,
                    ]);

                case 'knowledge_by_category':
                    $rows = KnowledgeBase::selectRaw('category, count(*) c')->groupBy('category')->orderByDesc('c')->get();
                    return json_encode(['by_category' => $rows->map(fn ($r) => ['category' => $r->category, 'count' => (int) $r->c])->all()]);

                case 'cache_savings_today':
                    [$in, $rd, $wr] = $this->cacheCountersForDay(today()->toDateString());
                    return json_encode([
                        'input'  => $in,
                        'read'   => $rd,
                        'write'  => $wr,
                        'ratio'  => $this->ratio($rd, $rd + $in),
                    ]);

                case 'top_failed_tools':
                    $limit = max(1, min(20, (int) ($args['limit'] ?? 5)));
                    $rows = DB::select(
                        "SELECT action, count(*) c, sum(CASE WHEN tool_success THEN 1 ELSE 0 END) ok
                         FROM agent_steps
                         WHERE created_at >= now() - interval '24 hours' AND action IS NOT NULL AND action <> 'finish'
                         GROUP BY action HAVING count(*) >= 3
                         ORDER BY (sum(CASE WHEN tool_success THEN 1 ELSE 0 END)::float / count(*)) ASC
                         LIMIT {$limit}"
                    );
                    return json_encode(['worst' => array_map(fn ($r) => [
                        'tool' => $r->action,
                        'calls' => (int) $r->c,
                        'ok'   => (int) $r->ok,
                        'success_rate' => $this->ratio((int) $r->ok, (int) $r->c),
                    ], $rows)]);

                case 'approve_draft':
                    // ContentCalendar uses UUID primary keys — matching \d+ and
                    // find((int) $id) could never match a UUID; this tool was a
                    // silent no-op. Match on the hex ref prefix shown on cards.
                    if (! preg_match('/([0-9a-f]{4,})/i', (string) ($args['reference'] ?? ''), $m)) {
                        return json_encode(['ok' => false, 'error' => 'reference needs a hex draft id, e.g. "a1b2c3d4"']);
                    }
                    $ref = strtolower($m[1]);
                    $entry = ContentCalendar::query()->where('id', 'like', "{$ref}%")->first();
                    if (! $entry) return json_encode(['ok' => false, 'error' => "no draft {$ref}"]);
                    if (in_array($entry->moderation_status, ['approved', 'auto_approved'], true) && $entry->status === 'scheduled') {
                        return json_encode(['ok' => true, 'already' => true, 'id' => $ref]);
                    }
                    $entry = app(\App\Services\Content\CalendarApprovalService::class)->approve(
                        $entry, 'agent_os:' . (auth()->user()?->email ?? 'operator'), 'agent_os_copilot',
                    );
                    return json_encode(['ok' => true, 'id' => $ref, 'platform' => $entry->platform]);

                default:
                    return json_encode(['ok' => false, 'error' => "unknown tool: {$name}"]);
            }
        } catch (\Throwable $e) {
            return json_encode(['ok' => false, 'error' => Str::limit($e->getMessage(), 200)]);
        }
    }
}
