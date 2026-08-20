@extends('layouts.app')
@section('title', 'Audit Timeline')
@section('subtitle', 'Everything the platform observed and every decision it made, in one feed')

@section('content')
<div x-data="auditApp()" x-init="init()" x-cloak class="space-y-4">
    <div x-show="warning" class="rounded-xl border border-orange-500/30 bg-orange-500/10 px-4 py-3 text-sm text-orange-200" x-text="warning"></div>
    <div x-show="error" class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-200" x-text="error"></div>

    {{-- ── Filters ────────────────────────────────────────────────── --}}
    <div class="flex flex-wrap items-center gap-3">
        <div class="flex bg-slate-800/60 border border-slate-700/50 rounded-lg p-1 gap-0.5">
            <button @click="kindFilter = ''; severityFilter = ''; currentPage = 1; load()"
                class="px-3 py-1.5 rounded-md text-xs font-medium transition-all active:scale-95"
                :class="kindFilter === '' ? 'bg-brand-600 text-white' : 'text-slate-400 hover:text-white'">All</button>
            <button @click="kindFilter = 'event'; currentPage = 1; load()"
                class="px-3 py-1.5 rounded-md text-xs font-medium transition-all active:scale-95"
                :class="kindFilter === 'event' ? 'bg-brand-600 text-white' : 'text-slate-400 hover:text-white'">Events</button>
            <button @click="kindFilter = 'decision'; severityFilter = ''; currentPage = 1; load()"
                class="px-3 py-1.5 rounded-md text-xs font-medium transition-all active:scale-95"
                :class="kindFilter === 'decision' ? 'bg-brand-600 text-white' : 'text-slate-400 hover:text-white'">Decisions</button>
        </div>

        <div class="flex bg-slate-800/60 border border-slate-700/50 rounded-lg p-1 gap-0.5" x-show="kindFilter !== 'decision'">
            <button @click="severityFilter = ''; currentPage = 1; load()"
                class="px-3 py-1.5 rounded-md text-xs font-medium transition-all active:scale-95"
                :class="severityFilter === '' ? 'bg-slate-700 text-white' : 'text-slate-400 hover:text-white'">Any severity</button>
            <button @click="severityFilter = 'warning'; kindFilter = 'event'; currentPage = 1; load()"
                class="px-3 py-1.5 rounded-md text-xs font-medium transition-all active:scale-95"
                :class="severityFilter === 'warning' ? 'bg-amber-500 text-white' : 'text-slate-400 hover:text-white'">Warning</button>
            <button @click="severityFilter = 'error'; kindFilter = 'event'; currentPage = 1; load()"
                class="px-3 py-1.5 rounded-md text-xs font-medium transition-all active:scale-95"
                :class="severityFilter === 'error' ? 'bg-red-600 text-white' : 'text-slate-400 hover:text-white'">Error</button>
            <button @click="severityFilter = 'critical'; kindFilter = 'event'; currentPage = 1; load()"
                class="px-3 py-1.5 rounded-md text-xs font-medium transition-all active:scale-95"
                :class="severityFilter === 'critical' ? 'bg-red-700 text-white' : 'text-slate-400 hover:text-white'">Critical</button>
        </div>

        <div class="ml-auto flex items-center gap-2">
            <span class="text-xs text-slate-500" x-text="totalEntries + ' entries'"></span>
            <button @click="load()" class="p-2 rounded-lg text-slate-400 hover:text-white hover:bg-slate-800 transition-colors">
                <svg class="w-4 h-4" :class="loading ? 'animate-spin' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
            </button>
        </div>
    </div>

    {{-- ── Timeline ───────────────────────────────────────────────── --}}
    <div class="stat-card overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="text-slate-400 text-xs uppercase border-b border-slate-700/60">
                <tr>
                    <th class="text-left py-3">Kind</th>
                    <th class="text-left py-3">Title</th>
                    <th class="text-left py-3">Source</th>
                    <th class="text-left py-3">Summary</th>
                    <th class="text-left py-3">When</th>
                </tr>
            </thead>
            <tbody>
                <template x-if="loading && !entries.length">
                    <template x-for="i in [1,2,3,4,5]" :key="i">
                        <tr class="border-b border-slate-800/60">
                            <td class="py-3"><div class="skeleton h-5 w-16 rounded-full"></div></td>
                            <td class="py-3"><div class="skeleton h-4 w-28"></div></td>
                            <td class="py-3"><div class="skeleton h-4 w-20"></div></td>
                            <td class="py-3"><div class="skeleton h-4 w-48"></div></td>
                            <td class="py-3"><div class="skeleton h-4 w-16"></div></td>
                        </tr>
                    </template>
                </template>
                <template x-if="!loading && !entries.length">
                    <tr><td colspan="5" class="py-8 text-center text-slate-500">No audit entries found.</td></tr>
                </template>
                <template x-for="entry in entries" :key="entry.id">
                    <template x-if="true">
                        <tbody>
                            <tr class="border-b border-slate-800/60 align-top hover:bg-slate-800/30 transition-colors cursor-pointer"
                                @click="expanded = expanded === entry.id ? null : entry.id">
                                <td class="py-3">
                                    <div class="flex items-center gap-2">
                                        <span class="badge" :class="kindBadge(entry)" x-text="entry.kind === 'decision' ? 'decision' : (entry.severity || 'info')"></span>
                                        <svg class="w-3 h-3 text-slate-500 flex-shrink-0 transition-transform duration-200"
                                             :class="expanded === entry.id ? 'rotate-180' : ''"
                                             fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
                                        </svg>
                                    </div>
                                </td>
                                <td class="py-3 text-slate-300" x-text="entry.title"></td>
                                <td class="py-3 text-slate-400 text-xs" x-text="entry.source || '—'"></td>
                                <td class="py-3 text-slate-400 max-w-sm truncate" x-text="entry.summary"></td>
                                <td class="py-3 text-slate-400 text-xs whitespace-nowrap" x-text="relativeTime(entry.occurred_at)"></td>
                            </tr>
                            <tr x-show="expanded === entry.id" class="bg-slate-900/60">
                                <td colspan="5" class="px-4 pb-4 pt-2">
                                    <div class="space-y-3">
                                        <div>
                                            <p class="text-xs text-slate-400 uppercase tracking-wide mb-1">Summary</p>
                                            <p class="text-sm text-slate-300 whitespace-pre-wrap" x-text="entry.summary"></p>
                                        </div>
                                        <div x-show="entry.payload && Object.keys(entry.payload).length > 0">
                                            <p class="text-xs text-slate-400 uppercase tracking-wide mb-1" x-text="entry.kind === 'decision' ? 'Decision record' : 'Payload'"></p>
                                            <div class="border border-slate-700/50 bg-slate-800/60 rounded-lg p-3">
                                                <pre class="text-xs text-slate-300 font-mono whitespace-pre-wrap overflow-x-auto" x-text="JSON.stringify(entry.payload, null, 2)"></pre>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </template>
                </template>
            </tbody>
        </table>

        {{-- Pagination --}}
        <div class="flex items-center justify-between mt-4 pt-4 border-t border-slate-800" x-show="totalPages > 1">
            <p class="text-xs text-slate-500" x-text="'Page ' + currentPage + ' of ' + totalPages + ' (' + totalEntries + ' entries)'"></p>
            <div class="flex gap-2">
                <button @click="changePage(currentPage - 1)" :disabled="currentPage <= 1"
                        class="px-3 py-1.5 text-xs border border-slate-700 text-slate-400 rounded-lg hover:border-slate-500 hover:text-white transition disabled:opacity-40">Prev</button>
                <button @click="changePage(currentPage + 1)" :disabled="currentPage >= totalPages"
                        class="px-3 py-1.5 text-xs border border-slate-700 text-slate-400 rounded-lg hover:border-slate-500 hover:text-white transition disabled:opacity-40">Next</button>
            </div>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
