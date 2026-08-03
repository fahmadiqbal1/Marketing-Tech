@extends('layouts.app')
@section('title', 'Approvals')
@section('subtitle', 'Everything waiting on a decision from you — highest risk first')

@section('content')
<div x-data="approvalsApp()" x-init="init()" x-cloak class="space-y-5">

    <div x-show="error" class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-200" x-text="error"></div>
    <div x-show="notice" class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200" x-text="notice"></div>

    {{-- ── Summary ────────────────────────────────────────────────── --}}
    <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
        <div class="stat-card">
            <p class="text-xs text-slate-500 uppercase tracking-wide mb-1">Waiting</p>
            <p class="text-2xl font-bold text-white" x-text="data.counts?.total ?? 0"></p>
        </div>
        <div class="stat-card">
            <p class="text-xs text-slate-500 uppercase tracking-wide mb-1">High risk</p>
            <p class="text-2xl font-bold" :class="(data.counts?.high ?? 0) > 0 ? 'text-red-400' : 'text-slate-500'" x-text="data.counts?.high ?? 0"></p>
        </div>
        <div class="stat-card">
            <p class="text-xs text-slate-500 uppercase tracking-wide mb-1">Expired</p>
            <p class="text-2xl font-bold" :class="(data.counts?.expired ?? 0) > 0 ? 'text-amber-400' : 'text-slate-500'" x-text="data.counts?.expired ?? 0"></p>
        </div>
        <div class="stat-card">
            <p class="text-xs text-slate-500 uppercase tracking-wide mb-1">Clients</p>
            <p class="text-2xl font-bold text-white" x-text="Object.keys(data.counts?.by_client ?? {}).length"></p>
        </div>
    </div>

    {{-- ── Toolbar ────────────────────────────────────────────────── --}}
    <div class="flex flex-wrap items-center gap-3">
        <label class="flex items-center gap-2 text-xs text-slate-400">
            <input type="checkbox" @change="toggleAll($event.target.checked)"
                   class="rounded border-slate-600 bg-slate-800 text-brand-600">
            Select all bulk-eligible
        </label>
        <button @click="bulkApprove()" :disabled="selected.length === 0"
                class="px-3 py-1.5 rounded-lg bg-brand-600 text-xs font-medium text-white hover:bg-brand-500 disabled:opacity-40 disabled:cursor-not-allowed">
            <span x-text="'Approve ' + selected.length + ' selected'"></span>
        </button>
        <button @click="dismissExpired()" x-show="(data.counts?.expired ?? 0) > 0"
                class="px-3 py-1.5 rounded-lg bg-slate-800 border border-slate-700 text-xs text-amber-300 hover:text-amber-200">
            Return expired to draft
        </button>

        <div class="ml-auto flex items-center gap-2">
            <select x-model="clientFilter" class="bg-slate-800 border border-slate-700 rounded-lg text-xs text-slate-300 px-2 py-1.5">
                <option value="">All clients</option>
                <template x-for="(n, name) in (data.counts?.by_client ?? {})" :key="name">
                    <option :value="name" x-text="name + ' (' + n + ')'"></option>
                </template>
            </select>
            <button @click="load()" class="px-3 py-1.5 rounded-lg bg-slate-800 border border-slate-700 text-xs text-slate-300 hover:text-white">Refresh</button>
        </div>
    </div>

    <p class="text-xs text-slate-500">
        Only low and medium risk content can be approved in bulk. High-risk items — budget, regulated claims,
        bulk fan-out — and campaign concepts must be opened individually.
    </p>

    {{-- ── Empty ──────────────────────────────────────────────────── --}}
    <div x-show="!loading && filtered().length === 0"
         class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-6 text-center">
        <p class="text-sm text-emerald-200 font-medium">Nothing waiting on you.</p>
        <p class="text-xs text-emerald-300/70 mt-1">Every client's queue is clear.</p>
    </div>

    {{-- ── Queue ──────────────────────────────────────────────────── --}}
    <div class="space-y-2">
        <template x-for="item in filtered()" :key="item.type + item.id">
            <div class="rounded-xl border bg-slate-900/60 px-4 py-3"
                 :class="item.expired ? 'border-amber-500/40' : 'border-slate-700/50'">
                <div class="flex flex-wrap items-start gap-3">
                    <input type="checkbox" :disabled="!bulkEligible(item)"
                           :checked="selected.includes(item.id)"
                           @change="toggle(item, $event.target.checked)"
                           class="mt-1 rounded border-slate-600 bg-slate-800 text-brand-600 disabled:opacity-30">

                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase" :class="item.risk_classes" x-text="item.risk"></span>
                            <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase bg-slate-700/60 text-slate-300" x-text="item.type"></span>
                            <span class="text-xs text-violet-300 font-medium" x-text="item.client"></span>
                            <span x-show="item.expired" class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase bg-amber-500/20 text-amber-400">expired</span>
                        </div>

                        <p class="text-sm text-white font-medium mt-1.5" x-text="item.title"></p>
                        <p class="text-xs text-slate-400 mt-1 line-clamp-2" x-text="item.preview"></p>

                        <p class="text-[11px] text-slate-500 mt-1.5">
                            <span x-show="item.channel" x-text="item.channel + ' · '"></span>
                            <span x-text="item.age_hours + 'h old'"></span>
                            <span x-show="item.reason" x-text="' · ' + item.reason"></span>
                        </p>
                    </div>

                    <div class="flex items-center gap-2">
                        <a :href="item.detail_url"
                           class="px-2.5 py-1 rounded-md bg-slate-800 border border-slate-700 text-[11px] text-slate-300 hover:text-white">Open</a>
                        <button @click="approveOne(item)"
                                class="px-2.5 py-1 rounded-md bg-brand-600 text-[11px] font-medium text-white hover:bg-brand-500">Approve</button>
                    </div>
                </div>
            </div>
        </template>
    </div>
