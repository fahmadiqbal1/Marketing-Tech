@extends('layouts.app')
@section('title', 'Hiring')
@section('subtitle', 'Post jobs, share your careers page, and screen applicants')

@section('content')
<div x-data="hiringApp()" x-init="init()" x-cloak class="space-y-6">

    {{-- Careers link --}}
    @if ($careersUrl)
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 flex items-center justify-between flex-wrap gap-3">
        <div>
            <p class="text-sm font-semibold text-white">Your public careers page</p>
            <p class="text-xs text-slate-500">Share this link (e.g. on LinkedIn) — applicants apply here and flow into your pipeline.</p>
        </div>
        <div class="flex items-center gap-2">
            <a href="{{ $careersUrl }}" target="_blank" class="text-sm text-violet-400 hover:text-violet-300 break-all">{{ $careersUrl }}</a>
            <button @click="copy('{{ $careersUrl }}')" class="bg-slate-800 hover:bg-slate-700 text-slate-200 text-xs px-3 py-1.5 rounded-lg">Copy</button>
        </div>
    </div>
    @endif

    <div class="grid lg:grid-cols-2 gap-6">
        {{-- Create job --}}
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6">
            <h2 class="text-sm font-semibold text-white mb-4">Post a job</h2>
            <div x-show="msg" :class="ok ? 'text-emerald-400' : 'text-orange-400'" class="text-sm mb-3" x-text="msg" x-cloak></div>
            <div class="space-y-3">
                <input x-model="form.title" placeholder="Job title *" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                <div class="grid grid-cols-2 gap-3">
                    <input x-model="form.department" placeholder="Department" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                    <input x-model="form.location" placeholder="Location" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <select x-model="form.employment_type" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                        <option value="full_time">Full-time</option><option value="part_time">Part-time</option>
                        <option value="contract">Contract</option><option value="internship">Internship</option>
                    </select>
                    <select x-model="form.level" class="bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                        <option value="junior">Junior</option><option value="mid">Mid</option>
                        <option value="senior">Senior</option><option value="lead">Lead</option><option value="exec">Exec</option>
                    </select>
                </div>
                <textarea x-model="form.description" rows="4" placeholder="Job description *" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white"></textarea>
                <textarea x-model="form.requirements" rows="2" placeholder="Requirements (one per line)" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white"></textarea>
                <input x-model="form.salary_range" placeholder="Salary range (optional)" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                <button @click="createJob()" :disabled="saving" class="bg-violet-600 hover:bg-violet-500 disabled:opacity-50 text-white text-sm font-medium px-4 py-2 rounded-lg">
                    <span x-show="!saving">Post job</span><span x-show="saving" x-cloak>Posting…</span>
                </button>
            </div>
        </div>

        {{-- Open jobs --}}
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6">
            <h2 class="text-sm font-semibold text-white mb-4">Open positions</h2>
            <template x-if="jobs.length === 0"><p class="text-sm text-slate-500">No jobs yet. Post one to start receiving applicants.</p></template>
            <div class="space-y-2">
                <template x-for="j in jobs" :key="j.id">
                    <div class="flex items-center justify-between bg-slate-800/50 rounded-lg px-3 py-2">
                        <div>
                            <p class="text-sm text-white" x-text="j.title"></p>
                            <p class="text-xs text-slate-500"><span x-text="j.location"></span> · <span x-text="j.applicants + ' applicant(s)'"></span> · <span x-text="j.status"></span></p>
                        </div>
                        <button x-show="j.status === 'active'" @click="setStatus(j, 'closed')" class="text-xs text-slate-400 hover:text-red-400">Close</button>
                    </div>
                </template>
            </div>
        </div>
    </div>

    {{-- Pipeline summary --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6">
        <div class="flex items-center justify-between mb-4">
            <h2 class="text-sm font-semibold text-white">Applicant pipeline</h2>
            <a href="/dashboard/candidates" class="text-xs text-violet-400 hover:text-violet-300">Open full board →</a>
        </div>
        <div class="grid grid-cols-3 sm:grid-cols-6 gap-3">
            <template x-for="stage in stages" :key="stage">
                <div class="bg-slate-800/50 rounded-lg p-3 text-center">
                    <p class="text-2xl font-bold text-white" x-text="counts[stage] || 0"></p>
                    <p class="text-xs text-slate-500 capitalize" x-text="stage"></p>
                </div>
            </template>
        </div>
    </div>
</div>
@endsection

@section('scripts')
<script>
function hiringApp() {
    return {
        jobs: [], counts: {}, saving: false, msg: '', ok: false,
        stages: ['applied', 'screening', 'interview', 'offer', 'hired', 'rejected'],
        form: { title: '', department: '', location: '', employment_type: 'full_time', level: 'mid', description: '', requirements: '', salary_range: '' },
        async init() { await this.loadJobs(); await this.loadPipeline(); },
        async loadJobs() {
            try { const d = await apiGet('/dashboard/api/job-postings'); this.jobs = d.jobs || []; } catch (e) {}
        },
        async loadPipeline() {
            try {
                const d = await apiGet('/dashboard/api/candidates');
                const rows = d.data || d.candidates || [];
                const c = {};
                rows.forEach(r => { const s = r.pipeline_stage || 'applied'; c[s] = (c[s] || 0) + 1; });
                this.counts = c;
            } catch (e) {}
        },
        async createJob() {
            if (!this.form.title || !this.form.description) { this.ok = false; this.msg = 'Title and description are required.'; return; }
            this.saving = true; this.msg = '';
            try {
                await apiPost('/dashboard/api/job-postings', this.form);
                this.ok = true; this.msg = 'Job posted — it is now live on your careers page.';
                this.form.title = ''; this.form.description = ''; this.form.requirements = '';
                await this.loadJobs();
            } catch (e) { this.ok = false; this.msg = 'Could not post the job.'; }
            finally { this.saving = false; }
        },
        async setStatus(job, status) {
            try {
                await fetch('/dashboard/api/job-postings/' + job.id, {
                    method: 'PATCH',
                    headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
                    body: JSON.stringify({ status }),
                });
                await this.loadJobs();
            } catch (e) {}
        },
        copy(t) { navigator.clipboard?.writeText(t); },
    };
}
</script>
@endsection
