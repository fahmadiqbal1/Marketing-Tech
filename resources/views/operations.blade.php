@extends('layouts.app')
@section('title', 'Exceptions')
@section('subtitle', 'Everything that is stuck, unverified or blocked — in one place')

@section('content')
<div x-data="operationsApp()" x-init="init()" x-cloak class="space-y-5">

    <div x-show="error" class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-200" x-text="error"></div>
    <div x-show="notice" class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200" x-text="notice"></div>

    {{-- ── Summary ────────────────────────────────────────────────── --}}
    <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
        <template x-for="card in summary()" :key="card.key">
            <div class="stat-card">
                <p class="text-xs text-slate-500 uppercase tracking-wide mb-1" x-text="card.label"></p>
                <p class="text-2xl font-bold" :class="card.count > 0 ? card.color : 'text-slate-500'" x-text="card.count"></p>
            </div>
        </template>
    </div>

    <div class="flex items-center gap-3">
        <button @click="load()" :disabled="loading"
                class="px-3 py-1.5 rounded-lg bg-slate-800 border border-slate-700 text-xs text-slate-300 hover:text-white disabled:opacity-50">
            <span x-text="loading ? 'Refreshing…' : 'Refresh'"></span>
        </button>
        <button @click="reconcileNow()"
                class="px-3 py-1.5 rounded-lg bg-brand-600 text-xs font-medium text-white hover:bg-brand-500">
            Reconcile publishes now
        </button>
        <span class="ml-auto text-xs text-slate-500" x-text="data.generated_at ? 'Updated ' + new Date(data.generated_at).toLocaleTimeString() : ''"></span>
    </div>

    {{-- ── All clear ──────────────────────────────────────────────── --}}
    <div x-show="!loading && totalExceptions() === 0"
         class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-6 text-center">
        <p class="text-sm text-emerald-200 font-medium">No exceptions.</p>
        <p class="text-xs text-emerald-300/70 mt-1">Nothing is stuck, unverified or blocked right now.</p>
    </div>

    {{-- ── Circuit breakers ───────────────────────────────────────── --}}
    <section x-show="data.breakers?.length" class="rounded-xl border border-slate-700/50 bg-slate-900/60">
        <header class="px-4 py-3 border-b border-slate-700/50 flex items-center gap-2">
            <h2 class="text-sm font-semibold text-white">Circuit breakers</h2>
            <span class="text-xs text-slate-500">A tool is refusing calls after repeated failures</span>
        </header>
        <div class="divide-y divide-slate-800">
            <template x-for="b in data.breakers" :key="b.scope">
                <div class="px-4 py-3 flex flex-wrap items-center gap-3">
                    <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase"
                          :class="b.state === 'open' ? 'bg-red-500/20 text-red-400' : 'bg-amber-500/20 text-amber-400'"
                          x-text="b.state.replace('_',' ')"></span>
                    <div class="min-w-0">
                        <p class="text-sm text-white font-medium truncate">
                            <span x-text="b.tool"></span>
                            <span class="text-slate-500" x-show="b.target" x-text="' → ' + b.target"></span>
                        </p>
                        <p class="text-xs text-slate-500 truncate" x-text="b.last_error || 'no error recorded'"></p>
                    </div>
                    <div class="ml-auto flex items-center gap-3">
                        <span class="text-xs text-slate-500"
                              x-show="b.next_probe_in !== null"
                              x-text="'retry probe in ' + b.next_probe_in + 's'"></span>
                        <span class="text-xs text-slate-600" x-text="'opened ×' + b.opens"></span>
                        <button @click="resetBreaker(b)"
                                class="px-2.5 py-1 rounded-md bg-slate-800 border border-slate-700 text-[11px] text-slate-300 hover:text-white">
                            Reset
                        </button>
                    </div>
                </div>
            </template>
        </div>
    </section>

    {{-- ── Unverified publishes ───────────────────────────────────── --}}
    <section x-show="data.unverified_posts?.length" class="rounded-xl border border-slate-700/50 bg-slate-900/60">
        <header class="px-4 py-3 border-b border-slate-700/50">
            <h2 class="text-sm font-semibold text-white">Unverified publishes</h2>
            <p class="text-xs text-slate-500 mt-0.5">
                We could not confirm whether these reached the platform, so they are held rather than retried.
                Reconciliation checks the platform automatically; release the claim only if you have confirmed the post is NOT live.
            </p>
        </header>
        <div class="divide-y divide-slate-800">
            <template x-for="p in data.unverified_posts" :key="p.receipt_id">
                <div class="px-4 py-3 flex flex-wrap items-center gap-3">
                    <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase bg-amber-500/20 text-amber-400" x-text="p.status"></span>
                    <div class="min-w-0">
                        <p class="text-sm text-white font-medium truncate" x-text="p.title"></p>
                        <p class="text-xs text-slate-500 truncate">
                            <span x-text="p.platform"></span>
                            <span x-show="p.error" x-text="' — ' + p.error"></span>
                        </p>
                    </div>
                    <div class="ml-auto flex items-center gap-3">
                        <span class="text-xs text-slate-500" x-text="p.age_min + 'm ago'"></span>
                        <button @click="releaseReceipt(p)"
                                class="px-2.5 py-1 rounded-md bg-slate-800 border border-slate-700 text-[11px] text-amber-300 hover:text-amber-200">
                            Release claim
                        </button>
                    </div>
                </div>
            </template>
        </div>
    </section>

    {{-- ── Stuck tasks ────────────────────────────────────────────── --}}
    <section x-show="data.stuck_tasks?.length" class="rounded-xl border border-slate-700/50 bg-slate-900/60">
        <header class="px-4 py-3 border-b border-slate-700/50">
            <h2 class="text-sm font-semibold text-white">Stuck workflow tasks</h2>
            <p class="text-xs text-slate-500 mt-0.5">Dispatched but past their timeout. The next workflow tick reaps them.</p>
        </header>
        <div class="divide-y divide-slate-800">
            <template x-for="t in data.stuck_tasks" :key="t.task_id">
                <div class="px-4 py-3 flex flex-wrap items-center gap-3">
                    <div class="min-w-0">
                        <p class="text-sm text-white font-medium truncate" x-text="t.name"></p>
                        <p class="text-xs text-slate-500" x-text="(t.agent_type || 'task') + ' · timeout ' + t.timeout_s + 's'"></p>
                    </div>
                    <div class="ml-auto flex items-center gap-3">
                        <span class="text-xs text-amber-400" x-text="'running ' + t.running_for + 'm'"></span>
                        <a :href="'/dashboard/workflows?id=' + t.workflow_id"
                           class="px-2.5 py-1 rounded-md bg-slate-800 border border-slate-700 text-[11px] text-slate-300 hover:text-white">
                            Open workflow
                        </a>
                    </div>
                </div>
            </template>
        </div>
    </section>

    {{-- ── Failed workflows ───────────────────────────────────────── --}}
    <section x-show="data.failed_workflows?.length" class="rounded-xl border border-slate-700/50 bg-slate-900/60">
        <header class="px-4 py-3 border-b border-slate-700/50">
            <h2 class="text-sm font-semibold text-white">Failed workflows (7 days)</h2>
        </header>
        <div class="divide-y divide-slate-800">
            <template x-for="w in data.failed_workflows" :key="w.id">
                <div class="px-4 py-3 flex flex-wrap items-center gap-3">
                    <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase"
                          :class="w.exhausted ? 'bg-red-500/20 text-red-400' : 'bg-amber-500/20 text-amber-400'"
                          x-text="w.exhausted ? 'exhausted' : 'retrying'"></span>
                    <div class="min-w-0">
                        <p class="text-sm text-white font-medium truncate" x-text="w.name"></p>
                        <p class="text-xs text-slate-500 truncate" x-text="w.error || 'no error recorded'"></p>
                    </div>
                    <div class="ml-auto flex items-center gap-3">
                        <span class="text-xs text-slate-600" x-text="'attempts ' + w.retries"></span>
                        <button @click="retryWorkflow(w)"
                                class="px-2.5 py-1 rounded-md bg-slate-800 border border-slate-700 text-[11px] text-slate-300 hover:text-white">
                            Retry
                        </button>
                    </div>
                </div>
            </template>
        </div>
    </section>

    {{-- ── Dead letters ───────────────────────────────────────────── --}}
    <section x-show="data.dead_letters?.length" class="rounded-xl border border-slate-700/50 bg-slate-900/60">
        <header class="px-4 py-3 border-b border-slate-700/50">
            <h2 class="text-sm font-semibold text-white">Agent dead letters</h2>
            <p class="text-xs text-slate-500 mt-0.5">Agents that used their whole step budget without producing an answer.</p>
        </header>
        <div class="divide-y divide-slate-800">
            <template x-for="d in data.dead_letters" :key="d.id">
                <div class="px-4 py-3 flex flex-wrap items-center gap-3">
                    <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase bg-red-500/20 text-red-400" x-text="d.agent_type"></span>
                    <div class="min-w-0">
                        <p class="text-sm text-white truncate" x-text="d.instruction || d.agent_job_id"></p>
                        <p class="text-xs text-slate-500" x-text="d.reason + ' at step ' + d.last_step"></p>
                    </div>
                    <span class="text-xs text-slate-500" x-text="d.at"></span>
                    <div class="ml-auto flex gap-1.5">
                        <button @click="retryDeadLetter(d)" class="px-2 py-1 rounded text-xs border border-violet-500/40 text-violet-300 hover:bg-violet-500/10">Retry</button>
                        <button @click="resolveDeadLetter(d)" class="px-2 py-1 rounded text-xs border border-emerald-500/40 text-emerald-300 hover:bg-emerald-500/10">Resolve</button>
                        <button @click="abandonDeadLetter(d)" class="px-2 py-1 rounded text-xs border border-slate-600 text-slate-400 hover:bg-slate-700/50">Abandon</button>
                    </div>
                </div>
            </template>
        </div>
    </section>
