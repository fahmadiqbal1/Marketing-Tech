@extends('layouts.app')
@section('title', 'Operator · ' . $business->name)
@section('subtitle', 'Tenant administration')

@section('content')
<div class="max-w-4xl space-y-6">

    <a href="/admin" class="text-sm text-violet-400 hover:text-violet-300">← All tenants</a>

    @if (session('status'))
        <div class="bg-emerald-500/10 border border-emerald-500/30 rounded-xl px-4 py-3 text-emerald-400 text-sm">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3 text-red-400 text-sm">{{ session('error') }}</div>
    @endif
    @if ($errors->any())
        <div class="bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3 text-red-400 text-sm">{{ $errors->first() }}</div>
    @endif

    {{-- Header --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 flex items-start justify-between flex-wrap gap-4">
        <div>
            <h2 class="text-2xl font-bold text-white">{{ $business->name }}</h2>
            <p class="text-slate-500 text-sm">{{ $business->slug }}</p>
            <p class="text-slate-400 text-sm mt-2">
                Plan: <span class="text-slate-200">{{ $snapshot['plan_name'] ?? 'Free' }}</span> ·
                @if ($business->is_active)
                    <span class="text-emerald-400">Active</span>
                @else
                    <span class="text-red-400">Suspended</span>
                @endif
                @if ($business->trial_ends_at)· trial ends {{ $business->trial_ends_at->format('M j, Y') }}@endif
            </p>
        </div>
        <div class="flex gap-2">
            <form method="POST" action="{{ route('admin.impersonate', $business->id) }}">@csrf
                <button class="bg-slate-800 hover:bg-slate-700 text-slate-200 text-sm font-medium px-4 py-2 rounded-xl">Impersonate</button>
            </form>
            @if ($business->is_active)
                <form method="POST" action="{{ route('admin.suspend', $business->id) }}" onsubmit="return confirm('Suspend this tenant? Their users will be logged out.')">@csrf
                    <button class="bg-red-600/80 hover:bg-red-600 text-white text-sm font-medium px-4 py-2 rounded-xl">Suspend</button>
                </form>
            @else
                <form method="POST" action="{{ route('admin.restore', $business->id) }}">@csrf
                    <button class="bg-emerald-600/80 hover:bg-emerald-600 text-white text-sm font-medium px-4 py-2 rounded-xl">Reactivate</button>
                </form>
            @endif
        </div>
    </div>

    {{-- Usage --}}
    <div class="grid gap-4 sm:grid-cols-3">
        @php
            $meters = [
                ['Social accounts', $snapshot['social_accounts']['used'], $snapshot['social_accounts']['limit']],
                ['Posts / month', $snapshot['posts']['used'], $snapshot['posts']['limit']],
                ['AI spend ($)', $snapshot['ai_spend']['used'], $snapshot['ai_spend']['limit']],
            ];
        @endphp
        @foreach ($meters as [$label, $used, $limit])
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
                <p class="text-xs text-slate-500 uppercase tracking-wider">{{ $label }}</p>
                <p class="text-xl font-bold text-white mt-1">{{ $used }}<span class="text-slate-500 text-sm font-normal"> / {{ $limit === null ? '∞' : $limit }}</span></p>
            </div>
        @endforeach
    </div>

    {{-- Autonomy + readiness gate.
         Readiness is a versioned capability status, not a one-time form: the
         configured level is capped by what the client is provably set up for,
         and AutonomyPolicy re-applies that cap on every decision. --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
        <div class="flex flex-wrap items-start gap-4">
            <div class="min-w-0 flex-1">
                <p class="text-sm font-semibold text-white">Autonomy</p>
                <p class="text-xs text-slate-500 mt-0.5">How much this client's agents may do without you.</p>

                <form method="POST" action="{{ route('admin.autonomy', $business->id) }}" class="flex flex-wrap gap-2 mt-3">@csrf
                    <select name="autonomy_level" class="flex-1 min-w-[200px] bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
                        @foreach ($autonomy['options'] as $level)
                            <option value="{{ $level->value }}" @selected($autonomy['configured'] === $level)>{{ $level->label() }}</option>
                        @endforeach
                    </select>
                    <button class="bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium rounded-xl px-4 py-2 transition">Save</button>
                </form>

                <p class="text-xs text-slate-400 mt-2">{{ $autonomy['configured']->description() }}</p>

                @if ($autonomy['effective'] !== $autonomy['configured'])
                    <p class="mt-2 text-xs bg-amber-500/10 border border-amber-500/30 text-amber-300 rounded-lg px-3 py-2">
                        Currently capped at <strong>{{ $autonomy['effective']->label() }}</strong> —
                        readiness is not high enough for {{ $autonomy['configured']->label() }} yet.
                        Clear the blocking checks below to lift it.
                    </p>
                @endif

                {{-- Earned autonomy. Recommended, never applied silently: raising
                     autonomy means publishing unattended, which is the operator's
                     call. Lowering it is automatic (see DriftDetector). --}}
                @if ($promotion['to'])
                    @if ($promotion['eligible'])
                        <div class="mt-3 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-2">
                            <p class="text-xs text-emerald-200">
                                This client has earned <strong>{{ \App\Governance\AutonomyLevel::from($promotion['to'])->label() }}</strong>
                                on observed reliability over the last three weeks.
                            </p>
                            <form method="POST" action="{{ route('admin.autonomy.promote', $business->id) }}" class="mt-2">@csrf
                                <button class="bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-medium rounded-lg px-3 py-1.5 transition">
                                    Promote to {{ \App\Governance\AutonomyLevel::from($promotion['to'])->label() }}
                                </button>
                            </form>
                        </div>
                    @else
                        <div class="mt-3 rounded-lg border border-slate-700 bg-slate-800/40 px-3 py-2">
                            <p class="text-[11px] text-slate-400 font-medium mb-1">
                                Not yet earned {{ \App\Governance\AutonomyLevel::from($promotion['to'])->label() }}:
                            </p>
                            <ul class="space-y-0.5">
                                @foreach ($promotion['checks'] as $check)
                                    <li class="text-[11px] {{ $check['ok'] ? 'text-slate-500' : 'text-amber-300' }}">
                                        {{ $check['ok'] ? '✓' : '•' }} {{ $check['label'] }} — {{ $check['detail'] }}
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                @endif
            </div>

            <div class="w-full sm:w-64">
                <div class="flex items-baseline justify-between">
                    <p class="text-sm font-semibold text-white">Readiness</p>
                    <p class="text-2xl font-bold {{ $readiness['score'] === 100 ? 'text-emerald-400' : ($readiness['score'] >= 60 ? 'text-amber-400' : 'text-red-400') }}">{{ $readiness['score'] }}%</p>
                </div>
                <div class="h-1.5 rounded-full bg-slate-800 mt-2 overflow-hidden">
                    <div class="h-full {{ $readiness['score'] === 100 ? 'bg-emerald-500' : ($readiness['score'] >= 60 ? 'bg-amber-500' : 'bg-red-500') }}"
                         style="width: {{ $readiness['score'] }}%"></div>
                </div>
                <p class="text-[11px] text-slate-500 mt-1.5">
                    {{ $readiness['met'] }}/{{ $readiness['total'] }} checks · ceiling {{ $autonomy['ceiling']->label() }}
                </p>
            </div>
        </div>

        <ul class="mt-4 space-y-2 border-t border-slate-800 pt-4">
            @foreach ($readiness['checks'] as $check)
                <li class="flex items-start gap-3 text-sm">
                    @if ($check['ok'])
                        <span class="flex-none mt-0.5 w-5 h-5 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center">
                            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                        </span>
                        <span class="text-slate-200">{{ $check['label'] }}</span>
                    @else
                        <span class="flex-none mt-0.5 w-5 h-5 rounded-full border-2 {{ $check['required_for'] ? 'border-amber-400/60' : 'border-slate-600' }}"></span>
                        <span class="min-w-0">
                            <span class="text-slate-400">{{ $check['label'] }}</span>
                            @if ($check['required_for'])
                                <span class="ml-1.5 px-1.5 py-0.5 rounded text-[10px] bg-amber-500/20 text-amber-400">blocks {{ \App\Governance\AutonomyLevel::from($check['required_for'])->label() }}</span>
                            @else
                                <span class="ml-1.5 px-1.5 py-0.5 rounded text-[10px] bg-slate-700/60 text-slate-400">optional</span>
                            @endif
                            <span class="block text-[11px] text-slate-500 mt-0.5">{{ $check['why'] }}</span>
                        </span>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    {{-- Onboarding checklist --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
        <p class="text-sm font-semibold text-white mb-3">Onboarding checklist</p>
        <ul class="space-y-2">
            @foreach ($checklist as $label => $done)
                <li class="flex items-center gap-3 text-sm">
                    @if ($done)
                        <span class="flex-none w-5 h-5 rounded-full bg-emerald-500/20 text-emerald-400 flex items-center justify-center">
                            <svg class="w-3 h-3" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                        </span>
                        <span class="text-slate-200">{{ $label }}</span>
                    @else
                        <span class="flex-none w-5 h-5 rounded-full border-2 border-amber-400/40"></span>
                        <span class="text-slate-400">{{ $label }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    {{-- Lifecycle actions --}}
    <div class="grid gap-4 sm:grid-cols-2">
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
            <p class="text-sm font-semibold text-white mb-3">Grant complimentary plan</p>
            <form method="POST" action="{{ route('admin.grant-plan', $business->id) }}" class="flex gap-2">@csrf
                <select name="plan" class="flex-1 bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
                    @foreach ($plans as $p)
                        <option value="{{ $p->slug }}">{{ $p->name }}</option>
                    @endforeach
                </select>
                <button class="bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2 rounded-xl">Grant</button>
            </form>
            <p class="text-xs text-slate-500 mt-2">Creates a non-Stripe active subscription (1 year).</p>
        </div>
        <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
            <p class="text-sm font-semibold text-white mb-3">Extend trial</p>
            <form method="POST" action="{{ route('admin.extend-trial', $business->id) }}" class="flex gap-2">@csrf
                <input type="number" name="days" value="30" min="1" max="365" class="w-24 bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
                <button class="bg-slate-800 hover:bg-slate-700 text-slate-200 text-sm font-medium px-4 py-2 rounded-xl">Extend (days)</button>
            </form>
        </div>
    </div>

    {{-- Brand voice (shapes all AI content for this client) --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
        <p class="text-sm font-semibold text-white mb-1">Brand voice</p>
        <p class="text-xs text-slate-500 mb-3">Tone, audience, do/don'ts, banned words. Injected into every AI content prompt for this client.</p>
        <form method="POST" action="{{ route('admin.brand-voice', $business->id) }}">@csrf
            <textarea name="brand_voice" rows="4" placeholder="e.g. Warm, reassuring, professional. Speak to busy parents in Faisalabad. Never make medical guarantees. Avoid jargon."
                      class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">{{ $brandVoice }}</textarea>
            <button class="mt-2 bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2 rounded-xl">Save brand voice</button>
        </form>
    </div>

    {{-- Compliance domain (industry rule pack checked before every draft is approved) --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
        <p class="text-sm font-semibold text-white mb-1">Compliance domain</p>
        <p class="text-xs text-slate-500 mb-3">Industry-specific ad rules checked against every draft before approval (e.g. no cure guarantees for healthcare). Defaults to the light "General" ruleset until set here — for a regulated industry, set this before the first campaign runs.</p>
        <form method="POST" action="{{ route('admin.compliance-domain', $business->id) }}" class="flex flex-wrap gap-2">@csrf
            <select name="compliance_domain" class="flex-1 min-w-[220px] bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
                @foreach (\App\Services\ComplianceFilterService::availableDomains() as $code => $label)
                    <option value="{{ $code }}" @selected(($business->settings['compliance_domain'] ?? 'general') === $code)>{{ $label }}</option>
                @endforeach
            </select>
            <button class="bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2 rounded-xl">Save</button>
        </form>
    </div>

    {{-- Careers domain (custom CNAME for the client's careers page) --}}
    @php $platformHost = parse_url(config('app.url'), PHP_URL_HOST) ?: 'marketing.avivahealthcare.org'; @endphp
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
        <p class="text-sm font-semibold text-white mb-1">Careers domain</p>
        <p class="text-xs text-slate-500 mb-3">Serve this client's careers page on their own domain (e.g. <span class="font-mono text-slate-400">careers.theircompany.com</span>). Leave blank to use the shared link.</p>
        <form method="POST" action="{{ route('admin.careers-domain', $business->id) }}" class="flex flex-wrap gap-2">@csrf
            <input type="text" name="careers_domain" value="{{ $business->careers_domain }}" placeholder="careers.theircompany.com" autocomplete="off"
                   class="flex-1 min-w-[220px] bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm placeholder-slate-500">
            <button class="bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2 rounded-xl">Save domain</button>
        </form>
        <div class="mt-3 text-xs text-slate-400 bg-slate-800/50 rounded-xl p-3 space-y-1">
            <p class="text-slate-300 font-medium">DNS setup (in the client's domain registrar):</p>
            <p>1. Add a CNAME record: <span class="font-mono text-slate-200">{{ $business->careers_domain ?: 'careers.theircompany.com' }}</span> → <span class="font-mono text-slate-200">{{ $platformHost }}</span></p>
            <p>2. In CyberPanel, add the domain and issue an SSL certificate (Let's Encrypt) for it.</p>
            <p>3. Once DNS + SSL are live, their careers page loads at <span class="font-mono text-slate-200">https://{{ $business->careers_domain ?: 'careers.theircompany.com' }}</span> — their domain stays in the address bar.</p>
        </div>
    </div>

    {{-- Automated business understanding (website scrape → profile + knowledge) --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5 flex items-center justify-between flex-wrap gap-3">
        <div>
            <p class="text-sm font-semibold text-white mb-1">Business understanding</p>
            <p class="text-xs text-slate-500">Reads the client's website, learns their services/audience/tone, fills the profile and the agents' knowledge automatically.</p>
        </div>
        <form method="POST" action="{{ route('admin.understand', $business->id) }}">@csrf
            <button class="bg-slate-800 hover:bg-slate-700 border border-slate-700 text-slate-200 text-sm font-medium px-4 py-2 rounded-xl">Re-scan website</button>
        </form>
    </div>

    {{-- Users --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
        <p class="text-sm font-semibold text-white mb-3">Users ({{ $business->users->count() }})</p>
        <div class="divide-y divide-slate-800">
            @forelse ($business->users as $u)
                <div class="py-2 flex justify-between text-sm">
                    <span class="text-slate-200">{{ $u->name }} <span class="text-slate-500">· {{ $u->email }}</span></span>
                    <span class="text-slate-500">{{ $u->role }}</span>
                </div>
            @empty
                <p class="py-2 text-sm text-slate-500">No logins yet — add a team member below.</p>
            @endforelse
        </div>
    </div>

    {{-- Add team member (how hired staff / the owner get web access) --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
        <p class="text-sm font-semibold text-white mb-1">Add team member</p>
        <p class="text-xs text-slate-500 mb-3">Creates a pre-verified login for this client — e.g. hired staff or the business owner.</p>
        <form method="POST" action="{{ route('admin.user.create', $business->id) }}" class="grid gap-2 sm:grid-cols-3">@csrf
            <input type="text" name="name" value="{{ old('name') }}" placeholder="Full name" required
                   class="bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm placeholder-slate-500">
            <input type="email" name="email" value="{{ old('email') }}" placeholder="email@client.com" required
                   class="bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm placeholder-slate-500">
            <input type="password" name="password" placeholder="Password (min 8)" required minlength="8"
                   class="bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm placeholder-slate-500">
            <div class="sm:col-span-3">
                <button class="bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2 rounded-xl">Add member</button>
            </div>
        </form>
    </div>

    {{-- Danger zone — permanent, irreversible deletion of the client + all data --}}
    <div class="bg-red-500/5 border border-red-500/30 rounded-2xl p-5">
        <p class="text-sm font-semibold text-red-400 mb-1">Danger zone</p>
        <p class="text-xs text-slate-400 mb-3">
            Permanently delete <span class="text-slate-200 font-medium">{{ $business->name }}</span> and
            <span class="text-slate-200 font-medium">every</span> piece of their data — campaigns, calendar,
            social accounts, candidates, users, everything. This cannot be undone. Superadmins are never deleted.
            To confirm, type the client's name exactly: <span class="text-slate-200 font-mono">{{ $business->name }}</span>
        </p>
        <form method="POST" action="{{ route('admin.purge', $business->id) }}"
              onsubmit="return confirm('Permanently delete {{ $business->name }} and ALL their data? This cannot be undone.')"
              class="flex flex-wrap gap-2">@csrf
            <input type="text" name="confirm_name" placeholder="Type the client name to confirm" required autocomplete="off"
                   class="flex-1 min-w-[220px] bg-slate-800 border border-red-500/40 rounded-xl px-3 py-2 text-white text-sm placeholder-slate-500">
            <button class="bg-red-600 hover:bg-red-500 text-white text-sm font-medium px-4 py-2 rounded-xl">Delete client permanently</button>
        </form>
    </div>
</div>
@endsection
