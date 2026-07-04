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

    {{-- Stat cards (agency overview) --}}
    <div class="grid gap-4 sm:grid-cols-5">
        @foreach ([['Total clients', $stats['total']], ['Active', $stats['active']], ['Suspended', $stats['suspended']], ['Subscribed', $stats['subscribed']], ['AI spend (MTD)', '$' . number_format($stats['ai_spend_mtd'], 2)]] as [$label, $value])
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
                <p class="text-xs text-slate-500 uppercase tracking-wider">{{ $label }}</p>
                <p class="text-2xl font-bold text-white mt-1">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    {{-- Add client business (agency onboarding) --}}
    <div x-data="{ open: false }" class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
        <div class="flex items-center justify-between">
            <div>
                <h2 class="text-sm font-semibold text-white">Add a client business</h2>
                <p class="text-xs text-slate-500">Onboard a new client and start managing their marketing.</p>
            </div>
            <button @click="open = !open" class="bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2 rounded-xl">
                <span x-show="!open">+ New client</span><span x-show="open" x-cloak>Close</span>
            </button>
        </div>
        <form x-show="open" x-cloak method="POST" action="{{ route('admin.tenant.create') }}" class="mt-4 grid gap-3 sm:grid-cols-2">
            @csrf
            <div class="sm:col-span-2">
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Business name *</label>
                <input type="text" name="business_name" required class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Owner email (optional login)</label>
                <input type="email" name="owner_email" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Owner name</label>
                <input type="text" name="owner_name" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Owner password (optional)</label>
                <input type="text" name="owner_password" placeholder="auto-generated if blank" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Starting plan</label>
                <select name="plan" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
                    <option value="">Trial only</option>
                    @foreach ($plans as $p)
                        <option value="{{ $p->slug }}">{{ $p->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="sm:col-span-2 border-t border-slate-800 pt-3 mt-1">
                <p class="text-xs font-semibold text-slate-300 mb-1">Tell us about the business <span class="text-slate-500 font-normal">(all optional — powers automatic understanding)</span></p>
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Website URL</label>
                <input type="url" name="website_url" placeholder="https://calengsol.com" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
                <p class="text-[11px] text-slate-500 mt-1">We'll read it to learn their services and tone automatically.</p>
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Careers domain</label>
                <input type="text" name="careers_domain" placeholder="careers.calengsol.com" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
                <p class="text-[11px] text-slate-500 mt-1">Their own domain for the jobs page (CNAME to us).</p>
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">LinkedIn page</label>
                <input type="url" name="linkedin_url" placeholder="https://linkedin.com/company/…" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Facebook page</label>
                <input type="url" name="facebook_url" placeholder="https://facebook.com/…" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Instagram</label>
                <input type="url" name="instagram_url" placeholder="https://instagram.com/…" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
            </div>
            <div>
                <label class="block text-xs text-slate-400 uppercase tracking-wider mb-1">Resume intake email</label>
                <input type="email" name="intake_email" placeholder="careers@calengsol.com" class="w-full bg-slate-800 border border-slate-700 rounded-xl px-3 py-2 text-white text-sm">
                <p class="text-[11px] text-slate-500 mt-1">The address they'll forward applications from.</p>
            </div>
            <div class="sm:col-span-2">
                <button class="bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2.5 rounded-xl">Create client</button>
            </div>
        </form>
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
