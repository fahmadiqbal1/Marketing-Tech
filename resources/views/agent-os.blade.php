@extends('layouts.app')

@section('title', 'Agent OS')
@section('subtitle', 'Mission control for the agent kernel — processes, syscalls, kernel modules, capabilities, terminal')

@section('content')
<div x-data="agentOs()" x-init="init()" x-cloak class="space-y-5 pb-24">

    {{-- ── KERNEL STATUS BAR ─────────────────────────────────────────────── --}}
    <section class="rounded-2xl border border-cyan-500/20 bg-gradient-to-r from-slate-900 via-slate-900 to-cyan-950/30 px-5 py-3.5">
        <div class="flex flex-wrap items-center gap-x-7 gap-y-2 text-sm">
            <div class="flex items-center gap-2">
                <span class="w-2 h-2 rounded-full bg-emerald-400 animate-pulse"></span>
                <span class="text-cyan-400 font-mono text-xs tracking-wider">KERNEL</span>
                <span class="text-emerald-400 font-mono text-xs" x-text="overview.status || 'BOOTING'"></span>
            </div>
            <div class="text-xs"><span class="text-slate-500">queue</span> <span class="font-mono text-white" x-text="overview.kernel?.queue_depth ?? 0"></span></div>
            <div class="text-xs"><span class="text-slate-500">running</span> <span class="font-mono text-emerald-300" x-text="overview.kernel?.running_jobs ?? 0"></span></div>
            <div class="text-xs"><span class="text-slate-500">pending</span> <span class="font-mono text-amber-300" x-text="overview.kernel?.pending_jobs ?? 0"></span></div>
            <div class="text-xs"><span class="text-slate-500">cache hit</span> <span class="font-mono text-teal-300" x-text="pct(overview.kernel?.cache_hit_ratio)"></span></div>
            <div class="text-xs"><span class="text-slate-500">spend</span> <span class="font-mono text-white">$<span x-text="(overview.kernel?.spend_today_usd ?? 0).toFixed(4)"></span></span></div>
            <div class="text-xs"><span class="text-slate-500">today</span> <span class="font-mono text-slate-300" x-text="(overview.kernel?.jobs_today ?? 0) + ' jobs · ' + (overview.kernel?.steps_today ?? 0) + ' steps'"></span></div>
            <div class="ml-auto text-[10px] text-slate-600 font-mono" x-text="overview.business_name ? overview.business_name + ' · ' + (lastSync || '—') : (lastSync || '—')"></div>
        </div>
    </section>

    {{-- ── PROCESSES + KERNEL MODULES (two-column on large screens) ──────── --}}
    <div class="grid grid-cols-1 lg:grid-cols-5 gap-4">

        {{-- PROCESSES — htop-style live agent jobs ──────────────────────── --}}
        <div class="lg:col-span-3 rounded-2xl border border-slate-800 bg-slate-900/60 overflow-hidden">
            <header class="flex items-center justify-between px-4 py-3 border-b border-slate-800">
                <h2 class="text-xs font-semibold text-white uppercase tracking-wider flex items-center gap-2">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>
                    Processes
                </h2>
                <span class="text-xs text-slate-500 font-mono" x-text="processes.length + ' active · ' + recentJobs.length + ' recent'"></span>
            </header>
            <div class="overflow-x-auto max-h-[420px] overflow-y-auto">
                <table class="w-full text-[11px] font-mono">
                    <thead class="text-slate-500 uppercase tracking-wider sticky top-0 bg-slate-900/95 backdrop-blur">
                        <tr>
                            <th class="text-left px-4 py-2 font-medium">pid</th>
                            <th class="text-left font-medium">agent</th>
                            <th class="text-left font-medium">state</th>
                            <th class="text-right font-medium">wait</th>
                            <th class="text-right font-medium">run</th>
                            <th class="text-right font-medium">steps</th>
                            <th class="text-right font-medium">tokens</th>
                            <th class="text-left pl-4 pr-4 font-medium">last syscall</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-800/70">
                        <template x-for="p in processes" :key="p.pid">
                            <tr class="hover:bg-slate-800/40">
                                <td class="px-4 py-1.5 text-slate-400" x-text="p.pid?.substr(0,8) ?? '—'"></td>
                                <td class="text-cyan-300" x-text="p.agent"></td>
                                <td>
                                    <span class="px-1.5 py-0.5 rounded text-[10px] font-semibold"
                                          :class="p.state==='running' ? 'bg-emerald-500/15 text-emerald-300' : 'bg-amber-500/15 text-amber-300'"
                                          x-text="p.state"></span>
                                </td>
                                <td class="text-right text-slate-400" x-text="(p.wait_s ?? 0) + 's'"></td>
                                <td class="text-right text-slate-400" x-text="(p.run_s ?? 0) + 's'"></td>
                                <td class="text-right text-slate-300" x-text="p.steps"></td>
                                <td class="text-right text-slate-400" x-text="(p.tokens ?? 0).toLocaleString()"></td>
                                <td class="pl-4 pr-4 text-slate-300 truncate max-w-[200px]" x-text="p.last_tool ?? '—'"></td>
                            </tr>
                        </template>
                        <template x-if="processes.length === 0">
                            <tr><td colspan="8" class="text-center text-slate-600 py-8 italic">idle — no live processes</td></tr>
                        </template>
                        <template x-for="r in recentJobs" :key="r.pid">
                            <tr class="text-slate-500 opacity-60">
                                <td class="px-4 py-1.5" x-text="r.pid?.substr(0,8)"></td>
                                <td class="text-cyan-700" x-text="r.agent"></td>
                                <td><span class="text-[10px]" :class="r.state==='completed' ? 'text-emerald-600' : 'text-rose-600'" x-text="r.state"></span></td>
                                <td colspan="2" class="text-right" x-text="r.run_s !== null ? r.run_s + 's' : '—'"></td>
                                <td class="text-right" x-text="r.steps"></td>
                                <td class="text-right" x-text="(r.tokens ?? 0).toLocaleString()"></td>
                                <td class="pl-4 pr-4 truncate" x-text="r.completed"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>

        {{-- KERNEL MODULES (six small panels) ───────────────────────────── --}}
        <div class="lg:col-span-2 grid grid-cols-2 gap-3 content-start">

            {{-- Scheduler --}}
            <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
                <h3 class="text-[10px] font-semibold text-cyan-400 uppercase tracking-widest mb-1.5">Scheduler</h3>
                <div class="text-2xl font-mono text-white leading-none" x-text="scheduler.processed_last_hour ?? 0"></div>
                <div class="text-[10px] text-slate-500 mt-0.5">processed / 1h</div>
                <div class="mt-3 space-y-1 text-[11px]">
                    <div class="flex justify-between"><span class="text-slate-500">failed (1h)</span><span class="font-mono text-rose-400" x-text="scheduler.failed_last_hour ?? 0"></span></div>
                    <div class="flex justify-between"><span class="text-slate-500">p95 latency</span><span class="font-mono text-slate-300" x-text="(scheduler.p95_latency_ms ?? 0) + ' ms'"></span></div>
                </div>
            </div>

            {{-- Memory (pgvector) --}}
            <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
                <h3 class="text-[10px] font-semibold text-teal-400 uppercase tracking-widest mb-1.5">Memory</h3>
                <div class="text-2xl font-mono text-white leading-none" x-text="memory.total ?? 0"></div>
                <div class="text-[10px] text-slate-500 mt-0.5" x-text="memory.available ? 'embeddings · pgvector ' + (memory.vector_dim ?? '1536') + 'd' : 'pgvector unavailable'"></div>
                <div class="mt-3 space-y-1 text-[11px]">
                    <div class="flex justify-between"><span class="text-slate-500">tenant</span><span class="font-mono text-slate-300" x-text="memory.by_scope?.tenant ?? 0"></span></div>
                    <div class="flex justify-between"><span class="text-slate-500">shared</span><span class="font-mono text-slate-300" x-text="memory.by_scope?.shared ?? 0"></span></div>
                </div>
            </div>

            {{-- Storage (KB) --}}
            <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
                <h3 class="text-[10px] font-semibold text-violet-400 uppercase tracking-widest mb-1.5">Storage</h3>
                <div class="text-2xl font-mono text-white leading-none" x-text="storage.total ?? 0"></div>
                <div class="text-[10px] text-slate-500 mt-0.5">knowledge entries</div>
                <div class="mt-3 space-y-0.5 text-[11px] max-h-20 overflow-y-auto">
                    <template x-for="row in (storage.by_category || []).slice(0,5)" :key="row.category">
                        <div class="flex justify-between">
                            <span class="text-slate-500 truncate" x-text="row.category"></span>
                            <span class="font-mono text-slate-400" x-text="row.count"></span>
                        </div>
                    </template>
                </div>
            </div>

            {{-- Tools (circuit-breaker / success-rate) --}}
            <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
                <h3 class="text-[10px] font-semibold text-amber-400 uppercase tracking-widest mb-1.5">Tools (24h)</h3>
                <div class="text-2xl font-mono text-white leading-none" x-text="(toolsList || []).length"></div>
                <div class="text-[10px] text-slate-500 mt-0.5">distinct syscalls</div>
                <div class="mt-3 space-y-0.5 text-[11px] max-h-20 overflow-y-auto">
                    <template x-for="t in (toolsList || []).slice(0,5)" :key="t.tool">
                        <div class="flex justify-between gap-2">
                            <span class="text-slate-400 truncate" x-text="t.tool"></span>
                            <span class="font-mono shrink-0"
                                  :class="t.success_rate >= 0.9 ? 'text-emerald-400' : (t.success_rate >= 0.6 ? 'text-amber-300' : 'text-rose-400')"
                                  x-text="(t.success_rate*100).toFixed(0)+'%'"></span>
                        </div>
                    </template>
                </div>
            </div>

            {{-- Context (cache effectiveness — chart!) --}}
            <div class="col-span-2 rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
                <div class="flex items-center justify-between mb-2">
                    <h3 class="text-[10px] font-semibold text-cyan-400 uppercase tracking-widest">Context · Prompt Cache</h3>
                    <span class="text-[10px] text-slate-500 font-mono" x-text="'today hit ' + pct(context.today?.ratio)"></span>
                </div>
                <div class="h-32"><canvas x-ref="contextChart"></canvas></div>
            </div>

            {{-- Policy --}}
            <div class="col-span-2 rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
                <h3 class="text-[10px] font-semibold text-rose-400 uppercase tracking-widest mb-1.5">Policy</h3>
                <div class="grid grid-cols-3 gap-3 text-xs">
                    <div>
                        <div class="text-slate-500 text-[10px] uppercase tracking-wider">spend today</div>
                        <div class="font-mono text-white">$<span x-text="(policy.today_spend_usd ?? 0).toFixed(4)"></span></div>
                    </div>
                    <div>
                        <div class="text-slate-500 text-[10px] uppercase tracking-wider">daily cap</div>
                        <div class="font-mono text-slate-300">$<span x-text="(policy.daily_cap_usd ?? 0).toFixed(2)"></span></div>
                    </div>
                    <div>
                        <div class="text-slate-500 text-[10px] uppercase tracking-wider">dispatch</div>
                        <div class="font-mono" :class="policy.can_dispatch ? 'text-emerald-400' : 'text-rose-400'" x-text="policy.can_dispatch ? 'OPEN' : 'CAPPED'"></div>
                    </div>
                </div>
            </div>

        </div>
    </div>

    {{-- ── CAPABILITY SHEETS ─────────────────────────────────────────────── --}}
    <section class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
        <header class="flex items-center justify-between mb-3">
            <h2 class="text-xs font-semibold text-white uppercase tracking-wider">Capability Sheets</h2>
            <span class="text-xs text-slate-500 font-mono">one card per registered agent</span>
        </header>
        <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-3">
            <template x-for="a in capabilities" :key="a.name">
                <div class="rounded-xl border border-slate-800 bg-slate-950/60 p-4">
                    <div class="flex items-start justify-between mb-2">
                        <div>
                            <div class="text-sm font-semibold text-white capitalize" x-text="a.name"></div>
                            <div class="text-[10px] text-slate-500 font-mono" x-text="a.provider + ' · ' + a.model"></div>
                        </div>
                        <span class="text-[10px] px-1.5 py-0.5 rounded bg-cyan-500/10 text-cyan-300 font-mono"
                              x-text="a.running > 0 ? (a.running + ' RUNNING') : 'IDLE'"></span>
                    </div>
                    <div class="grid grid-cols-3 gap-2 text-[11px] mb-3">
                        <div><div class="text-slate-500 text-[10px] uppercase tracking-wider">knowledge</div><div class="font-mono text-violet-300" x-text="a.knowledge_count"></div></div>
                        <div><div class="text-slate-500 text-[10px] uppercase tracking-wider">success</div><div class="font-mono" :class="a.recent_success_rate >= 0.9 ? 'text-emerald-400' : (a.recent_success_rate >= 0.6 ? 'text-amber-300' : 'text-rose-400')" x-text="pct(a.recent_success_rate)"></div></div>
                        <div><div class="text-slate-500 text-[10px] uppercase tracking-wider">avg tokens</div><div class="font-mono text-slate-300" x-text="(a.recent_avg_tokens || 0).toLocaleString()"></div></div>
                    </div>
                    <div class="text-[11px]">
                        <div class="text-slate-500 text-[10px] uppercase tracking-wider mb-1">tools</div>
                        <div class="flex flex-wrap gap-1">
                            <template x-for="t in (a.tools || []).slice(0,10)" :key="t">
                                <span class="px-1.5 py-0.5 rounded bg-slate-800 text-slate-300 font-mono text-[10px]" x-text="t"></span>
                            </template>
                            <template x-if="(a.tools || []).length > 10">
                                <span class="text-slate-500 text-[10px]" x-text="'+' + ((a.tools || []).length - 10)"></span>
                            </template>
                        </div>
                    </div>
                </div>
            </template>
        </div>
    </section>

    {{-- ── SYSCALL STREAM (dmesg-style) ──────────────────────────────────── --}}
    <section class="rounded-2xl border border-emerald-500/20 bg-black overflow-hidden">
        <header class="flex items-center justify-between px-4 py-2.5 border-b border-emerald-500/10">
            <h2 class="text-xs font-semibold text-emerald-400 uppercase tracking-widest flex items-center gap-2">
                <span class="w-1.5 h-1.5 rounded-full bg-emerald-400 animate-pulse"></span>
                Syscall Stream
            </h2>
            <span class="text-[10px] text-slate-600 font-mono" x-text="syscalls.length + ' events · live'"></span>
        </header>
        <div class="max-h-80 overflow-y-auto p-3 space-y-0.5 font-mono text-[11px]" x-ref="syscallLog">
            <template x-for="s in syscalls" :key="s.id">
                <div class="flex gap-3 leading-tight">
                    <span class="text-slate-600 w-16 shrink-0" x-text="(s.ts || '').substr(11,8)"></span>
                    <span class="text-cyan-400 w-20 shrink-0 truncate" x-text="s.agent"></span>
                    <span class="w-32 shrink-0 truncate"
                          :class="s.ok === false ? 'text-rose-400' : (s.syscall === 'finish' ? 'text-emerald-500' : 'text-emerald-300')"
                          x-text="s.syscall"></span>
                    <span class="text-slate-500 w-14 text-right shrink-0" x-text="(s.latency_ms ?? 0) + 'ms'"></span>
                    <span class="text-slate-600 w-14 text-right shrink-0" x-text="(s.tokens ?? 0) + 't'"></span>
                    <span class="text-slate-400 truncate flex-1" x-text="s.err ?? s.thought ?? ''"></span>
                </div>
            </template>
            <template x-if="syscalls.length === 0">
                <div class="text-slate-700 italic">no recent syscalls</div>
            </template>
        </div>
    </section>

    {{-- ── ONBOARDING / BOOT PANEL ───────────────────────────────────────── --}}
    <section class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4" x-show="onboarding.available">
        <header class="flex items-center justify-between mb-3">
            <h2 class="text-xs font-semibold text-white uppercase tracking-wider">Boot Sequence · Business Profile</h2>
            <span class="text-xs font-mono"
                  :class="(onboarding.overall_confidence ?? 0) >= 90 ? 'text-emerald-400' : 'text-amber-300'"
                  x-text="(onboarding.overall_confidence ?? 0) + '% complete · ' + (onboarding.open_questions ?? 0) + ' open'"></span>
        </header>
        <div class="grid grid-cols-2 md:grid-cols-5 gap-2 text-[11px] font-mono">
            <template x-for="d in (onboarding.dimensions || [])" :key="d.dimension">
                <div class="rounded-lg border border-slate-800 bg-slate-950/50 px-3 py-2">
                    <div class="flex items-center justify-between mb-1">
                        <span class="text-slate-400 text-[10px] uppercase tracking-wider truncate" x-text="d.dimension.replace('_',' ')"></span>
                        <span :class="d.state==='OK' ? 'text-emerald-400' : (d.state==='DEGRADED' ? 'text-amber-300' : (d.state==='WAITING' ? 'text-slate-400' : 'text-rose-400'))"
                              class="text-[10px]" x-text="d.state"></span>
                    </div>
                    <div class="h-1.5 bg-slate-800 rounded overflow-hidden">
                        <div class="h-full rounded transition-all"
                             :class="d.score >= 80 ? 'bg-emerald-400' : (d.score >= 50 ? 'bg-amber-300' : (d.score >= 20 ? 'bg-slate-500' : 'bg-rose-400'))"
                             :style="'width: ' + d.score + '%'"></div>
                    </div>
                    <div class="text-slate-500 mt-1 text-[10px]" x-text="d.score + ' / 100'"></div>
                </div>
            </template>
        </div>
    </section>

    {{-- ── SEMANTIC TERMINAL ─────────────────────────────────────────────── --}}
    <section class="rounded-2xl border border-emerald-500/30 bg-black overflow-hidden">
        <header class="flex items-center justify-between px-4 py-2.5 border-b border-emerald-500/15">
            <h2 class="text-xs font-semibold text-emerald-400 uppercase tracking-widest flex items-center gap-2">
                <span>&gt;</span> Semantic Terminal
            </h2>
            <span class="text-[10px] text-slate-600 font-mono">natural language → live data + actions</span>
        </header>
        <div class="px-4 py-3 max-h-72 overflow-y-auto font-mono text-[12px] space-y-3" x-ref="termLog">
            <template x-if="termHistory.length === 0">
                <div class="text-slate-600 italic">
                    Try: <span class="text-slate-400">what's running</span> · <span class="text-slate-400">today's spend</span> · <span class="text-slate-400">recent failures</span> · <span class="text-slate-400">memory stats</span> · <span class="text-slate-400">approve 42</span>
                </div>
            </template>
            <template x-for="(entry, i) in termHistory" :key="i">
                <div class="space-y-1">
                    <div class="text-emerald-400">&gt; <span class="text-slate-100" x-text="entry.prompt"></span></div>
                    <pre class="text-slate-300 whitespace-pre-wrap pl-4 leading-relaxed" x-text="entry.output"></pre>
                    <template x-if="entry.calls && entry.calls.length">
                        <div class="pl-4 text-[10px] text-slate-600 font-mono">
                            <template x-for="c in entry.calls" :key="c.tool + Math.random()">
                                <div>· called <span class="text-cyan-600" x-text="c.tool"></span></div>
                            </template>
                        </div>
                    </template>
                </div>
            </template>
            <div x-show="termBusy" class="text-emerald-500/60 animate-pulse text-[11px]">working…</div>
        </div>
        <form @submit.prevent="runTerminal" class="flex items-center gap-2 px-4 py-3 border-t border-emerald-500/15 font-mono text-sm">
            <span class="text-emerald-400 select-none">&gt;</span>
            <input type="text" x-model="termInput" :disabled="termBusy" autocomplete="off"
                   class="flex-1 bg-transparent text-slate-100 placeholder-slate-700 outline-none border-0"
                   placeholder="ask anything about the OS…" />
            <button type="submit" :disabled="termBusy || !termInput.trim()"
                    class="text-[11px] text-emerald-400 hover:text-emerald-300 disabled:opacity-30 uppercase tracking-wider">run</button>
        </form>
    </section>

