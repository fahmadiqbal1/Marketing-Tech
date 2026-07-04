{{--
    Reusable per-page setup guide.
    Resolves the guide for the current URL via LONGEST-PREFIX match on
    request()->path() against config/guides.php. Renders a compact "? Guide"
    pill plus a right-hand slide-over panel. Auto-opens on the first visit to
    each page (localStorage guide_seen_<pathkey>); after the first close it
    only opens via the button.

    The panel is teleported to <body>: the top bar uses backdrop-blur, which
    creates a containing block for fixed elements — without the teleport the
    "fixed inset-y-0" panel would be trapped inside the header.
--}}
@php
    $guides   = config('guides', []);
    $path     = trim(request()->path(), '/');
    $guide    = null;
    $matchKey = '';
    foreach ($guides as $key => $entry) {
        $k = trim($key, '/');
        if ($path === $k || ($k !== '' && str_starts_with($path, $k . '/'))) {
            if (strlen($k) > strlen($matchKey)) {
                $matchKey = $k;
                $guide    = $entry;
            }
        }
    }
    $pathKey = $matchKey !== '' ? preg_replace('/[^a-z0-9]+/i', '_', $matchKey) : '';
@endphp

@if ($guide)
<div x-data="pageGuide('{{ $pathKey }}')" x-init="init()">
    {{-- Trigger pill --}}
    <button type="button" @click="toggle()"
            class="inline-flex items-center gap-1.5 rounded-full border border-slate-700 hover:border-violet-500/60 bg-slate-800/60 hover:bg-slate-800 text-slate-300 hover:text-white text-xs font-medium pl-1.5 pr-2.5 py-1 transition-colors"
            title="How to use this page">
        <span class="w-4 h-4 rounded-full bg-violet-600/30 text-violet-300 flex items-center justify-center text-[11px] font-bold leading-none">?</span>
        Guide
    </button>

    {{-- Slide-over (teleported out of the blurred header) --}}
    <template x-teleport="body">
        <div>
            {{-- Overlay --}}
            <div x-show="open" x-cloak
                 x-transition:enter="transition-opacity ease-out duration-200"
                 x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                 x-transition:leave="transition-opacity ease-in duration-150"
                 x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"
                 @click="close()"
                 class="fixed inset-0 bg-black/60 backdrop-blur-sm z-40"></div>

            {{-- Panel --}}
            <div x-show="open" x-cloak
                 x-transition:enter="transition ease-out duration-250"
                 x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
                 x-transition:leave="transition ease-in duration-200"
                 x-transition:leave-start="translate-x-0" x-transition:leave-end="translate-x-full"
                 @keydown.escape.window="close()"
                 class="fixed inset-y-0 right-0 w-full max-w-md bg-slate-900 border-l border-slate-800 z-50 flex flex-col shadow-2xl"
                 role="dialog" aria-modal="true" aria-label="{{ $guide['title'] }} guide">

                {{-- Header --}}
                <div class="flex items-center justify-between px-5 py-4 border-b border-slate-800 flex-shrink-0">
                    <div class="flex items-center gap-2 min-w-0">
                        <span class="w-6 h-6 rounded-lg bg-violet-600/20 text-violet-300 flex items-center justify-center flex-shrink-0 text-sm font-bold leading-none">?</span>
                        <h3 class="text-sm font-semibold text-white truncate">{{ $guide['title'] }} — Guide</h3>
                    </div>
                    <button type="button" @click="close()" class="text-slate-400 hover:text-white transition-colors flex-shrink-0" aria-label="Close guide">
                        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
                    </button>
                </div>

                {{-- Body --}}
                <div class="px-5 py-5 overflow-y-auto flex-1">
                    <p class="text-sm text-slate-400 leading-relaxed mb-5">{{ $guide['intro'] }}</p>

                    <ol class="space-y-3.5 list-none">
                        @foreach ($guide['steps'] as $i => $step)
                        <li class="flex gap-3 text-sm">
                            <span class="flex-shrink-0 w-5 h-5 rounded-full bg-violet-600/30 text-violet-300 text-xs flex items-center justify-center font-semibold mt-0.5">{{ $i + 1 }}</span>
                            <span class="text-slate-300 leading-relaxed">{!! $step !!}</span>
                        </li>
                        @endforeach
                    </ol>

                    @if (!empty($guide['tips']))
                    <div class="mt-6 p-3.5 bg-amber-500/10 border border-amber-500/20 rounded-lg">
                        <p class="text-[11px] font-semibold text-amber-300 uppercase tracking-wider mb-2 flex items-center gap-1.5">
                            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                            Tips
                        </p>
                        <ul class="space-y-2">
                            @foreach ($guide['tips'] as $tip)
                            <li class="text-xs text-amber-200/90 leading-relaxed flex gap-2">
                                <span class="text-amber-400 flex-shrink-0">•</span>
                                <span>{!! $tip !!}</span>
                            </li>
                            @endforeach
                        </ul>
                    </div>
                    @endif
                </div>
            </div>
        </div>
    </template>
</div>

@once
@push('scripts')
<script>
    // First visit auto-opens the guide; after the first close it opens only via the pill.
    window.pageGuide = window.pageGuide || function (key) {
        return {
            open: false,
            storageKey: 'guide_seen_' + key,
            init() {
                try { if (!localStorage.getItem(this.storageKey)) this.open = true; }
                catch (e) { /* localStorage unavailable — stay closed */ }
            },
            toggle() { this.open = !this.open; if (this.open) this.markSeen(); },
            close()  { this.open = false; this.markSeen(); },
            markSeen() { try { localStorage.setItem(this.storageKey, '1'); } catch (e) {} },
        };
    };
</script>
@endpush
@endonce
@endif
