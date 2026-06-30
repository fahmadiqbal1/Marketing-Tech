@extends('layouts.app')
@section('title', 'Delete Account')
@section('subtitle', 'This action is permanent')

@section('content')
<div class="max-w-xl">
    <div class="bg-slate-900 border border-red-500/30 rounded-2xl p-6">
        <h2 class="text-lg font-semibold text-red-400">Delete {{ $business?->name }}</h2>
        <p class="text-slate-400 text-sm mt-2">
            This permanently deletes your business and <strong class="text-slate-200">all associated data</strong>:
            users, content calendar, campaigns, connected social accounts, knowledge base and subscription.
            There is no recovery. Enter your password to confirm.
        </p>

        @if ($errors->any())
            <div class="mt-4 bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3 text-red-400 text-sm">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('account.destroy') }}" class="mt-5 space-y-4"
              onsubmit="return confirm('Permanently delete this account and all data? This cannot be undone.')">
            @csrf
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1.5">Confirm your password</label>
                <input type="password" name="password" required autofocus
                       class="w-full bg-slate-800 border border-slate-700 rounded-xl px-4 py-3 text-white placeholder-slate-500 focus:outline-none focus:border-red-500 transition text-sm"
                       placeholder="••••••••">
            </div>
            <div class="flex gap-2">
                <button type="submit" class="bg-red-600 hover:bg-red-500 text-white text-sm font-medium px-4 py-2.5 rounded-xl transition">
                    Permanently delete
                </button>
                <a href="{{ route('account') }}" class="bg-slate-800 hover:bg-slate-700 text-slate-200 text-sm font-medium px-4 py-2.5 rounded-xl transition">
                    Cancel
                </a>
            </div>
        </form>
    </div>
</div>
@endsection
