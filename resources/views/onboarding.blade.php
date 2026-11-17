@extends('layouts.app')

@section('title', 'Welcome — Marketing Tech')

@section('content')
<div class="min-h-screen bg-slate-950 text-slate-100" x-data="onboardingWizard()" x-init="load()">

    <div class="max-w-3xl mx-auto px-6 py-10">

        {{-- Header --}}
        <div class="flex items-center justify-between mb-8">
            <div>
                <h1 class="text-2xl font-semibold text-white">Welcome, <span x-text="state.user_name"></span></h1>
                <p class="text-sm text-slate-400 mt-1">
                    Let's get <span class="text-violet-300" x-text="state.business_name"></span> set up.
                    Four quick steps — about 5 minutes total.
                </p>
            </div>
            <form action="/logout" method="POST" class="text-xs text-slate-500 hover:text-slate-300">
                @csrf
                <button type="submit">Sign out</button>
            </form>
        </div>

        {{-- Step progress --}}
        <div class="grid grid-cols-4 gap-2 mb-8">
            <template x-for="(s, i) in steps" :key="s.key">
                <button @click="step = i" type="button"
                    :class="step === i ? 'bg-violet-600 text-white' : (state.steps?.[s.key] ? 'bg-emerald-600/20 text-emerald-300 border border-emerald-500/30' : 'bg-slate-800 text-slate-400 border border-slate-700')"
                    class="px-3 py-2 rounded-lg text-xs font-medium transition-colors flex items-center gap-2 justify-center">
                    <span x-text="state.steps?.[s.key] ? '✓' : (i + 1)" class="w-4 h-4 inline-flex items-center justify-center rounded-full"
                          :class="state.steps?.[s.key] ? 'bg-emerald-500/30' : (step === i ? 'bg-white/20' : 'bg-slate-700')"></span>
                    <span x-text="s.label"></span>
                </button>
            </template>
        </div>

        {{-- Step body --}}
        <div class="bg-slate-900 border border-slate-800 rounded-xl p-6 mb-6 min-h-[300px]">

            {{-- Step 1: Business --}}
            <div x-show="step === 0">
                <h2 class="text-lg font-semibold text-white mb-3">Your business</h2>
                <p class="text-sm text-slate-400 mb-6">This is the tenant that owns everything you build here — campaigns, content, social accounts, bot. You can rename it later in Settings.</p>
                <div class="space-y-3">
                    <div class="bg-slate-950 border border-slate-800 rounded-lg p-4">
                        <div class="text-xs uppercase tracking-wider text-slate-500 mb-1">Business name</div>
                        <div class="text-base text-white" x-text="state.business_name"></div>
                    </div>
                    <div class="bg-slate-950 border border-slate-800 rounded-lg p-4">
                        <div class="text-xs uppercase tracking-wider text-slate-500 mb-1">Owner</div>
                        <div class="text-base text-white"><span x-text="state.user_name"></span> · <span class="text-slate-400" x-text="state.user_email"></span></div>
                    </div>
                    <div class="bg-slate-950 border border-slate-800 rounded-lg p-4">
                        <div class="text-xs uppercase tracking-wider text-slate-500 mb-1">Tenant slug</div>
                        <code class="text-sm text-violet-300" x-text="state.business_slug"></code>
                        <p class="text-xs text-slate-500 mt-1">Used in your Telegram webhook URL. Can't be changed.</p>
                    </div>
                </div>
            </div>

            {{-- Step 2: Telegram Bot --}}
            <div x-show="step === 1">
                <h2 class="text-lg font-semibold text-white mb-1">Connect your Telegram bot</h2>
                <p class="text-sm text-slate-400 mb-5">
                    This is how you'll talk to your marketing system once it's live. Each business gets its own bot — you brand it however you like.
                </p>

                <ol class="space-y-3 text-sm text-slate-300 mb-5 list-decimal list-inside">
                    <li>Open Telegram and message <a href="https://t.me/BotFather" target="_blank" rel="noopener" class="text-violet-400 hover:underline">@BotFather</a> → send <code class="bg-slate-950 px-1 rounded">/newbot</code>.</li>
                    <li>Give it a name (e.g. <em x-text="state.business_name + ' Bot'"></em>) and a username ending in <code class="bg-slate-950 px-1 rounded">bot</code>.</li>
                    <li>BotFather replies with a token like <code class="bg-slate-950 px-1 rounded">123456789:AAFxxx…</code> — copy it.</li>
                    <li>DM <a href="https://t.me/userinfobot" target="_blank" rel="noopener" class="text-violet-400 hover:underline">@userinfobot</a> to find your own chat ID (just a number).</li>
                </ol>

                <div class="grid grid-cols-1 lg:grid-cols-3 gap-3 mb-4">
                    <div class="lg:col-span-2">
                        <label class="text-xs text-slate-400 mb-1 block">Bot token</label>
                        <input :type="bot.showToken ? 'text' : 'password'" x-model="bot.token"
                               placeholder="123456789:AAF..."
                               class="w-full bg-slate-950 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-violet-500">
                    </div>
                    <div>
                        <label class="text-xs text-slate-400 mb-1 block">Your Telegram chat ID</label>
                        <input type="text" x-model="bot.chatIds"
                               placeholder="123456789"
                               class="w-full bg-slate-950 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-violet-500">
                    </div>
                </div>

                <div class="flex gap-2 flex-wrap">
                    <button @click="connectBot()" :disabled="bot.busy || !bot.token"
                            class="px-4 py-2 bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center gap-2">
                        <span x-show="bot.busy" class="inline-block animate-spin">↻</span>
                        <span x-text="bot.busy ? 'Connecting…' : 'Connect bot'"></span>
                    </button>
                    <template x-if="state.steps?.bot">
                        <span class="px-3 py-2 bg-emerald-500/20 text-emerald-400 text-sm rounded-lg">✓ Bot connected</span>
                    </template>
                </div>
                <div x-show="bot.message" class="mt-3 text-xs rounded-lg px-3 py-2"
                     :class="bot.ok ? 'bg-emerald-500/10 text-emerald-400' : 'bg-red-500/10 text-red-400'">
                    <span x-text="(bot.ok ? '✓ ' : '✗ ') + bot.message"></span>
                </div>
            </div>

            {{-- Step 3: AI keys --}}
            <div x-show="step === 2">
                <h2 class="text-lg font-semibold text-white mb-1">AI keys</h2>
                <p class="text-sm text-slate-400 mb-5">
                    The system uses OpenAI and Anthropic to draft content. You can use the platform's shared keys (fastest), or bring your own (your own quota + billing).
                </p>

                <div class="bg-slate-950 border border-slate-800 rounded-lg p-4 mb-4">
                    <div class="flex items-center justify-between mb-1">
                        <span class="text-sm text-white">Platform default keys</span>
                        <span class="text-xs px-2 py-0.5 rounded"
                              :class="state.steps?.ai ? 'bg-emerald-500/20 text-emerald-400' : 'bg-amber-500/20 text-amber-400'"
                              x-text="state.steps?.ai ? 'Configured — you\'re good to go' : 'Not configured on this platform'"></span>
                    </div>
                    <p class="text-xs text-slate-500">Usage will count against the platform's quota. We'll add per-business billing in a future update.</p>
                </div>

                <details class="bg-slate-950 border border-slate-800 rounded-lg p-4">
                    <summary class="text-sm text-slate-300 cursor-pointer">I want to bring my own keys instead</summary>
                    <p class="text-xs text-slate-400 mt-3 mb-3">Override the platform default with your own. Stored encrypted, used only for your business.</p>
                    <a href="/dashboard/settings" target="_blank" class="text-sm text-violet-400 hover:underline">Open the AI Keys section in Settings →</a>
                </details>
            </div>

            {{-- Step 4: Social --}}
            <div x-show="step === 3">
                <h2 class="text-lg font-semibold text-white mb-1">Connect a social platform</h2>
                <p class="text-sm text-slate-400 mb-5">
                    To post anywhere, you'll need to connect at least one platform. Each one requires a quick developer-app setup (we link you through it) plus a one-click OAuth.
                </p>

                <div class="space-y-2 mb-5 text-sm">
                    <div class="bg-slate-950 border border-slate-800 rounded-lg px-4 py-3 flex items-center justify-between">
                        <span class="text-slate-300">Status:</span>
                        <span class="text-xs px-2 py-0.5 rounded"
                              :class="state.steps?.social ? 'bg-emerald-500/20 text-emerald-400' : 'bg-slate-700 text-slate-400'"
                              x-text="state.steps?.social ? 'At least one connected' : 'No platforms connected yet'"></span>
                    </div>
                </div>

                <a href="/dashboard/social" target="_blank"
                   class="inline-flex items-center gap-2 px-4 py-2 bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium rounded-lg transition">
                    Open the Social setup page →
                </a>
                <p class="text-xs text-slate-500 mt-3">Comes back to this wizard when you're done. You can also skip and connect later.</p>
            </div>

        </div>

        {{-- Footer nav --}}
        <div class="flex items-center justify-between">
            <div class="text-xs text-slate-500">
                <button @click="step = Math.max(0, step - 1)" :disabled="step === 0"
                        class="text-slate-400 hover:text-white disabled:opacity-30">← Back</button>
            </div>
            <div class="flex items-center gap-3">
                <button @click="finish(true)" class="text-xs text-slate-500 hover:text-slate-300">
                    Skip for now — I'll do this later
                </button>
                <template x-if="step < steps.length - 1">
                    <button @click="step = step + 1" class="px-4 py-2 bg-slate-800 hover:bg-slate-700 text-white text-sm rounded-lg transition">Next →</button>
                </template>
                <template x-if="step === steps.length - 1">
                    <button @click="finish(false)" :disabled="finishing"
                            class="px-4 py-2 bg-emerald-600 hover:bg-emerald-500 text-white text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center gap-2">
                        <span x-show="finishing" class="inline-block animate-spin">↻</span>
                        <span x-text="finishing ? 'Finishing…' : 'Done — open my dashboard'"></span>
                    </button>
                </template>
            </div>
        </div>

    </div>
