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
</div>
@endsection
