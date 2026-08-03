@extends('layouts.app')
@section('title', 'Campaign Intelligence')
@section('subtitle', 'AI jobs, outputs, and best-performing content for this campaign')

@section('content')
<div x-data="campaignDetailApp('{{ $campaignId }}')" x-init="init()" x-cloak class="space-y-6">

    <div x-show="error" class="rounded-xl border border-red-500/30 bg-red-500/10 px-4 py-3 text-sm text-red-200" x-text="error"></div>

    {{-- Back link --}}
    <a href="/dashboard/campaigns" class="inline-flex items-center gap-1 text-sm text-slate-400 hover:text-white transition">
        ← Back to Campaigns
    </a>

    {{-- Campaign header --}}
    <div class="stat-card" x-show="campaign.id">
        <div class="flex items-start justify-between gap-4 flex-wrap">
            <div>
                <h2 class="text-xl font-semibold text-white" x-text="campaign.name"></h2>
                <p class="text-xs text-slate-500 mt-1" x-show="campaign.brief"><span class="text-slate-600">Brief:</span> <span x-text="campaign.brief"></span></p>
            </div>
            <span class="badge text-xs" :class="[statusBadge(campaign.status), campaign.status === 'generating' ? 'animate-pulse' : '']"
                  x-text="campaign.status === 'review' ? 'Awaiting review' : campaign.status"></span>
        </div>

        {{-- Generating --}}
        <div x-show="campaign.status === 'generating'" class="mt-4 rounded-xl border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-sm text-amber-200 flex items-center gap-2">
            <svg class="animate-spin w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
            </svg>
            Generating your campaign concept — this can take up to a minute. Refresh shortly.
        </div>

        {{-- Accepted --}}
        <div x-show="campaign.status === 'active'" class="mt-4 rounded-xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm text-emerald-200 flex items-center justify-between flex-wrap gap-2">
            <span>Accepted — drafts created, review them in Social → Calendar.</span>
            <a href="/dashboard/social" class="text-emerald-300 hover:text-white underline underline-offset-2">Go to Calendar →</a>
        </div>

        {{-- Denied / archived --}}
        <div x-show="campaign.status === 'archived'" class="mt-4 rounded-xl border border-slate-600/40 bg-slate-800/60 px-4 py-3 text-sm text-slate-400">
            Archived<span x-show="campaign.concept && campaign.concept.denied && campaign.concept.denied.reason"> — <span x-text="campaign.concept?.denied?.reason"></span></span>.
        </div>
    </div>

    {{-- AI-generated concept --}}
    <div class="stat-card space-y-5" x-show="campaign.concept && campaign.concept.objective">
        <p class="text-sm font-semibold text-white">Campaign Concept</p>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <div class="bg-slate-900/60 rounded-xl p-3">
                <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Objective</p>
                <p class="text-sm text-slate-200" x-text="campaign.concept?.objective"></p>
            </div>
            <div class="bg-slate-900/60 rounded-xl p-3">
                <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">KPI &amp; Kill Rule</p>
                <p class="text-sm text-slate-200" x-text="campaign.concept?.kpi"></p>
            </div>
            <div class="bg-slate-900/60 rounded-xl p-3">
                <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Audience</p>
                <p class="text-sm text-slate-200" x-text="campaign.concept?.audience"></p>
            </div>
        </div>

        <div>
            <p class="text-xs text-slate-500 uppercase tracking-wider mb-2">Channels</p>
            <div class="flex flex-wrap gap-2">
                <template x-for="ch in (campaign.concept?.channels ?? [])" :key="ch">
                    <span class="text-xs bg-violet-500/15 text-violet-300 border border-violet-500/30 px-2.5 py-1 rounded-full capitalize" x-text="ch"></span>
                </template>
            </div>
        </div>

        <div>
            <p class="text-xs text-slate-500 uppercase tracking-wider mb-2">Key Messages</p>
            <ul class="space-y-1.5">
                <template x-for="(msg, idx) in (campaign.concept?.key_messages ?? [])" :key="idx">
                    <li class="text-sm text-slate-300 flex gap-2"><span class="text-violet-400">·</span><span x-text="msg"></span></li>
                </template>
            </ul>
        </div>

        <div>
            <p class="text-xs text-slate-500 uppercase tracking-wider mb-2">Sample Posts</p>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <template x-for="(post, idx) in (campaign.concept?.sample_posts ?? [])" :key="idx">
                    <div class="rounded-xl bg-slate-900/60 border border-slate-700/60 p-3 flex flex-col gap-2">
                        <div class="flex items-center gap-2">
                            <span x-text="{ tiktok:'🎵', instagram:'📸', facebook:'👍', twitter:'🐦', linkedin:'💼' }[post.platform] ?? '📱'"></span>
                            <span class="text-xs font-medium text-slate-300 capitalize" x-text="post.platform"></span>
                        </div>
                        <p class="text-sm text-slate-200 whitespace-pre-wrap leading-relaxed" x-text="post.content"></p>
                        <div class="flex flex-wrap gap-1 mt-auto pt-1">
                            <template x-for="tag in (post.hashtags ?? [])" :key="tag">
                                <span class="text-xs text-slate-500" x-text="'#' + tag"></span>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <div class="bg-slate-900/60 rounded-xl p-3">
                <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Suggested Schedule</p>
                <p class="text-sm text-slate-300" x-text="campaign.concept?.schedule_suggestion"></p>
            </div>
            <div class="bg-slate-900/60 rounded-xl p-3">
                <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Rationale</p>
                <p class="text-sm text-slate-300" x-text="campaign.concept?.rationale"></p>
            </div>
        </div>

        {{-- ── The strategic contract the concept above is derived from.
             Only rendered for campaigns that actually have a typed brief;
             pre-brief campaigns show the legacy concept alone. ── --}}
        <div x-show="campaign.brief_data && campaign.brief_data.objective" class="border-t border-slate-800 pt-4 space-y-3">
            <div class="flex items-center gap-2">
                <p class="text-xs font-semibold text-white uppercase tracking-wider">Campaign brief</p>
                <span class="px-1.5 py-0.5 rounded text-[10px] bg-slate-700/60 text-slate-400"
                      x-text="'v' + (campaign.brief_data?.schema_version ?? '?')"></span>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                <div class="bg-slate-900/60 rounded-xl p-3">
                    <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Measurable target</p>
                    <p class="text-sm text-slate-200" x-text="campaign.brief_data?.objective?.target || '—'"></p>
                    <p class="text-[11px] text-slate-500 mt-1"
                       x-text="'Objective type: ' + (campaign.brief_data?.objective?.type || 'unset')"></p>
                </div>
                <div class="bg-slate-900/60 rounded-xl p-3">
                    <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Measured from</p>
                    <p class="text-sm text-slate-200" x-text="campaign.brief_data?.measurement?.source_of_truth || '—'"></p>
                    <p class="text-[11px] text-slate-500 mt-1"
                       x-text="'Check-in: ' + (campaign.brief_data?.measurement?.check_in || 'unset')"></p>
                </div>
                <div class="bg-slate-900/60 rounded-xl p-3">
                    <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Funnel stage</p>
                    <p class="text-sm text-slate-200" x-text="campaign.brief_data?.plan?.funnel_stage || '—'"></p>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div class="bg-slate-900/60 rounded-xl p-3">
                    <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Audience insight</p>
                    <p class="text-sm text-slate-300" x-text="campaign.brief_data?.audience?.insight || '—'"></p>
                </div>
                <div class="bg-slate-900/60 rounded-xl p-3">
                    <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Creative hypothesis</p>
                    <p class="text-sm text-slate-300" x-text="campaign.brief_data?.deliverables?.creative_hypothesis || '—'"></p>
                </div>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div class="bg-slate-900/60 rounded-xl p-3" x-show="(campaign.brief_data?.offer?.proof ?? []).length">
                    <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Proof</p>
                    <ul class="space-y-1">
                        <template x-for="(p, i) in (campaign.brief_data?.offer?.proof ?? [])" :key="i">
                            <li class="text-sm text-slate-300" x-text="'• ' + p"></li>
                        </template>
                    </ul>
                </div>
                <div class="bg-slate-900/60 rounded-xl p-3" x-show="(campaign.brief_data?.commercials?.stop_conditions ?? []).length">
                    <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Stop conditions</p>
                    <ul class="space-y-1">
                        <template x-for="(s, i) in (campaign.brief_data?.commercials?.stop_conditions ?? [])" :key="i">
                            <li class="text-sm text-amber-300/90" x-text="'• ' + s"></li>
                        </template>
                    </ul>
                </div>
            </div>

            <div class="bg-slate-900/60 rounded-xl p-3" x-show="(campaign.brief_data?.offer?.constraints ?? []).length">
                <p class="text-xs text-slate-500 uppercase tracking-wider mb-1">Must not claim</p>
                <ul class="space-y-1">
                    <template x-for="(c, i) in (campaign.brief_data?.offer?.constraints ?? [])" :key="i">
                        <li class="text-sm text-red-300/90" x-text="'• ' + c"></li>
                    </template>
                </ul>
            </div>
        </div>

        {{-- Revision history --}}
        <div x-show="(campaign.concept?.revisions ?? []).length" x-data="{ open: false }">
            <button @click="open = !open" class="text-xs text-slate-500 hover:text-slate-300 transition flex items-center gap-1">
                <span x-text="open ? '▾' : '▸'"></span>
                <span x-text="(campaign.concept?.revisions ?? []).length + ' revision(s)'"></span>
            </button>
            <div x-show="open" class="mt-2 space-y-2">
                <template x-for="(rev, idx) in (campaign.concept?.revisions ?? [])" :key="idx">
                    <div class="bg-slate-900/60 rounded-lg px-3 py-2 border border-slate-800">
                        <p class="text-xs text-slate-500 mb-1" x-text="relativeTime(rev.at)"></p>
                        <p class="text-sm text-slate-300" x-text="rev.comments"></p>
                    </div>
                </template>
            </div>
        </div>

        {{-- Action bar --}}
        <div x-show="campaign.status === 'review'" class="border-t border-slate-800 pt-4">
            <div class="flex flex-wrap gap-2">
                <button @click="acceptCampaign()" :disabled="acting"
                        class="text-sm font-medium text-emerald-400 hover:text-white bg-emerald-500/20 hover:bg-emerald-500 border border-emerald-500/30 hover:border-emerald-500 transition-all px-4 py-2 rounded-lg disabled:opacity-50">
                    Accept
                </button>
                <button @click="improving = !improving" :disabled="acting"
                        class="text-sm font-medium text-violet-400 hover:text-white bg-violet-500/20 hover:bg-violet-500 border border-violet-500/30 hover:border-violet-500 transition-all px-4 py-2 rounded-lg disabled:opacity-50">
                    Improve
                </button>
                <button @click="denyCampaign()" :disabled="acting"
                        class="text-sm font-medium text-red-400 hover:text-white bg-red-500/20 hover:bg-red-500 border border-red-500/30 hover:border-red-500 transition-all px-4 py-2 rounded-lg disabled:opacity-50">
                    Deny
                </button>
            </div>
            <div x-show="improving" x-cloak class="mt-3 space-y-2">
                <textarea x-model="improveComments" rows="3" placeholder="What should change? Be specific — every point you raise will be addressed in the next draft."
                          class="form-input w-full resize-none"></textarea>
                <div class="flex gap-2">
                    <button @click="submitImprove()" :disabled="acting || !improveComments.trim()"
                            class="btn-primary text-sm px-4 py-1.5 disabled:opacity-50">Send feedback &amp; regenerate</button>
                    <button @click="improving = false" class="text-sm px-4 py-1.5 rounded-lg bg-slate-700 text-slate-300 hover:bg-slate-600 transition-colors">Cancel</button>
                </div>
            </div>
        </div>
    </div>

    {{-- Linked Content Calendar (drafts created on Accept) --}}
    <div class="stat-card" x-show="calendarEntries.length > 0">
        <p class="text-sm font-semibold text-white mb-3">Linked Content Calendar</p>
        <div class="space-y-2">
            <template x-for="entry in calendarEntries" :key="entry.id">
                <div class="flex items-center gap-3 bg-slate-900/60 rounded-lg px-3 py-2 text-sm">
                    <span x-text="{ tiktok:'🎵', instagram:'📸', facebook:'👍', twitter:'🐦', linkedin:'💼' }[entry.platform] ?? '📱'"></span>
                    <span class="text-slate-300 flex-1 truncate" x-text="entry.title"></span>
                    <span class="text-xs text-slate-500 capitalize" x-text="entry.moderation_status"></span>
                </div>
            </template>
        </div>
    </div>

    {{-- Campaign context summary --}}
    <div class="stat-card" x-show="context">
        <p class="text-xs font-semibold text-slate-500 uppercase mb-2">AI Context Summary</p>
        <pre class="text-xs text-slate-300 whitespace-pre-wrap font-mono leading-relaxed bg-slate-900/60 rounded-lg p-4 overflow-x-auto max-h-64" x-text="context"></pre>
    </div>

    {{-- Agent Jobs --}}
    <div class="stat-card">
        <p class="text-sm font-semibold text-white mb-4">Agent Jobs in Campaign</p>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-slate-500 text-xs uppercase border-b border-slate-800">
                    <tr>
                        <th class="pb-2 text-left pr-3">Agent</th>
                        <th class="pb-2 text-left pr-3">Instruction</th>
                        <th class="pb-2 text-left pr-3">Status</th>
                        <th class="pb-2 text-left pr-3">Steps</th>
                        <th class="pb-2 text-left pr-3">Tokens</th>
                        <th class="pb-2 text-left pr-3">Actions</th>
                        <th class="pb-2 text-left">When</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="job in jobs" :key="job.id">
                        <tr class="border-b border-slate-800/40">
                            <td class="py-2 pr-3"><span class="badge bg-slate-700/60 text-slate-300 border border-slate-700 capitalize" x-text="job.agent_type"></span></td>
                            <td class="py-2 pr-3 text-slate-400 text-xs max-w-xs truncate" x-text="job.instruction"></td>
                            <td class="py-2 pr-3">
                                <span class="badge text-xs"
                                      :class="{
                                          'bg-emerald-500/20 text-emerald-400 border border-emerald-500/30': job.status === 'completed',
                                          'bg-red-500/20 text-red-400 border border-red-500/30': job.status === 'failed',
                                          'bg-blue-500/20 text-blue-400 border border-blue-500/30': job.status === 'running',
                                          'bg-yellow-500/20 text-yellow-400 border border-yellow-500/30': job.status === 'pending',
                                      }" x-text="job.status"></span>
                            </td>
                            <td class="py-2 pr-3 text-slate-500 text-xs" x-text="job.steps_taken ?? 0"></td>
                            <td class="py-2 pr-3 text-slate-500 text-xs" x-text="job.total_tokens ? job.total_tokens + ' tok' : '—'"></td>
                            <td class="py-2 pr-3 text-xs">
                                <template x-if="job.status === 'failed'">
                                    <button @click="retryJob(job.id)" class="text-brand-400 hover:text-brand-300 transition">Retry</button>
                                </template>
                            </td>
                            <td class="py-2 text-slate-600 text-xs" x-text="relativeTime(job.created_at)"></td>
                        </tr>
                    </template>
                    <tr x-show="!jobs.length">
                        <td colspan="7" class="py-8 text-center text-slate-500 text-sm">No jobs found for this campaign.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    {{-- Best Performing Assets --}}
    <div class="stat-card" x-show="bestAssets.length > 0">
        <p class="text-sm font-semibold text-white mb-4">Best Performing Assets</p>
        <div class="space-y-3">
            <template x-for="(asset, idx) in bestAssets" :key="idx">
                <div class="rounded-xl bg-slate-900/60 border border-slate-700/60 px-4 py-3">
                    <div class="flex items-center gap-2 mb-2">
                        <span class="badge bg-amber-500/20 text-amber-400 border border-amber-500/30 text-xs capitalize" x-text="asset.type"></span>
                        <span class="text-xs text-slate-600" x-text="relativeTime(asset.created_at)"></span>
                    </div>
                    <p class="text-xs text-slate-300 font-mono leading-relaxed" x-text="asset.content ? asset.content.substring(0, 300) + (asset.content.length > 300 ? '…' : '') : '—'"></p>
                </div>
            </template>
        </div>
    </div>

    {{-- Generated Outputs --}}
    <div class="stat-card" x-show="outputs.length > 0">
        <p class="text-sm font-semibold text-white mb-4">Generated Outputs</p>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="text-slate-500 text-xs uppercase border-b border-slate-800">
                    <tr>
                        <th class="pb-2 text-left pr-3">Type</th>
                        <th class="pb-2 text-left pr-3">Version</th>
                        <th class="pb-2 text-left pr-3">Winner</th>
                        <th class="pb-2 text-left pr-3">Preview</th>
                        <th class="pb-2 text-left">When</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="output in outputs" :key="output.id">
                        <tr class="border-b border-slate-800/40">
                            <td class="py-2 pr-3"><span class="badge bg-slate-700/60 text-slate-300 border border-slate-700 capitalize" x-text="output.type"></span></td>
                            <td class="py-2 pr-3 text-slate-500 text-xs" x-text="'v' + (output.version ?? 1)"></td>
                            <td class="py-2 pr-3 text-xs">
                                <span x-show="output.is_winner" class="text-amber-400">★</span>
                                <span x-show="!output.is_winner" class="text-slate-700">—</span>
                            </td>
                            <td class="py-2 pr-3 text-slate-400 text-xs max-w-xs truncate" x-text="(output.content || '').substring(0, 80)"></td>
                            <td class="py-2 text-slate-600 text-xs" x-text="relativeTime(output.created_at)"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