</div>

<script>
function onboardingWizard() {
    return {
        step: 0,
        steps: [
            { key: 'business', label: 'Business' },
            { key: 'bot',      label: 'Telegram bot' },
            { key: 'ai',       label: 'AI keys' },
            { key: 'social',   label: 'Social' },
        ],
        state: { steps: {} },
        bot: { token: '', chatIds: '', busy: false, ok: false, message: '', showToken: false },
        finishing: false,

        async load() {
            try {
                this.state = await apiGet('/onboarding/state');
                if (this.state.onboarding_completed) {
                    window.location.href = '/dashboard';
                    return;
                }
                // Jump to the first incomplete step
                const idx = this.steps.findIndex(s => !this.state.steps?.[s.key]);
                this.step = idx === -1 ? this.steps.length - 1 : idx;
            } catch (e) {
                // Stay on step 0
            }
        },

        async connectBot() {
            this.bot.busy = true;
            this.bot.message = '';
            try {
                const chatIds = (this.bot.chatIds || '')
                    .split(',')
                    .map(s => parseInt(s.trim(), 10))
                    .filter(n => Number.isInteger(n) && n !== 0);

                const saveResp = await apiPost('/dashboard/api/telegram-bot', {
                    bot_token: this.bot.token,
                    allowed_chat_ids: chatIds,
                });
                // Register webhook in the same flow — one click = fully live
                await apiPost('/dashboard/api/telegram-bot/register-webhook');
                this.bot.ok = true;
                this.bot.message = 'Bot @' + (saveResp.bot_username || 'unknown') + ' connected and webhook registered.';
                this.bot.token = '';
                await this.load();
            } catch (e) {
                this.bot.ok = false;
                this.bot.message = e.message;
            }
            this.bot.busy = false;
        },

        async finish(skipping) {
            this.finishing = true;
            try {
                const r = await apiPost('/onboarding/complete', { skipping });
                window.location.href = r.redirect || '/dashboard';
            } catch (e) {
                alert('Could not finalize onboarding: ' + e.message);
                this.finishing = false;
            }
        },
    };
}
</script>
@endsection
