@extends('layouts.app')
@section('title', 'Outcomes')
@section('subtitle', 'What the marketing actually produced — leads, conversions, revenue and what it cost')

@section('content')
<div x-data="outcomesApp()" x-init="init()" x-cloak class="space-y-5">

    <div x-show="error" class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-200" x-text="error"></div>
    <div x-show="notice" class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200" x-text="notice"></div>

    {{-- ── Business outcome first, activity second ─────────────────── --}}
    <div>
        <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-2">Business outcome</p>
        <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
            <template x-for="c in outcomeCards()" :key="c.label">
                <div class="stat-card">
                    <p class="text-[10px] text-slate-500 uppercase tracking-wide" x-text="c.label"></p>
                    <p class="text-xl font-bold mt-1" :class="c.tone" x-text="c.value"></p>
                    <p class="text-[10px] text-slate-600 mt-0.5" x-text="c.note"></p>
                </div>
            </template>
        </div>
    </div>

    <div>
        <p class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-2">Activity</p>
        <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
            <template x-for="c in activityCards()" :key="c.label">
                <div class="stat-card">
                    <p class="text-[10px] text-slate-500 uppercase tracking-wide" x-text="c.label"></p>
                    <p class="text-xl font-bold mt-1 text-slate-300" x-text="c.value"></p>
                </div>
            </template>
        </div>
    </div>

    {{-- ── Caveats: what these numbers cannot support ──────────────── --}}
    <div x-show="(data.summary?.caveats ?? []).length"
         class="rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 py-3">
        <p class="text-xs font-semibold text-amber-300 uppercase tracking-wider mb-1.5">Read these numbers with care</p>
        <ul class="space-y-1">
            <template x-for="(c, i) in (data.summary?.caveats ?? [])" :key="i">
                <li class="text-sm text-amber-200/90" x-text="'• ' + c"></li>
            </template>
        </ul>
        <p class="text-[11px] text-amber-300/70 mt-2"
           x-text="'Attribution coverage: ' + Math.round((data.summary?.attribution?.coverage ?? 0) * 100) + '% of outcomes could be traced to a campaign.'"></p>
    </div>

    {{-- ── Record what we cannot observe ───────────────────────────── --}}
    <section class="rounded-xl border border-slate-700/50 bg-slate-900/60">
        <header class="px-4 py-3 border-b border-slate-700/50">
            <h2 class="text-sm font-semibold text-white">Record an outcome</h2>
            <p class="text-xs text-slate-500 mt-0.5">
                Bookings, sales and their value happen off-platform. Enter them here — without revenue, ROAS cannot be calculated.
            </p>
        </header>
        <div class="px-4 py-3 flex flex-wrap items-end gap-3">
            <label class="flex flex-col gap-1">
                <span class="text-[11px] text-slate-500 uppercase tracking-wide">Type</span>
                <select x-model="form.stage" class="bg-slate-800 border border-slate-700 rounded-lg text-sm text-white px-2 py-1.5">
                    <option value="lead">Lead</option>
                    <option value="qualified_lead">Qualified lead</option>
                    <option value="conversion">Conversion</option>
                    <option value="revenue">Revenue</option>
                    <option value="spend">Spend</option>
                </select>
            </label>
            <label class="flex flex-col gap-1">
                <span class="text-[11px] text-slate-500 uppercase tracking-wide">Quantity</span>
                <input type="number" min="1" x-model.number="form.quantity"
                       class="w-24 bg-slate-800 border border-slate-700 rounded-lg text-sm text-white px-2 py-1.5">
            </label>
            <label class="flex flex-col gap-1">
                <span class="text-[11px] text-slate-500 uppercase tracking-wide">Value (USD)</span>
                <input type="number" min="0" step="0.01" x-model.number="form.value_usd" placeholder="optional"
                       class="w-32 bg-slate-800 border border-slate-700 rounded-lg text-sm text-white px-2 py-1.5">
            </label>
            <label class="flex flex-col gap-1 flex-1 min-w-[180px]">
                <span class="text-[11px] text-slate-500 uppercase tracking-wide">Campaign (for attribution)</span>
                <select x-model="form.campaign_id" class="bg-slate-800 border border-slate-700 rounded-lg text-sm text-white px-2 py-1.5">
                    <option value="">Not attributable</option>
                    <template x-for="c in (data.campaigns ?? [])" :key="c.campaign_id">
                        <option :value="c.campaign_id" x-text="c.name"></option>
                    </template>
                </select>
            </label>
            <button @click="record()"
                    class="px-3 py-1.5 rounded-lg bg-brand-600 text-xs font-medium text-white hover:bg-brand-500">Record</button>
        </div>
    </section>

    {{-- ── Per campaign, ranked on business outcome ────────────────── --}}
    <section x-show="(data.campaigns ?? []).length" class="rounded-xl border border-slate-700/50 bg-slate-900/60">
        <header class="px-4 py-3 border-b border-slate-700/50">
            <h2 class="text-sm font-semibold text-white">By campaign</h2>
            <p class="text-xs text-slate-500 mt-0.5">Ranked on conversions and leads — not on clicks.</p>
        </header>
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-[11px] uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="text-left font-medium px-4 py-2">Campaign</th>
                        <th class="text-right font-medium px-4 py-2">Clicks</th>
                        <th class="text-right font-medium px-4 py-2">Leads</th>
                        <th class="text-right font-medium px-4 py-2">Conversions</th>
                        <th class="text-right font-medium px-4 py-2">Revenue</th>
                        <th class="text-right font-medium px-4 py-2">CPL</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    <template x-for="c in (data.campaigns ?? [])" :key="c.campaign_id">
                        <tr class="hover:bg-slate-900/50">
                            <td class="px-4 py-2">
                                <a :href="'/dashboard/campaigns/' + c.campaign_id" class="text-white hover:text-violet-300" x-text="c.name"></a>
                            </td>
                            <td class="px-4 py-2 text-right text-slate-400" x-text="c.metrics.clicks"></td>
                            <td class="px-4 py-2 text-right text-slate-300" x-text="c.metrics.leads"></td>
                            <td class="px-4 py-2 text-right font-medium"
                                :class="c.metrics.conversions > 0 ? 'text-emerald-400' : 'text-slate-600'"
                                x-text="c.metrics.conversions"></td>
                            <td class="px-4 py-2 text-right text-slate-300" x-text="'$' + c.metrics.revenue_usd.toFixed(2)"></td>
                            <td class="px-4 py-2 text-right text-slate-400" x-text="c.metrics.cpl_usd !== null ? '$' + c.metrics.cpl_usd.toFixed(2) : '—'"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </section>
