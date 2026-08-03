@extends('layouts.app')
@section('title', 'Weekly review')
@section('subtitle', 'What shipped, what failed, what it cost, and what to do next')

@section('content')
<div x-data="reviewsApp()" x-init="init()" x-cloak class="space-y-5">

    <div x-show="error" class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-200" x-text="error"></div>
    <div x-show="notice" class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200" x-text="notice"></div>

    <div class="flex items-center gap-3">
        <button x-show="data.can_generate" @click="generate()"
                class="px-3 py-1.5 rounded-lg bg-brand-600 text-xs font-medium text-white hover:bg-brand-500">
            Regenerate last week
        </button>
        <button @click="load()" class="px-3 py-1.5 rounded-lg bg-slate-800 border border-slate-700 text-xs text-slate-300 hover:text-white">Refresh</button>
    </div>

    <div x-show="!loading && (data.reviews?.length ?? 0) === 0"
         class="rounded-xl border border-slate-700/50 bg-slate-900/60 px-4 py-6 text-center">
        <p class="text-sm text-slate-300 font-medium">No reviews yet.</p>
        <p class="text-xs text-slate-500 mt-1">One is generated automatically each Monday at 07:00 for the week just ended.</p>
    </div>

    <template x-for="r in (data.reviews ?? [])" :key="r.id">
        <section class="rounded-xl border bg-slate-900/60"
                 :class="r.is_portfolio ? 'border-violet-500/40' : 'border-slate-700/50'">

            <header class="px-4 py-3 border-b border-slate-800 flex flex-wrap items-center gap-2">
                <span x-show="r.is_portfolio" class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase bg-violet-500/20 text-violet-300">portfolio</span>
                <span x-show="!r.is_portfolio" class="text-sm text-violet-300 font-medium" x-text="r.client"></span>
                <span class="text-xs text-slate-500" x-text="r.period"></span>
                <span class="px-2 py-0.5 rounded text-[10px] font-semibold uppercase"
                      :class="r.status === 'final' ? 'bg-emerald-500/20 text-emerald-400' : 'bg-slate-700/60 text-slate-400'"
                      x-text="r.status"></span>
            </header>

            <div class="px-4 py-3 space-y-4">
                <p class="text-sm text-white font-medium" x-text="r.headline"></p>

                {{-- Numbers --}}
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                    <template x-for="m in metrics(r)" :key="m.label">
                        <div class="rounded-lg bg-slate-800/50 px-3 py-2">
                            <p class="text-[10px] text-slate-500 uppercase tracking-wide" x-text="m.label"></p>
                            <p class="text-lg font-bold" :class="m.tone" x-text="m.value"></p>
                        </div>
                    </template>
                </div>

                {{-- Recommendations --}}
                <div x-show="r.recommendations?.length">
                    <p class="text-xs font-semibold text-slate-300 mb-2">Recommended next actions</p>
                    <ul class="space-y-1.5">
                        <template x-for="(rec, i) in r.recommendations" :key="i">
                            <li class="flex items-start gap-2 text-sm">
                                <span class="mt-1.5 w-1.5 h-1.5 rounded-full flex-none"
                                      :class="rec.severity === 'error' ? 'bg-red-400' : rec.severity === 'warning' ? 'bg-amber-400' : 'bg-slate-500'"></span>
                                <span>
                                    <span class="text-slate-200" x-text="rec.action"></span>
                                    <span class="block text-[11px] text-slate-500" x-text="rec.why"></span>
                                </span>
                            </li>
                        </template>
                    </ul>
                </div>

                {{-- Operator annotation --}}
                <div class="border-t border-slate-800 pt-3">
                    <label class="text-xs font-semibold text-slate-300">Your notes</label>
                    <p class="text-[11px] text-slate-500 mb-1.5">The strategic judgment the numbers cannot supply. Saved with the review.</p>
                    <textarea x-model="r.operator_notes" rows="3"
                              class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white"
                              placeholder="What actually happened, and what you decided to do about it."></textarea>
                    <div class="flex items-center gap-2 mt-2">
                        <button @click="save(r, null)"
                                class="px-3 py-1.5 rounded-lg bg-slate-800 border border-slate-700 text-xs text-slate-300 hover:text-white">Save notes</button>
                        <button x-show="r.status !== 'final'" @click="save(r, 'final')"
                                class="px-3 py-1.5 rounded-lg bg-emerald-600 text-xs font-medium text-white hover:bg-emerald-500">Sign off</button>
                        <span x-show="r.status === 'final'" class="text-[11px] text-emerald-400">Signed off — regeneration will not overwrite it.</span>
                    </div>
                </div>
            </div>
        </section>
    </template>
</div>

<script>
function reviewsApp() {
    return {
        data: {},
        loading: false,
        error: '',
        notice: '',

        init() { this.load(); },

        metrics(r) {
            const d = r.data ?? {};
            if (r.is_portfolio) {
                return [
                    { label: 'Clients',   value: d.clients ?? 0,                       tone: 'text-white' },
                    { label: 'Published', value: d.published ?? 0,                     tone: 'text-white' },
                    { label: 'AI cost',   value: '$' + (d.ai_spend_usd ?? 0).toFixed(2), tone: 'text-slate-300' },
                    { label: 'Waiting',   value: d.awaiting_decision ?? 0,             tone: (d.awaiting_decision ?? 0) > 0 ? 'text-amber-400' : 'text-slate-500' },
                ];
            }
            const shipped = d.shipped ?? {}, failed = d.failed ?? {}, effort = d.effort ?? {};
            const change  = shipped.change ?? 0;
            return [
                { label: 'Published', value: (shipped.published ?? 0) + (change ? (change > 0 ? ' (+' + change + ')' : ' (' + change + ')') : ''),
                  tone: (shipped.published ?? 0) === 0 ? 'text-amber-400' : 'text-white' },
                { label: 'Failed',    value: (failed.posts ?? 0) + (failed.workflows ?? 0),
                  tone: ((failed.posts ?? 0) + (failed.workflows ?? 0)) > 0 ? 'text-red-400' : 'text-slate-500' },
                { label: 'AI cost',   value: '$' + (effort.ai_spend_usd ?? 0).toFixed(2), tone: 'text-slate-300' },
                { label: 'Waiting',   value: (d.awaiting_decision?.content ?? 0) + (d.awaiting_decision?.campaigns ?? 0),
                  tone: 'text-slate-300' },
            ];
        },

        async load() {
            this.loading = true; this.error = '';
            try {
                const res = await fetch('/dashboard/api/reviews', { headers: { 'Accept': 'application/json' } });
                if (!res.ok) throw new Error('Request failed (' + res.status + ')');
                this.data = await res.json();
            } catch (e) {
                this.error = 'Could not load reviews: ' + e.message;
            } finally { this.loading = false; }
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

        async save(r, status) {
            try {
                const res = await this.post('/dashboard/api/reviews/' + r.id + '/annotate',
                    { operator_notes: r.operator_notes ?? '', status });
                r.status = res.status;
                this.notice = status === 'final' ? 'Signed off.' : 'Notes saved.';
            } catch (e) { this.error = e.message; }
        },

        async generate() {
            try {
                await this.post('/dashboard/api/reviews/generate');
                this.notice = 'Regenerating — refresh in a moment.';
            } catch (e) { this.error = e.message; }
        },
    };
}
</script>
@endsection