</div>

<script>
function approvalsApp() {
    return {
        data: {},
        loading: false,
        error: '',
        notice: '',
        selected: [],
        clientFilter: '',

        init() {
            this.load();
            setInterval(() => this.load(), 60000);
        },

        filtered() {
            const items = this.data.items ?? [];
            return this.clientFilter ? items.filter(i => i.client === this.clientFilter) : items;
        },

        // Mirrors the server rule in ApprovalController::apiBulkApprove — the
        // server is authoritative and re-checks, this just avoids dead clicks.
        // Expired items are excluded: approving a stale "this week only" post
        // by ticking a box is the mistake the expiry window exists to catch.
        bulkEligible(item) {
            return item.type === 'content'
                && !item.expired
                && (item.risk === 'low' || item.risk === 'medium');
        },

        toggle(item, checked) {
            if (checked) {
                if (!this.selected.includes(item.id)) this.selected.push(item.id);
            } else {
                this.selected = this.selected.filter(id => id !== item.id);
            }
        },

        toggleAll(checked) {
            this.selected = checked ? this.filtered().filter(i => this.bulkEligible(i)).map(i => i.id) : [];
        },

        async load() {
            this.loading = true;
            this.error = '';
            try {
                const res = await fetch('/dashboard/api/approvals', { headers: { 'Accept': 'application/json' } });
                if (!res.ok) throw new Error('Request failed (' + res.status + ')');
                this.data = await res.json();
                // Drop selections for items that are no longer queued.
                const live = new Set((this.data.items ?? []).map(i => i.id));
                this.selected = this.selected.filter(id => live.has(id));
            } catch (e) {
                this.error = 'Could not load the approval queue: ' + e.message;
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

        async approveOne(item) {
            try {
                await this.post(item.approve_url);
                this.notice = 'Approved: ' + item.title;
                this.load();
            } catch (e) { this.error = e.message; }
        },

        async bulkApprove() {
            if (!confirm('Approve ' + this.selected.length + ' item(s)?')) return;
            try {
                const res = await this.post('/dashboard/api/approvals/bulk-approve', { ids: this.selected });
                this.notice = res.approved + ' approved'
                    + (res.refused?.length ? ', ' + res.refused.length + ' refused (too risky for bulk)' : '') + '.';
                this.selected = [];
                this.load();
            } catch (e) { this.error = e.message; }
        },

        async dismissExpired() {
            if (!confirm('Return every expired item to draft? They will not be published.')) return;
            try {
                const res = await this.post('/dashboard/api/approvals/dismiss-expired');
                this.notice = res.dismissed + ' expired item(s) returned to draft.';
                this.load();
            } catch (e) { this.error = e.message; }
        },
    };
}
</script>
@endsection
