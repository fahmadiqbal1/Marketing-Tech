@extends('layouts.app')
@section('title', 'Operator · Portfolio')
@section('subtitle', 'Every client on one screen — approvals, health, spend and what needs a decision')

@section('content')
<div x-data="portfolioApp()" x-init="init()" x-cloak class="space-y-6">

    <div x-show="error" class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-200" x-text="error"></div>

    {{-- ── Portfolio roll-up ──────────────────────────────────────── --}}
    <div class="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-7 gap-3">
        <template x-for="card in summary()" :key="card.label">
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-4">
                <p class="text-[10px] text-slate-500 uppercase tracking-wider" x-text="card.label"></p>
                <p class="text-xl font-bold mt-1" :class="card.tone" x-text="card.value"></p>
            </div>
        </template>
    </div>

    {{-- ── Needs a decision from you ──────────────────────────────── --}}
    <section>
        <h2 class="text-sm font-semibold text-white mb-2">Needs a decision from you</h2>

        <div x-show="!loading && (data.attention?.length ?? 0) === 0"
             class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-5 text-center">
            <p class="text-sm text-emerald-200 font-medium">Nothing needs you across the portfolio.</p>
        </div>

        <div class="space-y-2">
            <template x-for="(a, i) in (data.attention ?? [])" :key="i">
                <a :href="a.url"
                   class="block rounded-xl border bg-slate-900/60 px-4 py-3 hover:bg-slate-900 transition-colors"
                   :class="a.severity === 'error' ? 'border-red-500/40'
                         : a.severity === 'warning' ? 'border-amber-500/40' : 'border-slate-700/50'">
                    <div class="flex items-center gap-3">
                        <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase"
                              :class="a.severity === 'error' ? 'bg-red-500/20 text-red-400'
                                    : a.severity === 'warning' ? 'bg-amber-500/20 text-amber-400'
                                    : 'bg-slate-700/60 text-slate-300'"
                              x-text="a.severity"></span>
                        <span class="text-sm text-violet-300 font-medium" x-text="a.client"></span>
                        <span class="text-sm text-slate-300" x-text="a.reason"></span>

                        {{-- Value at stake, only when this client's own ledger
                             can support the figure. Never an invented number. --}}
                        <span x-show="a.value_usd !== null"
                              class="ml-auto text-xs font-medium text-emerald-300 whitespace-nowrap"
                              :title="a.value_note"
                              x-text="'~$' + (a.value_usd ?? 0).toFixed(0) + ' at stake'"></span>
                    </div>
                </a>
            </template>
        </div>
    </section>

    {{-- ── Client grid ────────────────────────────────────────────── --}}
    <section>
        <div class="flex items-center gap-3 mb-2">
            <h2 class="text-sm font-semibold text-white">Clients</h2>
            <span class="ml-auto text-xs text-slate-500"
                  x-text="data.generated_at ? 'Updated ' + new Date(data.generated_at).toLocaleTimeString() : ''"></span>
        </div>

        <div class="overflow-x-auto rounded-2xl border border-slate-800">
            <table class="min-w-full text-sm">
                <thead class="bg-slate-900/80 text-[11px] uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="text-left font-medium px-4 py-2.5">Client</th>
                        <th class="text-left font-medium px-4 py-2.5">Autonomy</th>
                        <th class="text-right font-medium px-4 py-2.5">Ready</th>
                        <th class="text-right font-medium px-4 py-2.5">Waiting</th>
                        <th class="text-right font-medium px-4 py-2.5">Next 24h</th>
                        <th class="text-right font-medium px-4 py-2.5">Published 7d</th>
                        <th class="text-right font-medium px-4 py-2.5">AI spend</th>
                        <th class="text-left font-medium px-4 py-2.5">Health</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    <template x-for="c in (data.clients ?? [])" :key="c.id">
                        <tr class="hover:bg-slate-900/50">
                            <td class="px-4 py-2.5">
                                <a :href="'/admin/tenants/' + c.id" class="text-white hover:text-violet-300 font-medium" x-text="c.name"></a>
                                <span x-show="!c.is_active" class="ml-2 px-1.5 py-0.5 rounded text-[10px] bg-red-500/20 text-red-400">suspended</span>
                            </td>
                            <td class="px-4 py-2.5">
                                <span class="text-slate-300" x-text="c.autonomy_label"></span>
                                <span x-show="c.autonomy_downgraded"
                                      class="ml-1.5 px-1.5 py-0.5 rounded text-[10px] bg-amber-500/20 text-amber-400"
                                      title="Configured higher, capped by readiness">capped</span>
                            </td>
                            <td class="px-4 py-2.5 text-right">
                                <span :class="c.readiness_score === 100 ? 'text-emerald-400' : c.readiness_score >= 60 ? 'text-amber-400' : 'text-red-400'"
                                      x-text="c.readiness_score + '%'"></span>
                            </td>
                            <td class="px-4 py-2.5 text-right" :class="c.pending_approvals > 0 ? 'text-white font-medium' : 'text-slate-600'" x-text="c.pending_approvals"></td>
                            <td class="px-4 py-2.5 text-right text-slate-400" x-text="c.scheduled_24h"></td>
                            <td class="px-4 py-2.5 text-right" :class="c.published_7d === 0 ? 'text-amber-400' : 'text-slate-400'" x-text="c.published_7d"></td>
                            <td class="px-4 py-2.5 text-right text-slate-400" x-text="'$' + c.ai_spend_mtd.toFixed(2)"></td>
                            <td class="px-4 py-2.5">
                                <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase"
                                      :class="c.health === 'ok' ? 'bg-emerald-500/20 text-emerald-400'
                                            : c.health === 'warning' ? 'bg-amber-500/20 text-amber-400'
                                            : c.health === 'suspended' ? 'bg-slate-700/60 text-slate-400'
                                            : 'bg-red-500/20 text-red-400'"
                                      x-text="c.health"></span>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </section>
</div>

<script>
function portfolioApp() {
    return {
        data: {},
        loading: false,
        error: '',

        init() {
            this.load();
            setInterval(() => this.load(), 60000);
        },

        summary() {
            const t = this.data.totals ?? {};
            return [
                { label: 'Clients',        value: t.clients ?? 0,            tone: 'text-white' },
                { label: 'Waiting on you', value: t.pending_approvals ?? 0,  tone: (t.pending_approvals ?? 0) > 0 ? 'text-white' : 'text-slate-600' },
                { label: 'Next 24h',       value: t.scheduled_24h ?? 0,      tone: 'text-slate-300' },
                { label: 'AI spend MTD',   value: '$' + (t.ai_spend_mtd ?? 0).toFixed(2), tone: 'text-slate-300' },
                { label: 'Agents running', value: t.agent_jobs_running ?? 0, tone: 'text-slate-300' },
                { label: 'Stuck tasks',    value: t.stuck_tasks ?? 0,        tone: (t.stuck_tasks ?? 0) > 0 ? 'text-amber-400' : 'text-slate-600' },
                { label: 'Failed jobs',    value: t.failed_queue_jobs ?? 0,  tone: (t.failed_queue_jobs ?? 0) > 0 ? 'text-red-400' : 'text-slate-600' },
            ];
        },

        async load() {
            this.loading = true;
            this.error = '';
            try {
                const res = await fetch('/admin/portfolio/overview', { headers: { 'Accept': 'application/json' } });
                if (!res.ok) throw new Error('Request failed (' + res.status + ')');
                this.data = await res.json();
            } catch (e) {
                this.error = 'Could not load the portfolio: ' + e.message;
            } finally {
                this.loading = false;
            }
        },
    };
}
</script>
@endsection