</div>

<script>
function operationsApp() {
    return {
        data: {},
        loading: false,
        error: '',
        notice: '',
        timer: null,

        init() {
            this.load();
            // Slow poll — this is a triage screen, not a live console.
            this.timer = setInterval(() => this.load(), 30000);
        },

        totalExceptions() {
            return (this.data.breakers?.length ?? 0)
                 + (this.data.unverified_posts?.length ?? 0)
                 + (this.data.stuck_tasks?.length ?? 0)
                 + (this.data.failed_workflows?.length ?? 0)
                 + (this.data.dead_letters?.length ?? 0);
        },

        summary() {
            return [
                { key: 'br',  label: 'Breakers',    count: this.data.breakers?.length ?? 0,          color: 'text-red-400' },
                { key: 'up',  label: 'Unverified',  count: this.data.unverified_posts?.length ?? 0,  color: 'text-amber-400' },
                { key: 'st',  label: 'Stuck tasks', count: this.data.stuck_tasks?.length ?? 0,       color: 'text-amber-400' },
                { key: 'fw',  label: 'Failed flows',count: this.data.failed_workflows?.length ?? 0,  color: 'text-red-400' },
                { key: 'dl',  label: 'Dead letters',count: this.data.dead_letters?.length ?? 0,      color: 'text-red-400' },
                { key: 'fq',  label: 'Failed jobs', count: this.data.failed_queue_jobs ?? 0,         color: 'text-red-400' },
            ];
        },

        async load() {
            this.loading = true;
            this.error = '';
            try {
                const res = await fetch('/dashboard/api/exceptions', { headers: { 'Accept': 'application/json' } });
                if (!res.ok) throw new Error('Request failed (' + res.status + ')');
                this.data = await res.json();
            } catch (e) {
                this.error = 'Could not load exceptions: ' + e.message;
            } finally {
                this.loading = false;
            }
        },

        async post(url, body) {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                },
                body: body ? JSON.stringify(body) : null,
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(json.error || ('Request failed (' + res.status + ')'));
            return json;
        },

        async resetBreaker(b) {
            if (!confirm('Reset the breaker for "' + b.tool + '"? Traffic resumes immediately.')) return;
            try {
                await this.post('/dashboard/api/exceptions/breakers/reset', { scope: b.scope });
                this.notice = 'Breaker reset.';
                this.load();
            } catch (e) { this.error = e.message; }
        },

        async releaseReceipt(p) {
            if (!confirm(
                'Release the publish claim for "' + p.title + '"?\n\n'
                + 'Only do this if you have checked the platform and the post is NOT live. '
                + 'Releasing a claim for a post that did go out will publish it a second time.'
            )) return;
            try {
                await this.post('/dashboard/api/exceptions/receipts/' + p.receipt_id + '/release');
                this.notice = 'Claim released — the entry will be retried on the next tick.';
                this.load();
            } catch (e) { this.error = e.message; }
        },

        async reconcileNow() {
            try {
                await this.post('/dashboard/api/exceptions/reconcile');
                this.notice = 'Reconciliation queued — it compares local state against the platforms.';
            } catch (e) { this.error = e.message; }
        },

        async retryDeadLetter(d) {
            if (!confirm('Re-dispatch a fresh agent job for "' + (d.instruction || d.agent_job_id) + '"?')) return;
            try {
                await this.post('/dashboard/api/exceptions/dead-letters/' + d.id + '/retry');
                this.notice = 'Retried as a new agent job.';
                this.load();
            } catch (e) { this.error = e.message; }
        },

        async resolveDeadLetter(d) {
            const note = prompt('Optional note (e.g. "fixed manually"):') || '';
            try {
                await this.post('/dashboard/api/exceptions/dead-letters/' + d.id + '/resolve', { note });
                this.notice = 'Marked resolved.';
                this.load();
            } catch (e) { this.error = e.message; }
        },

        async abandonDeadLetter(d) {
            const note = prompt('Optional note (e.g. "stale, no longer relevant"):') || '';
            try {
                await this.post('/dashboard/api/exceptions/dead-letters/' + d.id + '/abandon', { note });
                this.notice = 'Marked abandoned.';
                this.load();
            } catch (e) { this.error = e.message; }
        },

        async retryWorkflow(w) {
            try {
                await this.post('/dashboard/api/workflows/' + w.id + '/retry');
                this.notice = 'Workflow re-queued.';
                this.load();
            } catch (e) { this.error = e.message; }
        },
    };
}
</script>
@endsection
