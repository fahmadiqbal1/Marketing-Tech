@extends('layouts.app')
@section('title', 'Settings')
@section('subtitle', 'Configure AI platforms, system preferences, and integrations')

@section('content')
<div x-data="settingsApp()" x-init="init()" x-cloak>

    {{-- ── Unsaved changes sticky banner ──────────────────────────────── --}}
    <div x-show="hasChanges" x-cloak
         x-transition:enter="transition ease-out duration-200"
         x-transition:enter-start="opacity-0 translate-y-2"
         x-transition:enter-end="opacity-100 translate-y-0"
         x-transition:leave="transition ease-in duration-150"
         x-transition:leave-start="opacity-100 translate-y-0"
         x-transition:leave-end="opacity-0 translate-y-2"
         class="fixed bottom-6 left-1/2 -translate-x-1/2 z-50 flex items-center gap-4 px-5 py-3 rounded-xl bg-amber-500/20 border border-amber-500/40 shadow-2xl text-sm backdrop-blur-sm">
        <span class="text-amber-300 font-medium">You have unsaved changes</span>
        <button @click="saveSysSettings()"
                class="px-3 py-1.5 bg-amber-500 hover:bg-amber-400 text-slate-900 text-xs font-bold rounded-lg transition-colors">
            Save Now
        </button>
        <button @click="discardChanges()"
                class="px-3 py-1.5 border border-amber-500/50 text-amber-400 hover:text-amber-300 text-xs rounded-lg transition-colors">
            Discard
        </button>
    </div>

    {{-- ── AI Platforms ─────────────────────────────────────────────── --}}
    <h2 class="text-sm font-semibold text-slate-400 uppercase tracking-wider mb-4">AI Platforms</h2>
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-8">

        {{-- OpenAI --}}
        <div class="stat-card" :class="config.openai_configured ? 'border-emerald-500/30' : 'border-slate-700/50'">
            <div class="flex items-center justify-between mb-4">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-lg bg-emerald-500/10 flex items-center justify-center">
                        <svg class="w-5 h-5 text-emerald-400" fill="currentColor" viewBox="0 0 24 24"><path d="M22.282 9.821a5.985 5.985 0 0 0-.516-4.91 6.046 6.046 0 0 0-6.51-2.9A6.065 6.065 0 0 0 4.981 4.18a5.985 5.985 0 0 0-3.998 2.9 6.046 6.046 0 0 0 .743 7.097 5.98 5.98 0 0 0 .51 4.911 6.051 6.051 0 0 0 6.515 2.9A5.985 5.985 0 0 0 13.26 24a6.056 6.056 0 0 0 5.772-4.206 5.99 5.99 0 0 0 3.997-2.9 6.056 6.056 0 0 0-.747-7.073zM13.26 22.43a4.476 4.476 0 0 1-2.876-1.04l.141-.081 4.779-2.758a.795.795 0 0 0 .392-.681v-6.737l2.02 1.168a.071.071 0 0 1 .038.052v5.583a4.504 4.504 0 0 1-4.494 4.494zM3.6 18.304a4.47 4.47 0 0 1-.535-3.014l.142.085 4.783 2.759a.771.771 0 0 0 .78 0l5.843-3.369v2.332a.08.08 0 0 1-.033.062L9.74 19.95a4.5 4.5 0 0 1-6.14-1.646zM2.34 7.896a4.485 4.485 0 0 1 2.366-1.973V11.6a.766.766 0 0 0 .388.676l5.815 3.355-2.02 1.168a.076.076 0 0 1-.071 0l-4.83-2.786A4.504 4.504 0 0 1 2.34 7.872zm16.597 3.855l-5.843-3.369 2.02-1.168a.076.076 0 0 1 .071 0l4.83 2.791a4.494 4.494 0 0 1-.676 8.105v-5.678a.79.79 0 0 0-.402-.681zm2.01-3.023l-.141-.085-4.774-2.782a.776.776 0 0 0-.785 0L9.409 9.23V6.897a.066.066 0 0 1 .028-.061l4.83-2.787a4.5 4.5 0 0 1 6.68 4.66zm-12.64 4.135l-2.02-1.164a.08.08 0 0 1-.038-.057V6.075a4.5 4.5 0 0 1 7.375-3.453l-.142.08L8.704 5.46a.795.795 0 0 0-.393.681zm1.097-2.365l2.602-1.5 2.607 1.5v2.999l-2.597 1.5-2.607-1.5z"/></svg>
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-white">OpenAI</p>
                        <p class="text-xs text-slate-500">GPT-4o, Embeddings</p>
                    </div>
                </div>
                <span class="badge text-xs"
                      :class="providerStatus('openai').classes"
                      x-text="providerStatus('openai').label"></span>
            </div>
            <div class="space-y-3">
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">API Key</label>
                    <div class="relative">
                        <input :type="showKey.openai ? 'text' : 'password'" x-model="forms.openai.api_key"
                               @input="fieldErrors.openai_key = ''"
                               placeholder="sk-..."
                               class="w-full bg-slate-900 border rounded-lg px-3 py-2 pr-9 text-sm text-white placeholder-slate-600 focus:outline-none transition"
                               :class="fieldErrors.openai_key ? 'border-red-500 focus:border-red-400' : 'border-slate-700 focus:border-emerald-500'">
                        <button type="button" @click="showKey.openai = !showKey.openai"
                                class="absolute right-2.5 top-2.5 text-slate-500 hover:text-slate-300 transition-colors">
                            <svg x-show="!showKey.openai" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            <svg x-show="showKey.openai" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/></svg>
                        </button>
                    </div>
                    <p x-show="fieldErrors.openai_key" class="text-xs text-red-400 mt-1" x-text="fieldErrors.openai_key"></p>
                </div>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Default Model</label>
                    <select x-model="forms.openai.model"
                            class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white focus:outline-none focus:border-emerald-500">
                        <option value="gpt-4o">gpt-4o (Recommended)</option>
                        <option value="gpt-4o-mini">gpt-4o-mini (Fast)</option>
                        <option value="gpt-4-turbo">gpt-4-turbo</option>
                    </select>
                </div>
                <div class="flex gap-2">
                    <button @click="savePlatform('openai')" :disabled="saving.openai"
                            class="flex-1 py-2 bg-emerald-600/80 hover:bg-emerald-600 text-white text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center justify-center gap-2">
                        <span x-show="saving.openai" class="inline-block animate-spin text-sm">↻</span>
                        <span x-text="saving.openai ? 'Saving...' : 'Save Config'"></span>
                    </button>
                    <button @click="testConnection('openai')" :disabled="testing.openai"
                            class="px-3 py-2 border border-emerald-500/40 text-emerald-400 text-sm rounded-lg hover:bg-emerald-500/10 transition disabled:opacity-50"
                            title="Test connection">
                        <span x-show="!testing.openai">⚡</span>
                        <span x-show="testing.openai" class="inline-block animate-spin">↻</span>
                    </button>
                </div>
                <div x-show="testResult.openai" class="text-xs rounded-lg px-3 py-2 mt-1"
                     :class="testResult.openai?.success ? 'bg-emerald-500/10 text-emerald-400' : 'bg-red-500/10 text-red-400'">
                    <span x-text="(testResult.openai?.success ? '✓ ' : '✗ ') + (testResult.openai?.message || '') + (testResult.openai?.latency_ms ? ' (' + testResult.openai.latency_ms + 'ms)' : '')"></span>
                </div>
            </div>
        </div>

        {{-- Anthropic --}}
        <div class="stat-card" :class="config.anthropic_configured ? 'border-violet-500/30' : 'border-slate-700/50'">
            <div class="flex items-center justify-between mb-4">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-lg bg-violet-500/10 flex items-center justify-center">
                        <svg class="w-5 h-5 text-violet-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-white">Anthropic</p>
                        <p class="text-xs text-slate-500">Claude Opus / Haiku</p>
                    </div>
                </div>
                <span class="badge text-xs"
                      :class="providerStatus('anthropic').classes"
                      x-text="providerStatus('anthropic').label"></span>
            </div>
            <div class="space-y-3">
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">API Key</label>
                    <div class="relative">
                        <input :type="showKey.anthropic ? 'text' : 'password'" x-model="forms.anthropic.api_key"
                               @input="fieldErrors.anthropic_key = ''"
                               placeholder="sk-ant-..."
                               class="w-full bg-slate-900 border rounded-lg px-3 py-2 pr-9 text-sm text-white placeholder-slate-600 focus:outline-none transition"
                               :class="fieldErrors.anthropic_key ? 'border-red-500 focus:border-red-400' : 'border-slate-700 focus:border-violet-500'">
                        <button type="button" @click="showKey.anthropic = !showKey.anthropic"
                                class="absolute right-2.5 top-2.5 text-slate-500 hover:text-slate-300 transition-colors">
                            <svg x-show="!showKey.anthropic" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            <svg x-show="showKey.anthropic" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/></svg>
                        </button>
                    </div>
                    <p x-show="fieldErrors.anthropic_key" class="text-xs text-red-400 mt-1" x-text="fieldErrors.anthropic_key"></p>
                </div>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Default Model</label>
                    <select x-model="forms.anthropic.model"
                            class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white focus:outline-none focus:border-violet-500">
                        <option value="claude-opus-4-5">claude-opus-4-5 (Best)</option>
                        <option value="claude-haiku-4-5-20251001">claude-haiku-4-5 (Fast)</option>
                        <option value="claude-sonnet-4-6">claude-sonnet-4-6</option>
                    </select>
                </div>
                <div class="flex gap-2">
                    <button @click="savePlatform('anthropic')" :disabled="saving.anthropic"
                            class="flex-1 py-2 bg-violet-600/80 hover:bg-violet-600 text-white text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center justify-center gap-2">
                        <span x-show="saving.anthropic" class="inline-block animate-spin text-sm">↻</span>
                        <span x-text="saving.anthropic ? 'Saving...' : 'Save Config'"></span>
                    </button>
                    <button @click="testConnection('anthropic')" :disabled="testing.anthropic"
                            class="px-3 py-2 border border-violet-500/40 text-violet-400 text-sm rounded-lg hover:bg-violet-500/10 transition disabled:opacity-50"
                            title="Test connection">
                        <span x-show="!testing.anthropic">⚡</span>
                        <span x-show="testing.anthropic" class="inline-block animate-spin">↻</span>
                    </button>
                </div>
                <div x-show="testResult.anthropic" class="text-xs rounded-lg px-3 py-2 mt-1"
                     :class="testResult.anthropic?.success ? 'bg-emerald-500/10 text-emerald-400' : 'bg-red-500/10 text-red-400'">
                    <span x-text="(testResult.anthropic?.success ? '✓ ' : '✗ ') + (testResult.anthropic?.message || '') + (testResult.anthropic?.latency_ms ? ' (' + testResult.anthropic.latency_ms + 'ms)' : '')"></span>
                </div>
            </div>
        </div>

        {{-- Gemini --}}
        <div class="stat-card" :class="config.gemini_configured ? 'border-blue-500/30' : 'border-slate-700/50'">
            <div class="flex items-center justify-between mb-4">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-lg bg-blue-500/10 flex items-center justify-center">
                        <svg class="w-5 h-5 text-blue-400" fill="currentColor" viewBox="0 0 24 24"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 14H9V8h2v8zm4 0h-2V8h2v8z"/></svg>
                    </div>
                    <div>
                        <p class="text-sm font-semibold text-white">Google Gemini</p>
                        <p class="text-xs text-slate-500">Gemini 1.5 / 2.0</p>
                    </div>
                </div>
                <span class="badge text-xs"
                      :class="providerStatus('gemini').classes"
                      x-text="providerStatus('gemini').label"></span>
            </div>
            <div class="space-y-3">
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">API Key</label>
                    <div class="relative">
                        <input :type="showKey.gemini ? 'text' : 'password'" x-model="forms.gemini.api_key"
                               @input="fieldErrors.gemini_key = ''"
                               placeholder="AIza..."
                               class="w-full bg-slate-900 border rounded-lg px-3 py-2 pr-9 text-sm text-white placeholder-slate-600 focus:outline-none transition"
                               :class="fieldErrors.gemini_key ? 'border-red-500 focus:border-red-400' : 'border-slate-700 focus:border-blue-500'">
                        <button type="button" @click="showKey.gemini = !showKey.gemini"
                                class="absolute right-2.5 top-2.5 text-slate-500 hover:text-slate-300 transition-colors">
                            <svg x-show="!showKey.gemini" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            <svg x-show="showKey.gemini" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l3.59 3.59m0 0A9.953 9.953 0 0112 5c4.478 0 8.268 2.943 9.543 7a10.025 10.025 0 01-4.132 5.411m0 0L21 21"/></svg>
                        </button>
                    </div>
                    <p x-show="fieldErrors.gemini_key" class="text-xs text-red-400 mt-1" x-text="fieldErrors.gemini_key"></p>
                </div>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Default Model</label>
                    <select x-model="forms.gemini.model"
                            class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white focus:outline-none focus:border-blue-500">
                        <option value="gemini-2.0-flash">gemini-2.0-flash (Recommended)</option>
                        <option value="gemini-1.5-pro">gemini-1.5-pro (Powerful)</option>
                        <option value="gemini-1.5-flash">gemini-1.5-flash (Fast)</option>
                    </select>
                </div>
                <div class="flex gap-2">
                    <button @click="savePlatform('gemini')" :disabled="saving.gemini"
                            class="flex-1 py-2 bg-blue-600/80 hover:bg-blue-600 text-white text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center justify-center gap-2">
                        <span x-show="saving.gemini" class="inline-block animate-spin text-sm">↻</span>
                        <span x-text="saving.gemini ? 'Saving...' : 'Save Config'"></span>
                    </button>
                    <button @click="testConnection('gemini')" :disabled="testing.gemini"
                            class="px-3 py-2 border border-blue-500/40 text-blue-400 text-sm rounded-lg hover:bg-blue-500/10 transition disabled:opacity-50"
                            title="Test connection">
                        <span x-show="!testing.gemini">⚡</span>
                        <span x-show="testing.gemini" class="inline-block animate-spin">↻</span>
                    </button>
                </div>
                <div x-show="testResult.gemini" class="text-xs rounded-lg px-3 py-2 mt-1"
                     :class="testResult.gemini?.success ? 'bg-emerald-500/10 text-emerald-400' : 'bg-red-500/10 text-red-400'">
                    <span x-text="(testResult.gemini?.success ? '✓ ' : '✗ ') + (testResult.gemini?.message || '') + (testResult.gemini?.latency_ms ? ' (' + testResult.gemini.latency_ms + 'ms)' : '')"></span>
                </div>
            </div>
        </div>

    </div>

    {{-- Local media services — self-hosted OmniVoice (TTS) + OpenMontage (video). No
         third-party API keys: OmniVoice runs on this VPS, OpenMontage is an installed
         pipeline. Replaces the old ElevenLabs / Replicate cards. --}}
    <div class="stat-card mt-6" :class="sysForm.VIDEO_GEN_ENABLED === 'true' || sysForm.OMNIVOICE_BASE_URL ? 'border-teal-500/30' : 'border-slate-700/50'">
        <div class="flex items-center justify-between mb-4">
            <div class="flex items-center gap-3">
                <div class="w-9 h-9 rounded-lg bg-teal-500/10 flex items-center justify-center">
                    <svg class="w-5 h-5 text-teal-400" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11a7 7 0 01-14 0m7 7v4m-4 0h8m-4-4a4 4 0 004-4V5a4 4 0 00-8 0v9a4 4 0 004 4z"/></svg>
                </div>
                <div>
                    <p class="text-sm font-semibold text-white">Local media services</p>
                    <p class="text-xs text-slate-500">OmniVoice (voiceover) + OpenMontage (video) — self-hosted, no third-party API keys</p>
                </div>
            </div>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="space-y-3">
                <p class="text-xs font-semibold text-slate-400 uppercase tracking-wide">OmniVoice (TTS)</p>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Base URL</label>
                    <input type="text" x-model="sysForm.OMNIVOICE_BASE_URL" @input="markChanged()"
                           placeholder="http://127.0.0.1:3900"
                           class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-teal-500 transition">
                    <p class="text-xs text-slate-500 mt-1">Where the OmniVoice container listens (docker-compose.omnivoice.yml). Voiceovers are skipped gracefully if unreachable.</p>
                </div>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Remote-backend token (optional)</label>
                    <div class="relative">
                        <input :type="showKey.omnivoice ? 'text' : 'password'" x-model="sysForm.OMNIVOICE_TOKEN" @input="markChanged()"
                               placeholder="leave blank for local (no auth)"
                               class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 pr-9 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-teal-500 transition">
                        <button type="button" @click="showKey.omnivoice = !showKey.omnivoice"
                                class="absolute right-2.5 top-2.5 text-slate-500 hover:text-slate-300 transition-colors">👁</button>
                    </div>
                    <p class="text-xs text-slate-500 mt-1">Only needed for a remote/bearer-auth OmniVoice deployment — the local container needs no key. Saved with System Settings below.</p>
                </div>
                <button @click="testConnection('omnivoice')" :disabled="testing.omnivoice"
                        class="px-3 py-2 border border-teal-500/40 text-teal-400 text-sm rounded-lg hover:bg-teal-500/10 transition disabled:opacity-50"
                        title="Test connection">
                    <span x-show="!testing.omnivoice">⚡ Test connection</span>
                    <span x-show="testing.omnivoice" class="inline-block animate-spin">↻</span>
                </button>
                <div x-show="testResult.omnivoice" class="text-xs rounded-lg px-3 py-2 mt-1"
                     :class="testResult.omnivoice?.success ? 'bg-emerald-500/10 text-emerald-400' : 'bg-red-500/10 text-red-400'">
                    <span x-text="(testResult.omnivoice?.success ? '✓ ' : '✗ ') + (testResult.omnivoice?.message || '') + (testResult.omnivoice?.latency_ms ? ' (' + testResult.omnivoice.latency_ms + 'ms)' : '')"></span>
                </div>
            </div>
            <div class="space-y-3">
                <p class="text-xs font-semibold text-slate-400 uppercase tracking-wide">OpenMontage (video)</p>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Video generation</label>
                    <select x-model="sysForm.VIDEO_GEN_ENABLED" @change="markChanged()"
                            class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white focus:outline-none focus:border-teal-500">
                        <option value="false">Disabled</option>
                        <option value="true">Enabled</option>
                    </select>
                    <p class="text-xs text-slate-500 mt-1">OpenMontage is an installed pipeline (deploy/install-media-services.sh), not a hosted API — it produces a production brief for an agent-driven render, not an instant mp4. Uses your OpenAI key for images/TTS.</p>
                </div>
                <p class="text-xs text-slate-500">All three fields on this card save with the <span class="text-teal-400">System Settings</span> button below.</p>
            </div>
        </div>
    </div>

    {{-- ── Agent Model Assignments ──────────────────────────────────── --}}
    <h2 class="text-sm font-semibold text-slate-400 uppercase tracking-wider mb-4">Agent Model Assignments</h2>
    <div class="stat-card mb-8">
        <p class="text-xs text-slate-500 mb-4">Each agent is pre-assigned a provider and model. Visit the <a href="/dashboard/pipeline" class="text-brand-400 hover:text-brand-300">Agent Pipeline</a> page to edit system prompts.</p>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-xs text-slate-500 uppercase border-b border-slate-800">
                        <th class="pb-2 text-left pr-4">Agent</th>
                        <th class="pb-2 text-left pr-4">Provider</th>
                        <th class="pb-2 text-left pr-4">Model</th>
                        <th class="pb-2 text-left pr-4">Queue</th>
                        <th class="pb-2 text-left">Max Steps</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="agent in agents" :key="agent.name">
                        <tr class="border-b border-slate-800/50">
                            <td class="py-2.5 pr-4 font-medium text-white capitalize" x-text="agent.name"></td>
                            <td class="py-2.5 pr-4">
                                <span class="badge text-xs"
                                      :class="{
                                          'bg-violet-500/20 text-violet-400 border border-violet-500/30': agent.provider === 'anthropic',
                                          'bg-emerald-500/20 text-emerald-400 border border-emerald-500/30': agent.provider === 'openai',
                                          'bg-blue-500/20 text-blue-400 border border-blue-500/30': agent.provider === 'gemini',
                                      }"
                                      x-text="agent.provider"></span>
                            </td>
                            <td class="py-2.5 pr-4 text-slate-300 font-mono text-xs" x-text="agent.model"></td>
                            <td class="py-2.5 pr-4 text-slate-400 text-xs" x-text="agent.queue"></td>
                            <td class="py-2.5 text-slate-400 text-xs" x-text="agent.max_steps + ' steps'"></td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>

    {{-- ── Custom AI Platforms ──────────────────────────────────────── --}}
    <h2 class="text-sm font-semibold text-slate-400 uppercase tracking-wider mb-4">Custom AI Platforms</h2>
    <div class="stat-card mb-8">
        <p class="text-xs text-slate-500 mb-4">Connect any OpenAI-compatible API endpoint (local models, Together.ai, Fireworks, etc.). On failure, agents automatically fall back to the default built-in provider.</p>

        {{-- Existing platforms list --}}
        <div x-show="customPlatforms.length > 0" class="mb-4 space-y-2">
            <template x-for="p in customPlatforms" :key="p.id">
                <div class="flex items-center justify-between px-3 py-2.5 bg-slate-800/60 border border-slate-700/50 rounded-lg">
                    <div class="flex items-center gap-3">
                        <div class="w-2 h-2 rounded-full" :class="p.configured ? 'bg-emerald-400' : 'bg-slate-600'"></div>
                        <div>
                            <p class="text-sm font-medium text-white" x-text="p.name"></p>
                            <p class="text-xs text-slate-500 font-mono" x-text="p.api_base_url + ' · ' + p.default_model"></p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="badge text-xs" :class="p.configured ? 'bg-emerald-500/20 text-emerald-400 border border-emerald-500/30' : 'bg-slate-700 text-slate-400 border border-slate-600'"
                              x-text="p.configured ? 'Key Set' : 'No Key'"></span>
                        <button @click="deleteCustomPlatform(p.id)"
                                class="p-1.5 text-slate-500 hover:text-red-400 hover:bg-red-500/10 rounded-lg transition">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                        </button>
                    </div>
                </div>
            </template>
        </div>

        {{-- Add new custom platform form --}}
        <div x-show="!showAddCustomPlatform">
            <button @click="showAddCustomPlatform = true"
                    class="px-4 py-2 border border-slate-700 text-slate-400 hover:text-white hover:border-slate-500 text-sm rounded-lg transition flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                Add Custom Platform
            </button>
        </div>

        <div x-show="showAddCustomPlatform" class="border border-slate-700/60 rounded-lg p-4 space-y-3">
            <p class="text-xs font-semibold text-slate-300 uppercase">New Custom Platform</p>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Platform Name <span class="text-red-400">*</span></label>
                    <input type="text" x-model="customForm.name" @input="customPlatformError = ''" placeholder="e.g. Together AI"
                           class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition">
                </div>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Website (optional)</label>
                    <input type="url" x-model="customForm.website_url" placeholder="https://together.ai"
                           class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition">
                </div>
            </div>
            <div>
                <label class="text-xs text-slate-400 mb-1 block">API Base URL <span class="text-red-400">*</span></label>
                <input type="url" x-model="customForm.api_base_url" placeholder="https://api.together.xyz/v1"
                       class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition">
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Default Model <span class="text-red-400">*</span></label>
                    <input type="text" x-model="customForm.default_model" placeholder="meta-llama/Llama-3-8b-chat-hf"
                           class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition">
                </div>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">API Key <span class="text-red-400">*</span></label>
                    <input type="password" x-model="customForm.api_key" @input="customPlatformError = ''" placeholder="gsk_…" autocomplete="off"
                           class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition font-mono">
                    <p class="text-[11px] text-slate-500 mt-1">Paste the platform's API key — stored encrypted.</p>
                </div>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Auth Type</label>
                    <select x-model="customForm.auth_type"
                            class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white focus:outline-none focus:border-brand-500">
                        <option value="bearer">Bearer Token</option>
                        <option value="x-api-key">Custom Header</option>
                    </select>
                </div>
                <div x-show="customForm.auth_type === 'x-api-key'">
                    <label class="text-xs text-slate-400 mb-1 block">Header Name</label>
                    <input type="text" x-model="customForm.auth_header" placeholder="X-API-Key"
                           class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition">
                </div>
            </div>
            <div class="flex gap-3">
                <button @click="showAddCustomPlatform = false; customForm = { name:'', website_url:'', api_base_url:'', default_model:'', api_key:'', auth_type:'bearer', auth_header:'' }"
                        class="px-3 py-2 border border-slate-700 text-slate-400 text-sm rounded-lg hover:border-slate-500 hover:text-white transition">Cancel</button>
                <button @click="addCustomPlatform()" :disabled="saving.customPlatform"
                        class="px-4 py-2 bg-brand-600/80 hover:bg-brand-600 text-white text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center gap-2">
                    <span x-show="saving.customPlatform" class="inline-block animate-spin text-sm">↻</span>
                    <span x-text="saving.customPlatform ? 'Adding...' : 'Add Platform'"></span>
                </button>
            </div>
            <div x-show="customPlatformError" class="text-xs text-red-400 mt-1" x-text="customPlatformError"></div>
        </div>
    </div>

    {{-- ── MCP Servers ─────────────────────────────────────────────── --}}
    <h2 class="text-sm font-semibold text-slate-400 uppercase tracking-wider mb-4">MCP Servers</h2>
    <div class="stat-card mb-8">
        <p class="text-xs text-slate-500 mb-4">Connect Model Context Protocol (MCP) servers to give agents access to additional tools. SSE/HTTP servers are auto-discovered and their tools are ingested into the knowledge base.</p>

        {{-- Server list --}}
        <div x-show="mcpServers.length > 0" class="mb-4 space-y-2">
            <template x-for="s in mcpServers" :key="s.id">
                <div class="flex items-center justify-between px-3 py-2.5 bg-slate-800/60 border border-slate-700/50 rounded-lg">
                    <div class="flex items-center gap-3">
                        <div class="w-2 h-2 rounded-full" :class="s.is_active ? 'bg-emerald-400' : 'bg-slate-600'"></div>
                        <div>
                            <p class="text-sm font-medium text-white" x-text="s.name"></p>
                            <p class="text-xs text-slate-500 font-mono" x-text="(s.url || s.command || '—') + ' · ' + (s.capabilities?.length ?? 0) + ' tools'"></p>
                        </div>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="badge text-xs px-2 py-0.5 rounded"
                              :class="s.transport === 'stdio' ? 'bg-slate-700 text-slate-400 border border-slate-600' : 'bg-violet-500/20 text-violet-400 border border-violet-500/30'"
                              x-text="s.transport"></span>
                        <span x-show="s.last_synced_at" class="text-xs text-slate-500" x-text="'synced ' + (s.last_synced_at ? new Date(s.last_synced_at).toLocaleDateString() : '')"></span>
                        <button @click="deleteMcpServer(s.id)"
                                class="p-1.5 text-slate-500 hover:text-red-400 hover:bg-red-500/10 rounded-lg transition">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                        </button>
                    </div>
                </div>
            </template>
        </div>

        {{-- Add form toggle --}}
        <div x-show="!showMcpForm">
            <button @click="showMcpForm = true"
                    class="px-4 py-2 border border-slate-700 text-slate-400 hover:text-white hover:border-slate-500 text-sm rounded-lg transition flex items-center gap-2">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                Add MCP Server
            </button>
        </div>

        <div x-show="showMcpForm" class="border border-slate-700/60 rounded-lg p-4 space-y-3">
            <p class="text-xs font-semibold text-slate-300 uppercase">New MCP Server</p>
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Name <span class="text-red-400">*</span></label>
                    <input type="text" x-model="newMcp.name" placeholder="e.g. Filesystem Tools"
                           class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition">
                </div>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Transport <span class="text-red-400">*</span></label>
                    <select x-model="newMcp.transport"
                            class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white focus:outline-none focus:border-brand-500">
                        <option value="sse">SSE</option>
                        <option value="http">HTTP</option>
                        <option value="stdio">stdio</option>
                    </select>
                </div>
            </div>
            <div x-show="newMcp.transport !== 'stdio'">
                <label class="text-xs text-slate-400 mb-1 block">Server URL <span class="text-red-400">*</span></label>
                <input type="url" x-model="newMcp.url" placeholder="https://mcp.example.com"
                       class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition">
            </div>
            <div x-show="newMcp.transport === 'stdio'">
                <label class="text-xs text-slate-400 mb-1 block">Command <span class="text-red-400">*</span></label>
                <input type="text" x-model="newMcp.command" placeholder="npx @modelcontextprotocol/server-filesystem"
                       class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition font-mono">
            </div>
            <div x-show="mcpError" class="text-xs text-red-400" x-text="mcpError"></div>
            <div class="flex gap-3">
                <button @click="showMcpForm = false; newMcp = {name:'',transport:'sse',command:'',url:''}; mcpError = ''"
                        class="px-3 py-2 border border-slate-700 text-slate-400 text-sm rounded-lg hover:border-slate-500 hover:text-white transition">Cancel</button>
                <button @click="addMcpServer()" :disabled="saving.mcp"
                        class="px-4 py-2 bg-brand-600/80 hover:bg-brand-600 text-white text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center gap-2">
                    <span x-show="saving.mcp" class="inline-block animate-spin text-sm">↻</span>
                    <span x-text="saving.mcp ? 'Connecting...' : 'Connect Server'"></span>
                </button>
            </div>
        </div>
    </div>

    {{-- ── Telegram Bot (per-business, fully live) ──────────────────── --}}
    <h2 class="text-sm font-semibold text-slate-400 uppercase tracking-wider mb-4">Telegram Bot</h2>
    <div class="stat-card mb-8" x-data="telegramBotPanel()" x-init="load()">
        {{-- Status row --}}
        <div class="flex flex-wrap items-center gap-2 mb-4 text-xs">
            <template x-if="loading">
                <span class="text-slate-500">Loading…</span>
            </template>
            <template x-if="!loading && !status.has_token">
                <span class="bg-slate-700 text-slate-300 px-2 py-0.5 rounded">Not configured</span>
            </template>
            <template x-if="!loading && status.has_token && !status.webhook_registered">
                <span class="bg-amber-500/20 text-amber-400 px-2 py-0.5 rounded">Token saved — webhook not registered</span>
            </template>
            <template x-if="!loading && status.has_token && status.webhook_registered">
                <span class="bg-emerald-500/20 text-emerald-400 px-2 py-0.5 rounded">Live · @<span x-text="status.bot_username || 'unknown'"></span></span>
            </template>
            <template x-if="status.webhook_last_error">
                <span class="bg-red-500/20 text-red-400 px-2 py-0.5 rounded" x-text="'Last error: ' + status.webhook_last_error"></span>
            </template>
        </div>

        {{-- Step 1: token --}}
        <p class="text-xs text-slate-400 mb-3">
            1. Open Telegram, message <a href="https://t.me/BotFather" target="_blank" rel="noopener" class="text-violet-400 hover:underline">@BotFather</a> →
            <code class="bg-slate-900 px-1 rounded">/newbot</code> → name your bot → it gives you a token like <code class="bg-slate-900 px-1 rounded">123:AAF…</code>.
            Paste that here.
        </p>
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-4">
            <div class="lg:col-span-2">
                <label class="text-xs text-slate-400 mb-1 block">Bot Token</label>
                <div class="relative">
                    <input :type="showToken ? 'text' : 'password'" x-model="form.bot_token"
                           placeholder="123456789:AAF..."
                           class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 pr-9 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition">
                    <button type="button" @click="showToken = !showToken"
                            class="absolute right-2.5 top-2.5 text-slate-500 hover:text-slate-300 transition-colors">
                        <span x-show="!showToken">👁</span>
                        <span x-show="showToken">🙈</span>
                    </button>
                </div>
            </div>
            <div>
                <label class="text-xs text-slate-400 mb-1 block">Allowed Chat IDs <span class="text-slate-600">(comma-separated)</span></label>
                <input type="text" x-model="allowedChatIdsRaw"
                       placeholder="123456789, 987654321"
                       class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white placeholder-slate-600 focus:outline-none focus:border-brand-500 transition">
                <p class="text-xs text-slate-500 mt-1">DM <a href="https://t.me/userinfobot" target="_blank" rel="noopener" class="text-violet-400 hover:underline">@userinfobot</a> to find yours.</p>
            </div>
        </div>
        <div class="flex gap-2 flex-wrap mb-4">
            <button @click="save()" :disabled="busy.save || !form.bot_token"
                    class="px-4 py-2 bg-violet-600 hover:bg-violet-500 text-white text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center gap-2">
                <span x-show="busy.save" class="inline-block animate-spin text-sm">↻</span>
                <span x-text="busy.save ? 'Verifying with Telegram…' : (status.has_token ? 'Update token' : 'Save & verify')"></span>
            </button>
            <button @click="register()" :disabled="busy.register || !status.has_token"
                    class="px-4 py-2 border border-violet-500/40 text-violet-300 hover:bg-violet-500/10 text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center gap-2">
                <span x-show="busy.register" class="inline-block animate-spin text-sm">↻</span>
                <span x-text="busy.register ? 'Registering…' : (status.webhook_registered ? 'Re-register webhook' : 'Register webhook')"></span>
            </button>
            <button @click="test()" :disabled="busy.test || !status.has_token || !status.allowed_chat_ids?.length"
                    class="px-4 py-2 border border-slate-600 hover:border-slate-500 text-slate-200 text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center gap-2"
                    :title="!status.allowed_chat_ids?.length ? 'Save at least one allowed chat ID first' : 'Send a test message'">
                <span x-show="busy.test" class="inline-block animate-spin text-sm">↻</span>
                <span x-text="busy.test ? 'Sending…' : 'Send test message'"></span>
            </button>
            <button @click="disconnect()" :disabled="busy.disconnect || !status.has_token"
                    class="px-3 py-2 border border-red-500/30 text-red-400 hover:bg-red-500/10 text-xs rounded-lg transition disabled:opacity-50">
                Disconnect
            </button>
        </div>

        {{-- Step 2: link your chat via pairing code (recommended over pasting a chat ID) --}}
        <div x-show="status.has_token" class="bg-slate-900/60 rounded-lg p-3 mb-3">
            <p class="text-xs text-slate-400 mb-2">
                2. Easiest way to link your chat: generate a code here, then message your bot on Telegram:
                <code class="bg-slate-900 px-1 rounded">/pair YOUR-CODE</code>. No need to look up a numeric chat ID.
            </p>
            <div class="flex items-center gap-3 flex-wrap">
                <button @click="generatePairingCode()" :disabled="busy.pair"
                        class="px-3 py-2 border border-violet-500/40 text-violet-300 hover:bg-violet-500/10 text-xs font-medium rounded-lg transition disabled:opacity-50 flex items-center gap-2">
                    <span x-show="busy.pair" class="inline-block animate-spin text-sm">↻</span>
                    <span x-text="pairingCode ? 'Generate new code' : 'Generate pairing code'"></span>
                </button>
                <template x-if="pairingCode">
                    <div class="text-xs">
                        <span class="text-slate-400">Send to your bot:</span>
                        <code class="bg-slate-900 px-2 py-1 rounded text-emerald-400 font-mono ml-1">/pair <span x-text="pairingCode"></span></code>
                        <span class="text-slate-500 ml-2" x-text="'expires in ' + pairingMinutesLeft() + ' min'"></span>
                    </div>
                </template>
                <template x-if="!pairingCode && status.pairing_code_expires_at">
                    <span class="text-xs text-amber-400" x-text="'A code is already active (expires in ' + pairingMinutesLeft() + ' min) — check your dashboard session or generate a new one.'"></span>
                </template>
            </div>
        </div>

        {{-- Webhook URL — read-only, copy-to-clipboard --}}
        <div x-show="status.expected_webhook_url" class="bg-slate-900/60 rounded-lg p-3 mb-3">
            <div class="flex items-center justify-between mb-1">
                <span class="text-xs uppercase tracking-wider text-slate-500">Your webhook URL (set automatically)</span>
                <button @click="copyWebhookUrl()" class="text-xs text-violet-400 hover:text-violet-300">
                    <span x-show="!copied">Copy</span><span x-show="copied">✓ Copied</span>
                </button>
            </div>
            <code class="block text-xs text-slate-300 break-all" x-text="status.expected_webhook_url"></code>
            <p x-show="status.webhook_current_url && status.webhook_current_url !== status.expected_webhook_url"
               class="text-xs text-amber-400 mt-2">
                Telegram currently points at: <code x-text="status.webhook_current_url"></code>. Click "Re-register webhook" to fix.
            </p>
        </div>

        {{-- Inline result message (success or error from last action) --}}
        <div x-show="message" class="text-xs rounded-lg px-3 py-2"
             :class="messageOk ? 'bg-emerald-500/10 text-emerald-400' : 'bg-red-500/10 text-red-400'">
            <span x-text="(messageOk ? '✓ ' : '✗ ') + message"></span>
        </div>
    </div>

    {{-- ── Email (SMTP) + Payments ──────────────────────────────────── --}}
    <div x-data="integrationsPanel()" x-init="load()">
        <h2 class="text-sm font-semibold text-slate-400 uppercase tracking-wider mb-4">Email (SMTP)</h2>
        <div class="stat-card mb-8">
            <div x-show="msg" :class="ok ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-200' : 'border-orange-500/30 bg-orange-500/10 text-orange-200'" class="mb-3 rounded-lg border px-3 py-2 text-sm" x-text="msg" x-cloak></div>
            <p class="text-xs text-slate-500 mb-4">Used for password reset and email verification. Stored securely; no .env editing needed.</p>
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Mailer</label>
                    <select x-model="f.MAIL_MAILER" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                        <option value="smtp">SMTP</option><option value="log">Log (dev)</option>
                    </select>
                </div>
                <div><label class="text-xs text-slate-400 mb-1 block">Host</label><input x-model="f.MAIL_HOST" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="smtp.mailgun.org"></div>
                <div><label class="text-xs text-slate-400 mb-1 block">Port</label><input x-model="f.MAIL_PORT" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="587"></div>
                <div><label class="text-xs text-slate-400 mb-1 block">Username</label><input x-model="f.MAIL_USERNAME" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white"></div>
                <div><label class="text-xs text-slate-400 mb-1 block">Password</label><input type="password" x-model="f.MAIL_PASSWORD" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="••••••••"></div>
                <div>
                    <label class="text-xs text-slate-400 mb-1 block">Encryption</label>
                    <select x-model="f.MAIL_ENCRYPTION" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                        <option value="tls">TLS</option><option value="ssl">SSL</option><option value="">None</option>
                    </select>
                </div>
                <div><label class="text-xs text-slate-400 mb-1 block">From address</label><input x-model="f.MAIL_FROM_ADDRESS" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="no-reply@yourdomain.com"></div>
                <div><label class="text-xs text-slate-400 mb-1 block">From name</label><input x-model="f.MAIL_FROM_NAME" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white"></div>
            </div>
        </div>

        <h2 class="text-sm font-semibold text-slate-400 uppercase tracking-wider mb-4">Payments</h2>
        <div class="stat-card mb-8">
            <div class="mb-4">
                <label class="text-xs text-slate-400 mb-1 block">Payment gateway</label>
                <select x-model="f.BILLING_GATEWAY" class="w-full lg:w-1/3 bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white">
                    <option value="manual">Manual (collect via PingPong link / bank, then assign plan in Operator)</option>
                    <option value="pingpong">PingPong</option>
                    <option value="stripe">Stripe</option>
                </select>
            </div>

            <div x-show="f.BILLING_GATEWAY === 'pingpong'" x-cloak class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div><label class="text-xs text-slate-400 mb-1 block">Merchant ID</label><input x-model="f.PINGPONG_MERCHANT_ID" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white"></div>
                <div><label class="text-xs text-slate-400 mb-1 block">API Key</label><input type="password" x-model="f.PINGPONG_API_KEY" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="••••••••"></div>
                <div><label class="text-xs text-slate-400 mb-1 block">API Secret</label><input type="password" x-model="f.PINGPONG_API_SECRET" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="••••••••"></div>
                <div><label class="text-xs text-slate-400 mb-1 block">Webhook Secret</label><input type="password" x-model="f.PINGPONG_WEBHOOK_SECRET" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="••••••••"></div>
            </div>

            <div x-show="f.BILLING_GATEWAY === 'stripe'" x-cloak class="grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div><label class="text-xs text-slate-400 mb-1 block">Publishable Key</label><input x-model="f.STRIPE_KEY" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="pk_live_…"></div>
                <div><label class="text-xs text-slate-400 mb-1 block">Secret Key</label><input type="password" x-model="f.STRIPE_SECRET" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="sk_live_…"></div>
                <div><label class="text-xs text-slate-400 mb-1 block">Webhook Secret</label><input type="password" x-model="f.STRIPE_WEBHOOK_SECRET" class="w-full bg-slate-800 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white" placeholder="whsec_…"></div>
            </div>

            <p x-show="f.BILLING_GATEWAY === 'manual'" x-cloak class="text-xs text-slate-500">Manual mode: collect payment via your PingPong link or bank transfer, then assign the client's plan from <span class="text-violet-400">Operator → client → Grant plan</span>. No API keys needed.</p>

            <div class="mt-5">
                <button @click="save()" :disabled="saving" class="bg-violet-600 hover:bg-violet-500 disabled:opacity-50 text-white text-sm font-medium px-5 py-2 rounded-lg">
                    <span x-show="!saving">Save email &amp; payment settings</span><span x-show="saving" x-cloak>Saving…</span>
                </button>
            </div>
        </div>
    </div>

    {{-- ── System / Application Settings ──────────────────────────── --}}
    <h2 class="text-sm font-semibold text-slate-400 uppercase tracking-wider mb-4">Application Settings</h2>
    <div class="stat-card mb-8">
        <div x-show="sysWarning" class="mb-3 rounded-lg border border-orange-500/30 bg-orange-500/10 px-3 py-2 text-sm text-orange-200" x-text="sysWarning"></div>
        <div x-show="sysSuccess" class="mb-3 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-3 py-2 text-sm text-emerald-200" x-text="sysSuccess"></div>
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-4">
            <div>
                <label class="text-xs text-slate-400 mb-1 block">APP_URL</label>
                <input x-model="sysForm.APP_URL" @input="markChanged()" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white focus:outline-none focus:border-brand-500"
                       :class="fieldErrors.app_url ? 'border-red-500' : 'border-slate-700'">
                <p x-show="fieldErrors.app_url" class="text-xs text-red-400 mt-1" x-text="fieldErrors.app_url"></p>
            </div>
            <div>
                <label class="text-xs text-slate-400 mb-1 block">APP_ENV</label>
                <input x-model="sysForm.APP_ENV" @input="markChanged()" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white focus:outline-none focus:border-brand-500">
            </div>
            <div>
                <label class="text-xs text-slate-400 mb-1 block">QUEUE_CONNECTION</label>
                <input x-model="sysForm.QUEUE_CONNECTION" @input="markChanged()" class="w-full bg-slate-900 border border-slate-700 rounded-lg px-3 py-2 text-sm text-white focus:outline-none focus:border-brand-500">
            </div>
        </div>
        <div class="stat-card bg-slate-900/60 mb-4">
            <p class="text-xs font-semibold text-slate-500 uppercase mb-3">Database Overview (read-only)</p>
            <div class="grid grid-cols-4 gap-3 text-sm text-slate-300">
                <div><div class="text-slate-500 text-xs uppercase mb-1">Connection</div><div x-text="sysForm.DB_CONNECTION || '–'"></div></div>
                <div><div class="text-slate-500 text-xs uppercase mb-1">Host</div><div x-text="sysForm.DB_HOST || '–'"></div></div>
                <div><div class="text-slate-500 text-xs uppercase mb-1">Port</div><div x-text="sysForm.DB_PORT || '–'"></div></div>
                <div><div class="text-slate-500 text-xs uppercase mb-1">Database</div><div x-text="sysForm.DB_DATABASE || '–'"></div></div>
            </div>
        </div>
        <button @click="saveSysSettings()" :disabled="saving.system"
                class="px-4 py-2 bg-brand-600/80 hover:bg-brand-600 text-white text-sm font-medium rounded-lg transition disabled:opacity-50 flex items-center gap-2">
            <span x-show="saving.system" class="inline-block animate-spin text-sm">↻</span>
            <span x-text="saving.system ? 'Saving...' : 'Save Application Settings'"></span>
        </button>
    </div>

