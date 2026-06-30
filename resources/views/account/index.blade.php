@extends('layouts.app')
@section('title', 'Account & Data')
@section('subtitle', 'Export your data or close your account')

@section('content')
<div class="max-w-3xl space-y-6">

    @if (session('error'))
        <div class="bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3 text-red-400 text-sm">{{ session('error') }}</div>
    @endif

    {{-- Data export --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6">
        <h2 class="text-lg font-semibold text-white">Export your data</h2>
        <p class="text-slate-400 text-sm mt-1">
            Download a JSON file containing your business profile, users, campaigns, content
            calendar and connected-account metadata. Secrets (API keys, OAuth tokens) are excluded.
        </p>
        <a href="{{ route('account.export') }}"
           class="inline-block mt-4 bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2 rounded-xl transition">
            Download my data (JSON)
        </a>
    </div>

    {{-- Danger zone --}}
    <div class="bg-slate-900 border border-red-500/30 rounded-2xl p-6">
        <h2 class="text-lg font-semibold text-red-400">Delete account</h2>
        <p class="text-slate-400 text-sm mt-1">
            Permanently delete <strong class="text-slate-200">{{ $business?->name }}</strong> and all of its data —
            users, content, campaigns, connected accounts and subscription records. This cannot be undone.
        </p>
        <a href="{{ route('account.delete') }}"
           class="inline-block mt-4 bg-red-600/80 hover:bg-red-600 text-white text-sm font-medium px-4 py-2 rounded-xl transition">
            Delete my account…
        </a>
    </div>
</div>
@endsection
