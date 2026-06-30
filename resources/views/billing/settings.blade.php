@extends('layouts.app')
@section('title', 'Billing & Plan')
@section('subtitle', 'Manage your subscription, usage and plan limits')

@section('content')
<div class="max-w-4xl space-y-6">

    @if (session('status'))
        <div class="bg-emerald-500/10 border border-emerald-500/30 rounded-xl px-4 py-3 text-emerald-400 text-sm">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3 text-red-400 text-sm">{{ session('error') }}</div>
    @endif

    {{-- Current plan --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6">
        <div class="flex items-start justify-between flex-wrap gap-4">
            <div>
                <p class="text-xs text-slate-500 uppercase tracking-wider">Current plan</p>
                <h2 class="text-2xl font-bold text-white mt-1">{{ $plan?->name ?? 'Free' }}</h2>
                @if ($subscription)
                    <p class="text-sm text-slate-400 mt-1">
                        Status:
                        <span class="px-2 py-0.5 rounded-full text-xs
                            {{ in_array($subscription->status, ['active','trialing']) ? 'bg-emerald-500/20 text-emerald-400' : 'bg-amber-500/20 text-amber-400' }}">
                            {{ ucfirst($subscription->status) }}
                        </span>
                        @if ($subscription->current_period_end)
                            · renews {{ $subscription->current_period_end->format('M j, Y') }}
                        @endif
                        @if ($subscription->cancel_at_period_end)
                            · <span class="text-amber-400">cancels at period end</span>
                        @endif
                    </p>
                @endif
                @if ($onTrial && $trialEndsAt)
                    <p class="text-sm text-amber-400 mt-1">Free trial — ends {{ $trialEndsAt->format('M j, Y') }} ({{ $trialEndsAt->diffForHumans() }})</p>
                @endif
            </div>
            <div class="flex gap-2">
                <a href="/billing" class="bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium px-4 py-2 rounded-xl transition">Change plan</a>
                @if ($hasCustomer && $stripeReady)
                    <a href="/billing/portal" class="bg-slate-800 hover:bg-slate-700 text-slate-200 text-sm font-medium px-4 py-2 rounded-xl transition">Manage subscription</a>
                @endif
            </div>
        </div>

        @unless ($snapshot && $snapshot['enforcing'])
            <p class="text-xs text-slate-500 mt-4">Plan limits are currently not enforced on this instance.</p>
        @endunless
    </div>

    {{-- Usage --}}
    @if ($snapshot)
    <div class="grid gap-4 sm:grid-cols-3">
        @php
            $meters = [
                ['Social accounts', $snapshot['social_accounts']['used'], $snapshot['social_accounts']['limit']],
                ['Posts this month', $snapshot['posts']['used'], $snapshot['posts']['limit']],
                ['AI spend ($)', $snapshot['ai_spend']['used'], $snapshot['ai_spend']['limit']],
            ];
        @endphp
        @foreach ($meters as [$label, $used, $limit])
            @php
                $pct = ($limit && $limit > 0) ? min(100, round(($used / $limit) * 100)) : 0;
                $bar = $pct >= 90 ? 'bg-red-500' : ($pct >= 70 ? 'bg-amber-500' : 'bg-violet-500');
            @endphp
            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-5">
                <p class="text-xs text-slate-500 uppercase tracking-wider">{{ $label }}</p>
                <p class="text-xl font-bold text-white mt-1">
                    {{ $used }}<span class="text-slate-500 text-sm font-normal"> / {{ $limit === null ? '∞' : $limit }}</span>
                </p>
                <div class="w-full h-1.5 bg-slate-800 rounded-full mt-3 overflow-hidden">
                    <div class="h-full {{ $bar }} rounded-full" style="width: {{ $pct }}%"></div>
                </div>
            </div>
        @endforeach
    </div>

    {{-- Features --}}
    <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6">
        <p class="text-xs text-slate-500 uppercase tracking-wider mb-3">Plan features</p>
        <div class="grid gap-2 sm:grid-cols-3 text-sm">
            @foreach (['inbound_engagement' => 'Inbound engagement', 'image_generation' => 'AI image generation', 'white_label' => 'White-label'] as $key => $label)
                <div class="flex items-center gap-2">
                    @if ($snapshot['features'][$key])
                        <span class="text-emerald-400">✓</span><span class="text-slate-300">{{ $label }}</span>
                    @else
                        <span class="text-slate-600">✕</span><span class="text-slate-600">{{ $label }}</span>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
    @endif

    <div class="text-sm text-slate-500">
        <a href="{{ route('account') }}" class="text-violet-400 hover:text-violet-300">Account &amp; data (export / delete) →</a>
    </div>

</div>
@endsection
