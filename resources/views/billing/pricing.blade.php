<!DOCTYPE html>
<html lang="en" class="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Plans &amp; Pricing — Marketing Tech</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script>tailwind.config = { darkMode: 'class' }</script>
    <style>body { background: #020617; }</style>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 px-4 py-12">
    <div class="max-w-6xl mx-auto">
        <div class="text-center mb-10">
            <h1 class="text-3xl font-bold text-white">Choose your plan</h1>
            <p class="text-slate-400 mt-2">Run your marketing department on autopilot. Cancel anytime.</p>
            <a href="/dashboard" class="inline-block mt-4 text-sm text-violet-400 hover:text-violet-300">← Back to dashboard</a>
        </div>

        @if (session('status'))
            <div class="max-w-xl mx-auto mb-6 bg-emerald-500/10 border border-emerald-500/30 rounded-xl px-4 py-3 text-emerald-400 text-sm">{{ session('status') }}</div>
        @endif
        @if (session('error'))
            <div class="max-w-xl mx-auto mb-6 bg-red-500/10 border border-red-500/30 rounded-xl px-4 py-3 text-red-400 text-sm">{{ session('error') }}</div>
        @endif

        @if ($business && $business->onTrial())
            <div class="max-w-xl mx-auto mb-6 bg-amber-500/10 border border-amber-500/30 rounded-xl px-4 py-3 text-amber-400 text-sm text-center">
                You're on a free trial — {{ $business->trial_ends_at->diffForHumans() }} remaining.
            </div>
        @endif

        @unless ($stripeReady)
            <div class="max-w-xl mx-auto mb-6 bg-amber-500/10 border border-amber-500/30 rounded-xl px-4 py-3 text-amber-400 text-sm text-center">
                Billing is not configured on this instance yet. Plans are shown for reference.
            </div>
        @endunless

        <div class="grid gap-6 md:grid-cols-2 lg:grid-cols-4">
            @foreach ($plans as $plan)
                @php $isCurrent = $currentPlan && $currentPlan->id === $plan->id; @endphp
                <div class="rounded-2xl border p-6 flex flex-col {{ $plan->slug === 'pro' ? 'border-violet-500/60 bg-slate-900 ring-1 ring-violet-500/30' : 'border-slate-800 bg-slate-900' }}">
                    @if ($plan->slug === 'pro')
                        <span class="self-start mb-3 text-[10px] uppercase tracking-wider bg-violet-600 text-white px-2 py-0.5 rounded-full">Most popular</span>
                    @endif
                    <h2 class="text-lg font-semibold text-white">{{ $plan->name }}</h2>
                    <p class="text-slate-400 text-sm mt-1 min-h-[40px]">{{ $plan->description }}</p>
                    <div class="mt-4 mb-5">
                        <span class="text-3xl font-bold text-white">{{ $plan->priceLabel() }}</span>
                    </div>
                    <ul class="space-y-2 text-sm text-slate-300 flex-1">
                        <li>{{ $plan->limit('max_social_accounts') === null ? 'Unlimited' : $plan->limit('max_social_accounts') }} social accounts</li>
                        <li>{{ $plan->limit('max_posts_per_month') === null ? 'Unlimited' : $plan->limit('max_posts_per_month') }} posts / month</li>
                        <li>${{ $plan->limit('max_ai_usd_per_month') }} AI budget / month</li>
                        <li>{{ $plan->limit('max_team_members') }} team member(s)</li>
                        <li class="{{ $plan->limit('inbound_engagement') ? 'text-emerald-400' : 'text-slate-600' }}">Inbound engagement</li>
                        <li class="{{ $plan->limit('image_generation') ? 'text-emerald-400' : 'text-slate-600' }}">AI image generation</li>
                        @if ($plan->limit('white_label'))<li class="text-emerald-400">White-label</li>@endif
                    </ul>
                    <div class="mt-6">
                        @if ($isCurrent)
                            <span class="block text-center w-full bg-slate-800 text-slate-400 font-medium py-2.5 rounded-xl text-sm">Current plan</span>
                        @elseif ($plan->isFree())
                            <span class="block text-center w-full bg-slate-800 text-slate-500 font-medium py-2.5 rounded-xl text-sm">Included</span>
                        @else
                            <a href="{{ route('billing.checkout', $plan->slug) }}"
                               class="block text-center w-full bg-violet-600 hover:bg-violet-500 text-white font-medium py-2.5 rounded-xl transition text-sm">
                                Subscribe
                            </a>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>

        @if ($business && $business->stripe_customer_id)
            <div class="text-center mt-8">
                <a href="/billing/portal" class="text-sm text-violet-400 hover:text-violet-300">Manage existing subscription →</a>
            </div>
        @endif
    </div>
</body>
</html>
