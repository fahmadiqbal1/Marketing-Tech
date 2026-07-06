@extends('layouts.app')
@section('title', 'Hiring')
@section('subtitle', 'Post jobs, share your careers page, and screen applicants')

@section('content')
<div x-data="hiringApp()" x-init="init()" x-cloak class="space-y-6">

    {{-- Careers link --}}
    @if ($careersUrl)
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 space-y-4">
        <div class="flex items-center justify-between flex-wrap gap-3">
            <div>
                <p class="text-sm font-semibold text-white">Your public careers page</p>
                <p class="text-xs text-slate-500">Share this link (e.g. on LinkedIn) — applicants apply here and flow into your pipeline.</p>
            </div>
            <div class="flex items-center gap-2">
                <a href="{{ $careersUrl }}" target="_blank" class="text-sm text-violet-400 hover:text-violet-300 break-all">{{ $careersUrl }}</a>
                <button @click="copy('{{ $careersUrl }}')" class="bg-slate-800 hover:bg-slate-700 text-slate-200 text-xs px-3 py-1.5 rounded-lg">Copy</button>
            </div>
        </div>

        {{-- Receive resumes by email (inbound webhook helper) --}}
        @php $inboundUrl = url('/api/webhook/inbound-email/' . ($business->slug ?? '')); @endphp
        <div class="border-t border-slate-800 pt-3">
            <button @click="showEmailHelp = !showEmailHelp" class="flex items-center gap-2 text-xs font-medium text-slate-300 hover:text-white">
                <span x-text="showEmailHelp ? '▾' : '▸'"></span> Receive resumes by email
            </button>
            <div x-show="showEmailHelp" x-cloak class="mt-3 text-xs text-slate-400 bg-slate-800/50 rounded-xl p-4 space-y-3">
                <p class="text-slate-300">Forward a mailbox like <span class="font-mono text-slate-200">careers@yourdomain.com</span> into the pipeline. Applicants email their résumé; it appears here, AI-screened, and the top 5 are digested to you daily.</p>
                <div>
                    <p class="text-slate-500 uppercase tracking-wider text-[10px] mb-1">Your inbound webhook URL</p>
                    <div class="flex items-center gap-2">
                        <code class="flex-1 break-all bg-slate-950 border border-slate-700 rounded-lg px-3 py-2 text-slate-200 font-mono">{{ $inboundUrl }}</code>
                        <button @click="copy('{{ $inboundUrl }}')" class="bg-slate-800 hover:bg-slate-700 text-slate-200 px-3 py-2 rounded-lg">Copy</button>
                    </div>
                </div>
                <ol class="list-decimal list-inside space-y-1 text-slate-400">
                    <li>Create or choose a mailbox such as <span class="font-mono text-slate-300">careers@yourdomain.com</span>.</li>
                    <li>In your email provider set up an inbound route pointing at the URL above — Mailgun Routes, Postmark inbound, or SendGrid Inbound Parse. <span class="text-slate-500">(A provider inbound-email service is required — plain forwarding alone won't reach the webhook.)</span></li>
                    <li>Résumés then auto-appear in the pipeline, AI-screened; the top 5 per role are digested to you daily.</li>
                </ol>
            </div>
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
                <div class="flex items-center justify-between">
                    <label class="text-xs text-slate-500">Job description *</label>
                    <button type="button" @click="generateDescription()" :disabled="!form.title.trim() || generatingDescription"
                            class="shrink-0 bg-slate-800 hover:bg-slate-700 disabled:opacity-40 disabled:cursor-not-allowed text-violet-300 text-xs font-medium px-3 py-1.5 rounded-lg flex items-center gap-1.5">
                        <span x-show="!generatingDescription">✨ Generate with AI</span>
                        <span x-show="generatingDescription" x-cloak class="flex items-center gap-1.5"><span class="inline-block animate-spin">↻</span> Generating…</span>
                    </button>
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
                    <div class="bg-slate-800/50 rounded-lg px-3 py-2">
                        <div class="flex items-center justify-between gap-2">
                            <div>
                                <p class="text-sm text-white" x-text="j.title"></p>
                                <p class="text-xs text-slate-500"><span x-text="j.location"></span> · <span x-text="j.applicants + ' applicant(s)'"></span> · <span x-text="j.status"></span></p>
                            </div>
                            <div class="flex items-center gap-3">
                                <button @click="togglePromote(j.id)" class="text-xs text-violet-400 hover:text-violet-300">Promote</button>
                                <button x-show="j.status === 'active'" @click="setStatus(j, 'closed')" class="text-xs text-slate-400 hover:text-red-400">Close</button>
                            </div>
                        </div>

                        {{-- Promote popover — creates draft recruitment posts for approval --}}
                        <div x-show="promoteOpen === j.id" x-cloak class="mt-3 border-t border-slate-700 pt-3 space-y-2">
                            <p class="text-xs text-slate-400">Create draft recruitment posts — they go to your content calendar for approval before publishing.</p>
                            <label class="flex items-center gap-2 text-xs text-slate-300"><input type="checkbox" x-model="promoteForm.linkedin" class="rounded bg-slate-700 border-slate-600 text-violet-500"> LinkedIn</label>
                            <label class="flex items-center gap-2 text-xs text-slate-300"><input type="checkbox" x-model="promoteForm.facebook" class="rounded bg-slate-700 border-slate-600 text-violet-500"> Facebook</label>
                            <input x-model="promoteForm.note" placeholder="Optional note (e.g. urgent, remote-friendly)" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-1.5 text-xs text-white">
                            <div x-show="promoteMsg" class="text-xs text-orange-400" x-text="promoteMsg" x-cloak></div>
                            <div class="flex gap-2">
                                <button @click="promote(j)" :disabled="promoting" class="bg-violet-600 hover:bg-violet-500 disabled:opacity-50 text-white text-xs font-medium px-3 py-1.5 rounded-lg">Create drafts</button>
                                <button @click="promoteOpen = null" class="text-xs text-slate-400 hover:text-slate-200 px-2">Cancel</button>
                            </div>
                        </div>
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
        showEmailHelp: false,
        generatingDescription: false,
        promoteOpen: null, promoting: false, promoteMsg: '',
        promoteForm: { linkedin: true, facebook: true, note: '' },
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
        async generateDescription() {
            if (!this.form.title.trim() || this.generatingDescription) return;
            this.generatingDescription = true;
            try {
                const r = await apiPost('/dashboard/api/job-postings/generate-description', {
                    title: this.form.title,
                    department: this.form.department,
                    location: this.form.location,
                    employment_type: this.form.employment_type,
                });
                this.form.description = r.description || '';
                showToast('Draft description generated — review and edit before posting.', 'success');
            } catch (e) {
                showToast('Could not generate a description: ' + (e.message || 'unknown error'), 'error');
            } finally {
                this.generatingDescription = false;
            }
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
        togglePromote(id) {
            this.promoteOpen = this.promoteOpen === id ? null : id;
            this.promoteMsg = '';
            this.promoteForm = { linkedin: true, facebook: true, note: '' };
        },
        async promote(job) {
            const platforms = [];
            if (this.promoteForm.linkedin) platforms.push('linkedin');
            if (this.promoteForm.facebook) platforms.push('facebook');
            if (!platforms.length) { this.promoteMsg = 'Pick at least one platform.'; return; }
            this.promoting = true; this.promoteMsg = '';
            try {
                await apiPost('/dashboard/api/job-postings/' + job.id + '/promote', { platforms, note: this.promoteForm.note });
                this.ok = true; this.msg = 'Promotion drafts created — approve them in your content calendar.';
                this.promoteOpen = null;
            } catch (e) { this.promoteMsg = 'Could not create the promotion.'; }
            finally { this.promoting = false; }
        },
        copy(t) { navigator.clipboard?.writeText(t); },
    };
}
</script>
@endsection
