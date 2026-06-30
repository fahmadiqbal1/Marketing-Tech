@extends('layouts.app')
@section('title', 'Operator · Tenants')
@section('subtitle', 'Platform administration — all businesses on this instance')

@section('content')
<div class="space-y-6">

    @if (session('status'))
        <div class="bg-emerald-500/10 border border-emerald-500/30 rounded-xl px-4 py-3 text-emerald-400 text-sm">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3 text-red-400 text-sm">{{ session('error') }}</div>
    @endif

    {{-- Stat cards --}}
    <div class="grid gap-4 sm:grid-cols-4">
        @foreach ([['Total tenants', $stats['total']], ['Active', $stats['active']], ['Suspended', $stats['suspended']], ['Subscribed', $stats['subscribed']]] as [$label, $value])
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
                <p class="text-xs text-slate-500 uppercase tracking-wider">{{ $label }}</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    {{-- Search --}}
    <form method="GET" action="/admin" class="flex gap-2">
        <input type="text" name="q" value="{{ $search }}" placeholder="Search by name or slug…"
               class="flex-1 bg-slate-800 border border-slate-700 rounded-xl px-4 py-2.5 text-white placeholder-slate-500 focus:outline-none focus:border-violet-500 text-sm">
        <button class="bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2.5 rounded-xl">Search</button>
    </form>

    {{-- Tenant table --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl overflow-hidden">
        <table class="w-full text-sm">
            <thead class="bg-slate-800/50 text-slate-400 text-xs uppercase tracking-wider">
                <tr>
                    <th class="text-left px-4 py-3">Business</th>
                    <th class="text-left px-4 py-3">Plan</th>
                    <th class="text-left px-4 py-3">Status</th>
                    <th class="text-left px-4 py-3">Users</th>
                    <th class="text-left px-4 py-3">Joined</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-800">
                @forelse ($businesses as $b)
                    <tr class="hover:bg-slate-800/30">
                        <td class="px-4 py-3">
                            <div class="text-white font-medium">{{ $b->name }}</div>
                            <div class="text-slate-500 text-xs">{{ $b->slug }}</div>
                        </td>
                        <td class="px-4 py-3 text-slate-300">{{ $b->subscription?->plan?->name ?? '—' }}</td>
                        <td class="px-4 py-3">
                            @if ($b->is_active)
                                <span class="px-2 py-0.5 rounded-full text-xs bg-emerald-500/20 text-emerald-400">Active</span>
                            @else
                                <span class="px-2 py-0.5 rounded-full text-xs bg-red-500/20 text-red-400">Suspended</span>
                            @endif
                        </td>
                        <td class="px-4 py-3 text-slate-300">{{ $b->users_count }}</td>
                        <td class="px-4 py-3 text-slate-400">{{ $b->created_at?->format('M j, Y') }}</td>
                        <td class="px-4 py-3 text-right">
                            <a href="{{ route('admin.tenant', $b->id) }}" class="text-violet-400 hover:text-violet-300">Manage →</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-8 text-center text-slate-500">No tenants found.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div>{{ $businesses->links() }}</div>
</div>
@endsection