</div>

<script>
function outcomesApp() {
    return {
        data: {},
        error: '',
        notice: '',
        form: { stage: 'conversion', quantity: 1, value_usd: null, campaign_id: '' },

        init() { this.load(); },

        m() { return this.data.summary?.metrics ?? {}; },

        outcomeCards() {
            const m = this.m();
            const money = v => v === null || v === undefined ? '—' : '$' + Number(v).toFixed(2);
            return [
                { label: 'Leads',       value: m.leads ?? 0,        tone: (m.leads ?? 0) > 0 ? 'text-white' : 'text-slate-600', note: '' },
                { label: 'Conversions', value: m.conversions ?? 0,  tone: (m.conversions ?? 0) > 0 ? 'text-emerald-400' : 'text-slate-600', note: '' },
                { label: 'Revenue',     value: money(m.revenue_usd), tone: 'text-white', note: '' },
                { label: 'Cost / lead', value: money(m.cpl_usd),     tone: 'text-slate-300', note: m.cpl_usd === null ? 'needs spend + leads' : '' },
                { label: 'CAC',         value: money(m.cac_usd),     tone: 'text-slate-300', note: m.cac_usd === null ? 'needs conversions' : '' },
                { label: 'ROAS',        value: m.roas !== null && m.roas !== undefined ? m.roas.toFixed(2) + '×' : '—',
                  tone: (m.roas ?? 0) >= 1 ? 'text-emerald-400' : 'text-slate-300', note: m.roas === null ? 'needs revenue + spend' : '' },
            ];
        },

        activityCards() {
            const m = this.m();
            return [
                { label: 'Impressions', value: m.impressions ?? 0 },
                { label: 'Clicks',      value: m.clicks ?? 0 },
                { label: 'CTR',         value: m.ctr !== null && m.ctr !== undefined ? m.ctr.toFixed(2) + '%' : '—' },
            ];
        },

        async load() {
            this.error = '';
            try {
                const res = await fetch('/dashboard/api/outcomes', { headers: { 'Accept': 'application/json' } });
                if (!res.ok) throw new Error('Request failed (' + res.status + ')');
                this.data = await res.json();
            } catch (e) {
                this.error = 'Could not load outcomes: ' + e.message;
            }
        },

        async record() {
            this.error = ''; this.notice = '';
            try {
                const body = { stage: this.form.stage, quantity: this.form.quantity || 1 };
                if (this.form.value_usd) body.value_usd = this.form.value_usd;
                if (this.form.campaign_id) body.campaign_id = this.form.campaign_id;

                const res = await fetch('/dashboard/api/outcomes', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: JSON.stringify(body),
                });
                const json = await res.json().catch(() => ({}));
                if (!res.ok) throw new Error(json.error || ('Request failed (' + res.status + ')'));

                this.notice = 'Recorded.';
                this.form.value_usd = null;
                this.load();
            } catch (e) { this.error = e.message; }
        },
    };
}
</script>
@endsection