</div>
@endsection

@section('scripts')
<script>
function campaignDetailApp(campaignId) {
    return {
        campaignId,
        campaign: {},
        jobs: [],
        outputs: [],
        bestAssets: [],
        calendarEntries: [],
        context: '',
        error: '',
        improving: false,
        improveComments: '',
        acting: false,
        refreshTimer: null,

        async init() {
            await this.load();
            // Campaign is mid-generation — poll until the concept lands (or it fails back to draft).
            this.refreshTimer = setInterval(() => {
                if (this.campaign.status === 'generating') this.load();
            }, 5000);
        },

        async load() {
            try {
                const data = await apiGet('/dashboard/api/campaigns/' + this.campaignId + '/detail');
                this.campaign        = data.campaign        || {};
                this.jobs             = data.jobs             || [];
                this.outputs          = data.outputs          || [];
                this.bestAssets       = data.best_assets      || [];
                this.calendarEntries  = data.calendar_entries || [];
                this.context          = data.context          || '';
            } catch(e) {
                this.error = 'Failed to load campaign data: ' + e.message;
            }
        },

        async retryJob(jobId) {
            try {
                await apiPost('/dashboard/api/pipeline/jobs/' + jobId + '/retry', {});
                const job = this.jobs.find(j => j.id === jobId);
                if (job) job.status = 'pending';
            } catch(e) {
                this.error = 'Failed to retry job: ' + e.message;
            }
        },

        async acceptCampaign() {
            this.acting = true;
            try {
                this.campaign = await apiPost(`/dashboard/api/campaigns/${this.campaignId}/accept`, {});
                showToast('Campaign accepted — drafts created for approval', 'success');
            } catch (e) {
                this.error = 'Failed to accept campaign: ' + e.message;
            } finally {
                this.acting = false;
            }
        },

        async submitImprove() {
            if (!this.improveComments.trim()) return;
            this.acting = true;
            try {
                this.campaign = await apiPost(`/dashboard/api/campaigns/${this.campaignId}/improve`, { comments: this.improveComments });
                this.improving = false;
                this.improveComments = '';
                showToast('Feedback sent — regenerating concept…', 'success');
            } catch (e) {
                this.error = 'Failed to send feedback: ' + e.message;
            } finally {
                this.acting = false;
            }
        },

        async denyCampaign() {
            const ok = await confirmAction('Deny this campaign?', 'It will be archived.', 'Deny', 'bg-red-600 hover:bg-red-500');
            if (!ok) return;
            this.acting = true;
            try {
                this.campaign = await apiPost(`/dashboard/api/campaigns/${this.campaignId}/deny`, {});
                showToast('Campaign denied', 'warning');
            } catch (e) {
                this.error = 'Failed to deny campaign: ' + e.message;
            } finally {
                this.acting = false;
            }
        },

        statusBadge, relativeTime,
    };
}
</script>
@endsection