</div>
@endsection

@section('scripts')
<script>
function integrationsPanel() {
    return {
        f: { MAIL_MAILER: 'smtp', MAIL_ENCRYPTION: 'tls', BILLING_GATEWAY: 'manual' },
        saving: false, msg: '', ok: false,
        async load() {
            try { this.f = Object.assign(this.f, await apiGet('/dashboard/api/integrations')); }
            catch (e) { /* leave defaults */ }
        },
        async save() {
            this.saving = true; this.msg = '';
            try {
                const r = await apiPost('/dashboard/api/integrations', this.f);
                this.ok = !!(r && r.saved);
                this.msg = this.ok ? 'Saved. Email & payment settings are live.' : 'Could not save.';
                if (r && r.warnings && r.warnings.length) { this.ok = false; this.msg = r.warnings.join(' '); }
                await this.load(); // refresh masks
            } catch (e) { this.ok = false; this.msg = 'Save failed: ' + (e?.message || e); }
            finally { this.saving = false; }
        },
    };
}

function settingsApp() {
    return {
        config: { openai_configured: false, anthropic_configured: false, gemini_configured: false },
        agents: [],
        forms: {
            openai:     { api_key: '', model: 'gpt-4o' },
            anthropic:  { api_key: '', model: 'claude-opus-4-5' },
            gemini:     { api_key: '', model: 'gemini-2.0-flash' },
        },
        sysForm: {
            APP_URL: '', APP_ENV: '', QUEUE_CONNECTION: '', CACHE_STORE: '',
            DB_CONNECTION: '', DB_HOST: '', DB_PORT: '', DB_DATABASE: '',
            OMNIVOICE_BASE_URL: '', OMNIVOICE_TOKEN: '', VIDEO_GEN_ENABLED: 'false',
        },
        // Snapshot of sysForm on load — used for discard
        sysFormSnapshot: {},
        hasChanges: false,

        // API key show/hide toggles
        showKey: { openai: false, anthropic: false, gemini: false, omnivoice: false },

        // Inline field validation errors
        fieldErrors: {
            openai_key: '', anthropic_key: '', gemini_key: '', app_url: '',
        },

        saving:     { openai: false, anthropic: false, gemini: false, system: false, customPlatform: false, mcp: false },
        testing:    { openai: false, anthropic: false, gemini: false, omnivoice: false },
        testResult: { openai: null, anthropic: null, gemini: null, omnivoice: null },
        sysWarning: '',
        sysSuccess: '',
        customPlatforms: [],
        showAddCustomPlatform: false,
        customPlatformError: '',
        customForm: { name: '', website_url: '', api_base_url: '', default_model: '', api_key: '', auth_type: 'bearer', auth_header: '' },
        mcpServers: [],
        showMcpForm: false,
        mcpError: '',
        newMcp: { name: '', transport: 'sse', command: '', url: '' },

        async init() {
            try {
                const d = await apiGet('/agent/config');
                this.config = d;
            } catch(e) {
                console.warn('Could not load agent config:', e.message);
            }

            try {
                const d = await apiGet('/dashboard/api/pipeline');
                this.agents = (d.agents || []).map(a => ({
                    name: a.name, provider: a.provider, model: a.model,
                    queue: a.queue, max_steps: a.max_steps,
                }));
            } catch(e) {
                console.warn('Could not load agent list:', e.message);
            }

            try {
                const d = await apiGet('/dashboard/api/settings');
                this.sysForm = { ...this.sysForm, ...d };
                // VIDEO_GEN_ENABLED comes back as a real boolean from the API but
                // the <select> above binds to the string 'true'/'false'.
                this.sysForm.VIDEO_GEN_ENABLED = String(!! this.sysForm.VIDEO_GEN_ENABLED);
                // Take snapshot for discard
                this.sysFormSnapshot = JSON.parse(JSON.stringify(this.sysForm));
            } catch(e) {
                this.sysWarning = 'Could not load system settings: ' + e.message;
            }

            await this.loadCustomPlatforms();
            await this.loadMcpServers();

            // Auto-test EVERY configured provider on first load per session.
            // Earlier this only covered OpenAI/Anthropic/Gemini — meaning revoked
            // ElevenLabs/Replicate tokens silently showed green ("Connected" =
            // "key in DB", not "key works"). Now the AI providers get re-verified
            // so a revoked token surfaces as a red badge instead of dummy-green.
            // OmniVoice is local/keyless — test it every load too (cheap health GET).
            try {
                const lastTested = sessionStorage.getItem('settings_auto_test_at');
                if (! lastTested) {
                    const autoTest = [];
                    if (this.config.openai_configured)     autoTest.push('openai');
                    if (this.config.anthropic_configured)  autoTest.push('anthropic');
                    if (this.config.gemini_configured)     autoTest.push('gemini');
                    autoTest.push('omnivoice');
                    for (const p of autoTest) { this.testConnection(p); }
                    sessionStorage.setItem('settings_auto_test_at', String(Date.now()));
                }
            } catch (e) { /* sessionStorage might be unavailable */ }
        },

        // Three-state badge for a provider card. Reflects the LAST live test
        // result when available, falls back to "Saved (not verified)" if a key
        // exists but no test has been run, else "Not Set". Prevents the
        // dummy-green problem where a revoked token still showed Connected.
        providerStatus(provider) {
            const r = this.testResult?.[provider];
            const hasKey = !! this.config?.[provider + '_configured'];
            if (r) {
                return r.success
                    ? { label: 'Connected',  classes: 'bg-emerald-500/20 text-emerald-400 border border-emerald-500/30' }
                    : { label: 'Auth failed', classes: 'bg-red-500/20 text-red-400 border border-red-500/30' };
            }
            if (hasKey) {
                return { label: 'Saved · click ⚡', classes: 'bg-amber-500/20 text-amber-400 border border-amber-500/30' };
            }
            return { label: 'Not Set', classes: 'bg-slate-500/20 text-slate-400 border border-slate-700' };
        },

        markChanged() {
            this.hasChanges = true;
        },

        discardChanges() {
            this.sysForm = JSON.parse(JSON.stringify(this.sysFormSnapshot));
            this.hasChanges = false;
            showToast('Changes discarded', 'info');
        },

        validatePlatform(provider) {
            const key = this.forms[provider].api_key.trim();
            const errorField = provider + '_key';
            if (!key) {
                this.fieldErrors[errorField] = 'API key is required';
                return false;
            }
            if (provider === 'openai' && !key.startsWith('sk-')) {
                this.fieldErrors[errorField] = 'OpenAI keys must start with sk-';
                return false;
            }
            if (provider === 'anthropic' && !key.startsWith('sk-ant-')) {
                this.fieldErrors[errorField] = 'Anthropic keys must start with sk-ant-';
                return false;
            }
            this.fieldErrors[errorField] = '';
            return true;
        },

        validateSysForm() {
            let valid = true;
            if (this.sysForm.APP_URL && !this.sysForm.APP_URL.startsWith('http')) {
                this.fieldErrors.app_url = 'Must be a valid URL (http:// or https://)';
                valid = false;
            } else {
                this.fieldErrors.app_url = '';
            }
            return valid;
        },

        async loadCustomPlatforms() {
            try {
                const d = await apiGet('/dashboard/api/custom-platforms');
                this.customPlatforms = d.data || [];
            } catch(e) {
                console.warn('Could not load custom platforms:', e.message);
            }
        },

        async addCustomPlatform() {
            this.customPlatformError = '';
            if (!this.customForm.name.trim() || !this.customForm.api_base_url.trim() || !this.customForm.default_model.trim() || !this.customForm.api_key.trim()) {
                this.customPlatformError = 'Name, API Base URL, Default Model and API Key are required.';
                return;
            }
            if (this.customForm.api_key.trim().length < 8) {
                this.customPlatformError = 'API Key looks too short — paste the full key.';
                return;
            }
            this.saving.customPlatform = true;
            try {
                const r = await apiPost('/dashboard/api/custom-platforms', this.customForm);
                if (r.created) {
                    this.showAddCustomPlatform = false;
                    this.customForm = { name: '', website_url: '', api_base_url: '', default_model: '', api_key: '', auth_type: 'bearer', auth_header: '' };
                    showToast('Custom platform added.', 'success');
                    await this.loadCustomPlatforms();
                }
            } catch(e) {
                this.customPlatformError = e.message || 'Failed to add platform.';
                showToast('Failed to add platform: ' + e.message, 'error');
            }
            this.saving.customPlatform = false;
        },

        async deleteCustomPlatform(id) {
            const ok = await confirmAction(
                'Remove platform?',
                'This will remove the custom platform configuration. Agents using it will fall back to the default provider.',
                'Remove',
                'bg-red-600 hover:bg-red-500 text-white'
            );
            if (!ok) return;
            try {
                await fetch('/dashboard/api/custom-platforms/' + id, {
                    method: 'DELETE',
                    headers: { 'X-CSRF-TOKEN': csrfToken() },
                });
                showToast('Platform removed.', 'success');
                await this.loadCustomPlatforms();
            } catch(e) {
                showToast('Error: ' + e.message, 'error');
            }
        },

        async loadMcpServers() {
            try {
                const d = await apiGet('/dashboard/api/mcp-servers');
                this.mcpServers = Array.isArray(d) ? d : (d.data || []);
            } catch(e) {
                console.warn('Could not load MCP servers:', e.message);
            }
        },

        async addMcpServer() {
            this.mcpError = '';
            if (!this.newMcp.name) { this.mcpError = 'Name is required.'; return; }
            if (this.newMcp.transport !== 'stdio' && !this.newMcp.url) { this.mcpError = 'URL is required for SSE/HTTP transport.'; return; }
            if (this.newMcp.transport === 'stdio' && !this.newMcp.command) { this.mcpError = 'Command is required for stdio transport.'; return; }
            this.saving.mcp = true;
            try {
                await apiPost('/dashboard/api/mcp-servers', this.newMcp);
                this.showMcpForm = false;
                this.newMcp = { name: '', transport: 'sse', command: '', url: '' };
                showToast('MCP server added. Tool discovery queued.', 'success');
                await this.loadMcpServers();
            } catch(e) {
                this.mcpError = e.message || 'Failed to add MCP server.';
            }
            this.saving.mcp = false;
        },

        async deleteMcpServer(id) {
            const ok = await confirmAction(
                'Remove MCP server?',
                'This will remove the server configuration and its tools from the knowledge base will not be automatically cleaned up.',
                'Remove',
                'bg-red-600 hover:bg-red-500 text-white'
            );
            if (!ok) return;
            try {
                await fetch('/dashboard/api/mcp-servers/' + id, {
                    method: 'DELETE',
                    headers: { 'X-CSRF-TOKEN': csrfToken() },
                });
                showToast('MCP server removed.', 'success');
                await this.loadMcpServers();
            } catch(e) {
                showToast('Error: ' + e.message, 'error');
            }
        },

        async savePlatform(provider) {
            if (!this.validatePlatform(provider)) return;
            const form = this.forms[provider];
            this.saving[provider] = true;
            try {
                const r = await apiPost('/dashboard/api/platform', {
                    provider, api_key: form.api_key, model: form.model,
                });
                if (r.saved) {
                    this.config[provider + '_configured'] = true;
                    form.api_key = '';
                    showToast(provider.charAt(0).toUpperCase() + provider.slice(1) + ' config saved.', 'success');
                } else {
                    showToast('Failed to save settings', 'error');
                }
            } catch(e) {
                showToast('Failed to save settings: ' + e.message, 'error');
            }
            this.saving[provider] = false;
        },

        async testConnection(provider) {
            this.testing[provider] = true;
            this.testResult[provider] = null;
            try {
                const r = await apiPost('/dashboard/api/test-connection', { provider });
                this.testResult[provider] = r;
                if (r.success) {
                    this.config[provider + '_configured'] = true;
                    showToast(provider + ' connection OK', 'success');
                } else {
                    showToast(provider + ' connection failed: ' + (r.message ?? 'unknown error'), 'error');
                }
            } catch(e) {
                this.testResult[provider] = { success: false, message: e.message };
                showToast(provider + ' test error: ' + e.message, 'error');
            }
            this.testing[provider] = false;
        },

        async saveSysSettings() {
            if (!this.validateSysForm()) {
                showToast('Please fix validation errors before saving', 'warning');
                return;
            }
            this.saving.system = true;
            this.sysWarning = '';
            this.sysSuccess = '';
            try {
                const r = await apiPost('/dashboard/api/settings', this.sysForm);
                this.sysWarning = (r.warnings ?? []).join(' ');
                this.sysSuccess = 'Settings saved.';
                this.hasChanges = false;
                // Update snapshot
                this.sysFormSnapshot = JSON.parse(JSON.stringify(this.sysForm));
                showToast('Settings saved', 'success');
            } catch(e) {
                showToast('Failed to save settings', 'error');
            }
            this.saving.system = false;
        },

        // Legacy local toast — kept for compatibility, routes to global showToast
        showToast(message, error = false) {
            showToast(message, error ? 'error' : 'success');
        },
    };
}