function auditApp() {
    return {
        ...dashboardState(),
        entries: [],
        kindFilter: '',
        severityFilter: '',
        currentPage: 1,
        totalPages: 1,
        totalEntries: 0,
        loading: false,
        expanded: null,

        async init() {
            const saved = JSON.parse(localStorage.getItem('filters_audit') ?? '{}');
            const validKinds = ['', 'event', 'decision'];
            const validSeverities = ['', 'warning', 'error', 'critical'];
            this.kindFilter = validKinds.includes(saved.kindFilter ?? '') ? (saved.kindFilter ?? '') : '';
            this.severityFilter = validSeverities.includes(saved.severityFilter ?? '') ? (saved.severityFilter ?? '') : '';
            await this.load();
            // Auto-refresh every 30 seconds
            setInterval(() => this.load(), 30000);
        },

        async load() {
            localStorage.setItem('filters_audit', JSON.stringify({
                kindFilter: this.kindFilter,
                severityFilter: this.severityFilter,
            }));
            this.loading = true;
            this.clearMessages();
            try {
                const params = new URLSearchParams({ page: this.currentPage });
                if (this.kindFilter) params.set('kind', this.kindFilter);
                if (this.severityFilter) params.set('severity', this.severityFilter);

                const r = await fetch('/dashboard/api/audit-timeline?' + params.toString(), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                if (!r.ok) throw new Error('HTTP ' + r.status);
                const d = this.applyMeta(await r.json());

                this.entries      = d.data ?? [];
                this.totalEntries = d.total ?? 0;
                this.totalPages   = d.last_page ?? 1;
                this.currentPage  = d.current_page ?? 1;

                updateTimestamp();
            } catch (error) {
                this.handleError(error);
            } finally {
                this.loading = false;
            }
        },

        changePage(page) {
            if (page < 1 || page > this.totalPages) return;
            this.currentPage = page;
            this.load();
        },

        kindBadge(entry) {
            if (entry.kind === 'decision') return 'bg-violet-500/20 text-violet-300';
            return this.statusBadge(entry.severity || 'info');
        },

        relativeTime,
    }
}
</script>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    if (!window.gsap) return;
    gsap.from('.stat-card', { opacity: 0, y: 18, duration: 0.45, stagger: 0.07, ease: 'power2.out', delay: 0.1, clearProps: 'all' });
});
</script>
@endpush
@endsection