</div>
@endsection

@section('scripts')
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js"></script>
<script>
function agentOs() {
    return {
        // ── data slots ──────────────────────────────────────────────────────
        overview:     {},
        processes:    [],
        recentJobs:   [],
        syscalls:     [],
        scheduler:    {},
        memory:       {},
        storage:      {},
        toolsList:    [],
        context:      { series: [], today: {} },
        policy:       {},
        capabilities: [],
        onboarding:   { available: false, dimensions: [] },
        lastSync:     '',
        lastSyscallId: null,
        contextChart: null,

        // ── terminal ────────────────────────────────────────────────────────
        termInput:    '',
        termHistory:  [],
        termBusy:     false,

        // ── helpers ─────────────────────────────────────────────────────────
        pct(v) {
            if (v === null || v === undefined || isNaN(v)) return '0.0%';
            return (Number(v) * 100).toFixed(1) + '%';
        },
        async getJson(url) {
            try {
                const r = await fetch(url, { headers: { 'Accept': 'application/json' } });
                if (!r.ok) return null;
                return await r.json();
            } catch (e) { return null; }
        },
        nowStr() {
            const d = new Date();
            return d.toLocaleTimeString();
        },

        async init() {
            await this.loadAll(true);
            // staggered polling — light pressure, fresh data
            setInterval(() => this.loadOverview(),  5000);
            setInterval(() => this.loadProcesses(), 3000);
            setInterval(() => this.loadSyscalls(),  3000);
            setInterval(() => this.loadKernel(),    10000);
            setInterval(() => this.loadCapAndBoot(), 20000);
        },

        async loadAll(first = false) {
            await Promise.all([
                this.loadOverview(),
                this.loadProcesses(),
                this.loadSyscalls(first),
                this.loadKernel(),
                this.loadCapAndBoot(),
            ]);
            this.lastSync = this.nowStr();
        },

        async loadOverview() {
            const d = await this.getJson('/dashboard/api/agent-os/overview');
            if (d) { this.overview = d; this.lastSync = this.nowStr(); }
        },

        async loadProcesses() {
            const d = await this.getJson('/dashboard/api/agent-os/processes');
            if (d) { this.processes = d.processes || []; this.recentJobs = d.recent || []; }
        },

        async loadSyscalls(reset = false) {
            const url = reset || !this.lastSyscallId
                ? '/dashboard/api/agent-os/syscalls?limit=50'
                : '/dashboard/api/agent-os/syscalls?limit=30';
            const d = await this.getJson(url);
            if (!d || !Array.isArray(d.syscalls)) return;
            if (reset) {
                this.syscalls = d.syscalls;
            } else {
                // merge new on top, dedupe by id, cap at 80
                const seen = new Set(this.syscalls.map(s => s.id));
                const fresh = d.syscalls.filter(s => !seen.has(s.id));
                this.syscalls = [...fresh, ...this.syscalls].slice(0, 80);
            }
            if (this.syscalls.length) this.lastSyscallId = this.syscalls[0].id;
        },

        async loadKernel() {
            const [s, m, st, t, c, p] = await Promise.all([
                this.getJson('/dashboard/api/agent-os/kernel/scheduler'),
                this.getJson('/dashboard/api/agent-os/kernel/memory'),
                this.getJson('/dashboard/api/agent-os/kernel/storage'),
                this.getJson('/dashboard/api/agent-os/kernel/tools'),
                this.getJson('/dashboard/api/agent-os/kernel/context'),
                this.getJson('/dashboard/api/agent-os/kernel/policy'),
            ]);
            if (s)  this.scheduler  = s;
            if (m)  this.memory     = m;
            if (st) this.storage    = st;
            if (t)  this.toolsList  = t.tools || [];
            if (c)  { this.context  = c; this.drawContextChart(); }
            if (p)  this.policy     = p;
        },

        async loadCapAndBoot() {
            const [cap, ob] = await Promise.all([
                this.getJson('/dashboard/api/agent-os/capabilities'),
                this.getJson('/dashboard/api/agent-os/onboarding'),
            ]);
            if (cap) this.capabilities = cap.agents || [];
            if (ob)  this.onboarding   = ob;
        },

        drawContextChart() {
            if (typeof Chart === 'undefined' || !this.$refs.contextChart) return;
            const series = this.context.series || [];
            const labels = series.map(d => d.day.substr(5));
            const read   = series.map(d => d.read);
            const input  = series.map(d => d.input);
            const write  = series.map(d => d.write);

            const cfg = {
                type: 'bar',
                data: {
                    labels,
                    datasets: [
                        { label: 'cache read',   data: read,  backgroundColor: 'rgba(45,212,191,0.85)', stack: 's' },
                        { label: 'non-cached input', data: input, backgroundColor: 'rgba(100,116,139,0.55)', stack: 's' },
                        { label: 'cache write',  data: write, backgroundColor: 'rgba(244,114,182,0.55)', stack: 's' },
                    ],
                },
                options: {
                    responsive: true, maintainAspectRatio: false,
                    plugins: {
                        legend:  { display: true, labels: { color: '#94a3b8', boxWidth: 8, font: { size: 9 } } },
                        title:    { display: false },
                        subtitle: { display: false },
                        tooltip:  { backgroundColor: '#0f172a', borderColor: '#334155', borderWidth: 1 },
                    },
                    scales: {
                        x: { stacked: true, ticks: { color: '#64748b', font: { size: 9 } }, grid: { display: false } },
                        y: { stacked: true, ticks: { color: '#64748b', font: { size: 9 } }, grid: { color: 'rgba(51,65,85,0.3)' } },
                    },
                },
            };

            if (this.contextChart) {
                this.contextChart.data = cfg.data;
                this.contextChart.update('none');
            } else {
                this.contextChart = new Chart(this.$refs.contextChart, cfg);
            }
        },

        async runTerminal() {
            const prompt = this.termInput.trim();
            if (!prompt || this.termBusy) return;
            this.termBusy = true;
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
            try {
                const r = await fetch('/dashboard/api/agent-os/terminal', {
                    method:  'POST',
                    headers: {
                        'Content-Type':   'application/json',
                        'Accept':         'application/json',
                        'X-CSRF-TOKEN':   csrf || '',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ prompt }),
                });
                const j = await r.json();
                this.termHistory.push({
                    prompt,
                    output: j.ok ? (j.output || '(no response)') : ('error: ' + (j.error || 'unknown')),
                    calls:  j.calls || [],
                });
                this.termInput = '';
                this.$nextTick(() => {
                    if (this.$refs.termLog) this.$refs.termLog.scrollTop = this.$refs.termLog.scrollHeight;
                });
            } catch (e) {
                this.termHistory.push({ prompt, output: 'request failed: ' + e.message, calls: [] });
            } finally {
                this.termBusy = false;
            }
        },
    };
}
</script>
@endsection