// ── Telegram Bot panel (per-business, fully live) ─────────────────────────
function telegramBotPanel() {
    return {
        loading: true,
        status: { has_token: false, webhook_registered: false, allowed_chat_ids: [] },
        form: { bot_token: '' },
        allowedChatIdsRaw: '',
        showToken: false,
        busy: { save: false, register: false, test: false, disconnect: false, pair: false },
        message: '',
        messageOk: false,
        copied: false,
        pairingCode: null,
        pairingCodeExpiresAt: null,

        async load() {
            this.loading = true;
            try {
                this.status = await apiGet('/dashboard/api/telegram-bot');
                this.allowedChatIdsRaw = (this.status.allowed_chat_ids || []).join(', ');
                if (this.status.pairing_code_expires_at) {
                    this.pairingCodeExpiresAt = this.status.pairing_code_expires_at;
                }
            } catch (e) {
                this._setMessage(false, 'Could not load bot status: ' + e.message);
            }
            this.loading = false;
        },

        parseChatIds() {
            return (this.allowedChatIdsRaw || '')
                .split(',')
                .map(s => parseInt(s.trim(), 10))
                .filter(n => Number.isInteger(n) && n !== 0);
        },

        async save() {
            if (!this.form.bot_token) {
                this._setMessage(false, 'Paste your bot token first.');
                return;
            }
            this.busy.save = true;
            try {
                const r = await apiPost('/dashboard/api/telegram-bot', {
                    bot_token: this.form.bot_token,
                    allowed_chat_ids: this.parseChatIds(),
                });
                this._setMessage(true, 'Bot verified: @' + (r.bot_username || 'unknown'));
                this.form.bot_token = '';
                await this.load();
            } catch (e) {
                this._setMessage(false, e.message);
            }
            this.busy.save = false;
        },

        async register() {
            this.busy.register = true;
            try {
                const r = await apiPost('/dashboard/api/telegram-bot/register-webhook');
                this._setMessage(true, 'Webhook registered.');
                await this.load();
            } catch (e) {
                this._setMessage(false, e.message);
            }
            this.busy.register = false;
        },

        async test() {
            const ids = this.status.allowed_chat_ids || [];
            if (!ids.length) {
                this._setMessage(false, 'Save at least one allowed chat ID first.');
                return;
            }
            this.busy.test = true;
            try {
                const r = await apiPost('/dashboard/api/telegram-bot/test', { chat_id: ids[0] });
                this._setMessage(true, 'Test message sent to chat ID ' + ids[0] + '. Check Telegram.');
            } catch (e) {
                this._setMessage(false, e.message);
            }
            this.busy.test = false;
        },

        async disconnect() {
            if (!confirm('Disconnect the bot? This removes the token and clears the webhook.')) return;
            this.busy.disconnect = true;
            try {
                const resp = await fetch('/dashboard/api/telegram-bot', {
                    method: 'DELETE',
                    headers: {
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken(),
                    },
                });
                if (!resp.ok) {
                    const j = await resp.json().catch(() => ({}));
                    throw new Error(j.error || 'Disconnect failed (HTTP ' + resp.status + ')');
                }
                this._setMessage(true, 'Bot disconnected.');
                this.allowedChatIdsRaw = '';
                this.pairingCode = null;
                this.pairingCodeExpiresAt = null;
                await this.load();
            } catch (e) {
                this._setMessage(false, e.message);
            }
            this.busy.disconnect = false;
        },

        async generatePairingCode() {
            this.busy.pair = true;
            try {
                const r = await apiPost('/dashboard/api/telegram-bot/pairing-code');
                this.pairingCode = r.code;
                this.pairingCodeExpiresAt = r.expires_at;
                this._setMessage(true, 'Pairing code generated — send it to your bot within 10 minutes.');
            } catch (e) {
                this._setMessage(false, e.message);
            }
            this.busy.pair = false;
        },

        pairingMinutesLeft() {
            if (!this.pairingCodeExpiresAt) return 0;
            const ms = new Date(this.pairingCodeExpiresAt).getTime() - Date.now();
            return Math.max(0, Math.ceil(ms / 60000));
        },

        copyWebhookUrl() {
            navigator.clipboard.writeText(this.status.expected_webhook_url || '').then(() => {
                this.copied = true;
                setTimeout(() => this.copied = false, 1500);
            });
        },

        _setMessage(ok, msg) {
            this.messageOk = ok;
            this.message = msg;
            if (ok) setTimeout(() => { this.message = ''; }, 5000);
        },
    };
}
</script>

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    if (!window.gsap) return;
    gsap.from('.stat-card', { opacity: 0, y: 18, duration: 0.45, stagger: 0.07, ease: 'power2.out', delay: 0.1, clearProps: 'all' });
});
</script>
@endpush
@endsection
