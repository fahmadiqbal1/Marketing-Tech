@extends('layouts.app')

@section('title', 'Patient Catchment')
@section('subtitle', 'Where your enquiries are coming from — log, geocode, and visualise demand by neighbourhood')

@push('head')
{{-- Leaflet core + plugins (no API key required, OSM tiles) --}}
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="" />
<link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.5.3/dist/MarkerCluster.css" />
<link rel="stylesheet" href="https://unpkg.com/leaflet.markercluster@1.5.3/dist/MarkerCluster.Default.css" />
<style>
    .leaflet-container { background: #020617; }
    .leaflet-tile { filter: brightness(0.7) contrast(1.05) hue-rotate(180deg) invert(0.92); }
    .leaflet-control-attribution { background: rgba(15,23,42,0.7) !important; color: #94a3b8 !important; font-size: 10px; }
    .leaflet-control-attribution a { color: #a78bfa !important; }
    .marker-cluster-small  { background-color: rgba(45,212,191,0.4); }
    .marker-cluster-small div { background-color: rgba(45,212,191,0.85); color: #042f2e; }
    .marker-cluster-medium { background-color: rgba(167,139,250,0.4); }
    .marker-cluster-medium div { background-color: rgba(167,139,250,0.85); color: #1e1b4b; }
    .marker-cluster-large  { background-color: rgba(244,114,182,0.4); }
    .marker-cluster-large div { background-color: rgba(244,114,182,0.85); color: #500724; }
</style>
@endpush

@section('content')
<div x-data="catchmentApp()" x-init="init()" x-cloak class="space-y-4 pb-10">

    {{-- ── TOP STAT TILES ───────────────────────────────────────────────── --}}
    <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
        <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
            <div class="text-xs text-slate-500 uppercase tracking-wider">Total enquiries</div>
            <div class="text-2xl font-mono text-white mt-1" x-text="stats.total ?? 0"></div>
        </div>
        <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
            <div class="text-xs text-slate-500 uppercase tracking-wider">On the map</div>
            <div class="text-2xl font-mono text-teal-300 mt-1" x-text="stats.geocoded ?? 0"></div>
            <div class="text-[10px] text-slate-600 mt-0.5" x-text="(stats.pending_geocode ?? 0) + ' awaiting geocode'"></div>
        </div>
        <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
            <div class="text-xs text-slate-500 uppercase tracking-wider">Last 7d</div>
            <div class="text-2xl font-mono text-emerald-300 mt-1" x-text="stats.last_7d ?? 0"></div>
        </div>
        <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
            <div class="text-xs text-slate-500 uppercase tracking-wider">Last 30d</div>
            <div class="text-2xl font-mono text-violet-300 mt-1" x-text="stats.last_30d ?? 0"></div>
        </div>
        <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
            <div class="text-xs text-slate-500 uppercase tracking-wider">Booked → visited</div>
            <div class="text-2xl font-mono text-amber-300 mt-1" x-text="(funnelCount('booked') + funnelCount('visited'))"></div>
            <div class="text-[10px] text-slate-600 mt-0.5" x-text="funnelCount('converted') + ' converted'"></div>
        </div>
    </div>

    {{-- ── MAIN: map + sidebar ──────────────────────────────────────────── --}}
    <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">

        {{-- MAP --}}
        <div class="lg:col-span-2 rounded-2xl border border-slate-800 bg-slate-900/60 overflow-hidden">
            <header class="flex items-center justify-between px-4 py-3 border-b border-slate-800 gap-3 flex-wrap">
                <h2 class="text-xs font-semibold text-white uppercase tracking-wider flex items-center gap-2">
                    <span class="w-1.5 h-1.5 rounded-full bg-teal-400"></span> Catchment map
                </h2>
                <div class="flex items-center gap-2 text-xs">
                    <button @click="layerMode = 'cluster'; redrawLayer()"
                            :class="layerMode === 'cluster' ? 'bg-violet-600 text-white' : 'bg-slate-800 text-slate-400'"
                            class="px-2 py-1 rounded text-[11px] uppercase tracking-wider">Clusters</button>
                    <button @click="layerMode = 'heat'; redrawLayer()"
                            :class="layerMode === 'heat' ? 'bg-violet-600 text-white' : 'bg-slate-800 text-slate-400'"
                            class="px-2 py-1 rounded text-[11px] uppercase tracking-wider">Heatmap</button>
                    <select x-model="filters.source" @change="reload()"
                            class="bg-slate-800 border border-slate-700 text-slate-200 text-xs rounded px-2 py-1">
                        <option value="">all sources</option>
                        <template x-for="s in sources" :key="s"><option :value="s" x-text="s"></option></template>
                    </select>
                    <select x-model="filters.status" @change="reload()"
                            class="bg-slate-800 border border-slate-700 text-slate-200 text-xs rounded px-2 py-1">
                        <option value="">all statuses</option>
                        <template x-for="s in statuses" :key="s"><option :value="s" x-text="s"></option></template>
                    </select>
                </div>
            </header>
            <div id="catchment-map" x-ref="map" style="height: 520px;"></div>
            <div class="px-4 py-2 border-t border-slate-800 text-[10px] text-slate-500 font-mono">
                <span x-show="markers.length > 0" x-text="markers.length + ' enquiries plotted · ' + (layerMode === 'cluster' ? 'clustered view' : 'heatmap view')"></span>
                <span x-show="markers.length === 0" class="italic">no geocoded enquiries yet — add one on the right and it will appear here</span>
            </div>
        </div>

        {{-- SIDEBAR --}}
        <div class="space-y-4">

            {{-- ADD ENQUIRY FORM --}}
            <div class="rounded-2xl border border-violet-500/30 bg-slate-900/60 p-4">
                <h2 class="text-xs font-semibold text-white uppercase tracking-wider mb-3">+ Log an enquiry</h2>
                <form @submit.prevent="submitEnquiry" class="space-y-2.5">
                    <div class="grid grid-cols-2 gap-2">
                        <select x-model="form.source" required
                                class="bg-slate-800 border border-slate-700 text-slate-200 text-xs rounded px-2 py-2">
                            <template x-for="s in sources" :key="s"><option :value="s" x-text="s"></option></template>
                        </select>
                        <input type="text" x-model="form.interest" placeholder="interest (e.g. dental)"
                               class="bg-slate-800 border border-slate-700 text-slate-200 text-xs rounded px-2 py-2 placeholder-slate-600" />
                    </div>
                    <input type="text" x-model="form.name" placeholder="name (optional)"
                           class="w-full bg-slate-800 border border-slate-700 text-slate-200 text-xs rounded px-2 py-2 placeholder-slate-600" />
                    <input type="text" x-model="form.phone" placeholder="phone (optional)"
                           class="w-full bg-slate-800 border border-slate-700 text-slate-200 text-xs rounded px-2 py-2 placeholder-slate-600" />
                    <input type="text" x-model="form.raw_location" placeholder='where they are (e.g. "Madina Town")' required
                           class="w-full bg-slate-800 border border-slate-700 text-slate-200 text-xs rounded px-2 py-2 placeholder-slate-600" />
                    <textarea x-model="form.notes" rows="2" placeholder="notes (optional)"
                              class="w-full bg-slate-800 border border-slate-700 text-slate-200 text-xs rounded px-2 py-2 placeholder-slate-600 resize-none"></textarea>
                    <button type="submit" :disabled="formBusy || !form.source || !form.raw_location"
                            class="w-full bg-violet-600 hover:bg-violet-500 text-white text-xs font-semibold rounded py-2 transition disabled:opacity-40">
                        <span x-show="!formBusy">Add enquiry & geocode</span>
                        <span x-show="formBusy">Working…</span>
                    </button>
                </form>
                <p class="text-[10px] text-slate-600 mt-2">Free-text locations are auto-geocoded via OpenStreetMap (no API key). If a location can't be resolved, the row is saved and you can edit + re-geocode later.</p>
            </div>

            {{-- TOP NEIGHBORHOODS --}}
            <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
                <h2 class="text-xs font-semibold text-white uppercase tracking-wider mb-3">Top neighbourhoods</h2>
                <template x-if="(stats.by_neighborhood || []).length === 0">
                    <div class="text-[11px] text-slate-600 italic">no data yet</div>
                </template>
                <div class="space-y-1.5">
                    <template x-for="row in (stats.by_neighborhood || []).slice(0, 8)" :key="row.neighborhood">
                        <div>
                            <div class="flex justify-between text-[11px] mb-1">
                                <span class="text-slate-300 truncate" x-text="row.neighborhood"></span>
                                <span class="font-mono text-slate-400" x-text="row.count"></span>
                            </div>
                            <div class="h-1 bg-slate-800 rounded overflow-hidden">
                                <div class="h-full bg-teal-400" :style="'width: ' + neighborhoodPct(row.count) + '%'"></div>
                            </div>
                        </div>
                    </template>
                </div>
            </div>

            {{-- SOURCE BREAKDOWN --}}
            <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
                <h2 class="text-xs font-semibold text-white uppercase tracking-wider mb-3">By source</h2>
                <template x-if="(stats.by_source || []).length === 0">
                    <div class="text-[11px] text-slate-600 italic">no data yet</div>
                </template>
                <div class="space-y-1.5 text-[11px]">
                    <template x-for="row in (stats.by_source || [])" :key="row.source">
                        <div class="flex justify-between">
                            <span class="text-slate-300 capitalize" x-text="row.source.replace('_',' ')"></span>
                            <span class="font-mono text-slate-400" x-text="row.count"></span>
                        </div>
                    </template>
                </div>
            </div>

            {{-- STATUS FUNNEL --}}
            <div class="rounded-2xl border border-slate-800 bg-slate-900/60 p-4">
                <h2 class="text-xs font-semibold text-white uppercase tracking-wider mb-3">Funnel</h2>
                <div class="space-y-1.5 text-[11px]">
                    <template x-for="row in (stats.funnel || [])" :key="row.status">
                        <div class="flex items-center gap-2">
                            <span :class="statusColor(row.status)" class="w-2 h-2 rounded-full"></span>
                            <span class="text-slate-300 capitalize flex-1" x-text="row.status"></span>
                            <span class="font-mono text-slate-400" x-text="row.count"></span>
                        </div>
                    </template>
                </div>
            </div>

        </div>
    </div>

    {{-- ── RECENT ENQUIRIES TABLE ───────────────────────────────────────── --}}
    <section class="rounded-2xl border border-slate-800 bg-slate-900/60 overflow-hidden">
        <header class="flex items-center justify-between px-4 py-3 border-b border-slate-800 gap-3">
            <h2 class="text-xs font-semibold text-white uppercase tracking-wider">Recent enquiries</h2>
            <input type="text" x-model="searchTerm" @input.debounce.400ms="reload()"
                   placeholder="search name / phone / location / notes"
                   class="bg-slate-800 border border-slate-700 text-slate-200 text-xs rounded px-2 py-1 placeholder-slate-600 w-72" />
        </header>
        <div class="overflow-x-auto">
            <table class="w-full text-xs">
                <thead class="text-slate-500 uppercase tracking-wider text-[10px]">
                    <tr>
                        <th class="text-left px-4 py-2 font-medium">When</th>
                        <th class="text-left font-medium">Source</th>
                        <th class="text-left font-medium">Name</th>
                        <th class="text-left font-medium">Location</th>
                        <th class="text-left font-medium">Interest</th>
                        <th class="text-left font-medium">Status</th>
                        <th class="text-right pr-4 font-medium">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800">
                    <template x-for="e in enquiries" :key="e.id">
                        <tr class="hover:bg-slate-800/40">
                            <td class="px-4 py-2 text-slate-400 text-[11px]" x-text="formatWhen(e.created_at)"></td>
                            <td class="text-cyan-300 text-[11px] capitalize" x-text="e.source?.replace('_',' ')"></td>
                            <td class="text-slate-200 text-[11px]" x-text="e.name || '—'"></td>
                            <td class="text-[11px]">
                                <div class="text-slate-200" x-text="e.raw_location || '—'"></div>
                                <div class="text-slate-600 text-[10px]" x-text="e.neighborhood ? e.neighborhood + ' · ' + e.geocode_precision : (e.raw_location ? 'not geocoded' : '')"></div>
                            </td>
                            <td class="text-violet-300 text-[11px]" x-text="e.interest || '—'"></td>
                            <td>
                                <select :value="e.status" @change="changeStatus(e.id, $event.target.value)"
                                        class="bg-slate-800 border border-slate-700 text-slate-200 text-[11px] rounded px-1.5 py-0.5">
                                    <template x-for="s in statuses" :key="s"><option :value="s" x-text="s"></option></template>
                                </select>
                            </td>
                            <td class="text-right pr-4">
                                <button @click="regeocode(e.id)" class="text-[11px] text-teal-400 hover:text-teal-300 mr-2" title="re-geocode">↻</button>
                                <button @click="removeEnquiry(e.id)" class="text-[11px] text-rose-400 hover:text-rose-300" title="delete">✕</button>
                            </td>
                        </tr>
                    </template>
                    <template x-if="enquiries.length === 0">
                        <tr><td colspan="7" class="text-center text-slate-600 py-8 italic">no enquiries yet — add your first one on the right</td></tr>
                    </template>
                </tbody>
            </table>
        </div>
        <div class="flex items-center justify-between px-4 py-2 border-t border-slate-800 text-[11px] text-slate-500">
            <span x-text="'page ' + page + ' of ' + lastPage + ' · ' + total + ' total'"></span>
            <div class="space-x-2">
                <button @click="page > 1 ? (page--, reload()) : null" :disabled="page <= 1" class="px-2 py-1 bg-slate-800 rounded disabled:opacity-30">prev</button>
                <button @click="page < lastPage ? (page++, reload()) : null" :disabled="page >= lastPage" class="px-2 py-1 bg-slate-800 rounded disabled:opacity-30">next</button>
            </div>
        </div>
    </section>

</div>
@endsection

@section('scripts')
{{-- Leaflet + plugins --}}
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script src="https://unpkg.com/leaflet.markercluster@1.5.3/dist/leaflet.markercluster.js"></script>
<script src="https://unpkg.com/leaflet.heat@0.2.0/dist/leaflet-heat.js"></script>
<script>
function catchmentApp() {
    return {
        // ── data ───────────────────────────────────────────────────────────
        stats:    {},
        markers:  [],
        enquiries: [],
        page:     1,
        lastPage: 1,
        total:    0,
        searchTerm: '',
        filters:  { source: '', status: '', interest: '' },
        form:     { source: 'walk_in', name: '', phone: '', raw_location: '', interest: '', notes: '' },
        formBusy: false,
        layerMode: 'cluster',
        sources:  ['telegram','whatsapp','instagram','facebook','walk_in','website','call','other'],
        statuses: ['new','contacted','booked','visited','converted','lost'],

        map:        null,
        clusterLyr: null,
        heatLyr:    null,

        async init() {
            this.bootMap();
            await this.reload();
            setInterval(() => this.refreshLight(), 30000);
        },

        bootMap() {
            // Centre on Faisalabad
            this.map = L.map(this.$refs.map, {
                center: [31.4504, 73.1350],
                zoom: 12,
                zoomControl: true,
                attributionControl: true,
            });
            L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                maxZoom: 19,
                attribution: '© OpenStreetMap',
            }).addTo(this.map);
            this.clusterLyr = L.markerClusterGroup({ chunkedLoading: true, maxClusterRadius: 60 });
            this.map.addLayer(this.clusterLyr);
        },

        async reload() {
            await Promise.all([this.loadStats(), this.loadMarkers(), this.loadList()]);
        },

        async refreshLight() {
            await Promise.all([this.loadStats(), this.loadMarkers()]);
        },

        async loadStats() {
            const r = await fetch('/dashboard/api/catchment/stats', { headers: { Accept: 'application/json' } });
            if (r.ok) this.stats = await r.json();
        },

        async loadMarkers() {
            const r = await fetch('/dashboard/api/catchment/markers', { headers: { Accept: 'application/json' } });
            if (!r.ok) return;
            const j = await r.json();
            this.markers = (j.markers || []).filter(m => this.passesFilter(m));
            this.redrawLayer();
        },

        async loadList() {
            const u = new URL('/dashboard/api/catchment', window.location.origin);
            u.searchParams.set('page', this.page);
            if (this.filters.source)   u.searchParams.set('source',   this.filters.source);
            if (this.filters.status)   u.searchParams.set('status',   this.filters.status);
            if (this.searchTerm.trim()) u.searchParams.set('search',  this.searchTerm.trim());
            const r = await fetch(u.toString(), { headers: { Accept: 'application/json' } });
            if (!r.ok) return;
            const j = await r.json();
            this.enquiries = j.data || [];
            this.page      = j.current_page || 1;
            this.lastPage  = j.last_page    || 1;
            this.total     = j.total        || 0;
        },

        passesFilter(m) {
            if (this.filters.source && m.source !== this.filters.source) return false;
            if (this.filters.status && m.status !== this.filters.status) return false;
            return true;
        },

        redrawLayer() {
            if (!this.map) return;
            // clear existing
            if (this.clusterLyr) this.clusterLyr.clearLayers();
            if (this.heatLyr) { this.map.removeLayer(this.heatLyr); this.heatLyr = null; }

            if (this.layerMode === 'heat') {
                this.map.removeLayer(this.clusterLyr);
                const pts = this.markers.map(m => [m.lat, m.lng, 0.5]);
                this.heatLyr = L.heatLayer(pts, { radius: 25, blur: 18, maxZoom: 14,
                    gradient: { 0.3: '#2dd4bf', 0.6: '#a78bfa', 0.9: '#f472b6' }
                });
                this.map.addLayer(this.heatLyr);
                return;
            }

            if (!this.map.hasLayer(this.clusterLyr)) this.map.addLayer(this.clusterLyr);
            for (const m of this.markers) {
                const icon = L.divIcon({
                    className: '',
                    html: `<div style="width:14px;height:14px;border-radius:50%;background:${this.markerColor(m.status)};box-shadow:0 0 0 2px rgba(15,23,42,0.85)"></div>`,
                    iconSize: [14, 14], iconAnchor: [7, 7],
                });
                const popup = `
                    <div style="font-family: ui-monospace, monospace; font-size: 11px; color: #0f172a;">
                        <div style="font-weight:600">${m.name || '(anonymous)'}</div>
                        <div>${m.source} · ${m.interest || '—'}</div>
                        <div>${m.neighborhood || ''}</div>
                        <div style="opacity:0.6">${m.when || ''} · ${m.precision || ''}</div>
                    </div>`;
                L.marker([m.lat, m.lng], { icon }).bindPopup(popup).addTo(this.clusterLyr);
            }
        },

        markerColor(status) {
            return ({ new: '#a78bfa', contacted: '#38bdf8', booked: '#f59e0b', visited: '#2dd4bf', converted: '#10b981', lost: '#f43f5e' })[status] || '#a78bfa';
        },
        statusColor(status) {
            return ({ new: 'bg-violet-400', contacted: 'bg-sky-400', booked: 'bg-amber-400', visited: 'bg-teal-400', converted: 'bg-emerald-400', lost: 'bg-rose-400' })[status] || 'bg-slate-400';
        },

        async submitEnquiry() {
            if (this.formBusy) return;
            this.formBusy = true;
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
            try {
                const r = await fetch('/dashboard/api/catchment', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf || '',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify(this.form),
                });
                if (!r.ok) throw new Error('save failed');
                this.form = { source: 'walk_in', name: '', phone: '', raw_location: '', interest: '', notes: '' };
                await this.reload();
            } catch (e) {
                alert('Could not save: ' + e.message);
            } finally {
                this.formBusy = false;
            }
        },

        async changeStatus(id, status) {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
            await fetch('/dashboard/api/catchment/' + id, {
                method: 'PATCH',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf || '',
                },
                body: JSON.stringify({ status }),
            });
            await this.loadList();
            await this.loadStats();
        },

        async regeocode(id) {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
            await fetch('/dashboard/api/catchment/' + id + '/geocode', {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf || '' },
            });
            await this.reload();
        },

        async removeEnquiry(id) {
            if (!confirm('Delete this enquiry?')) return;
            const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
            await fetch('/dashboard/api/catchment/' + id, {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf || '' },
            });
            await this.reload();
        },

        funnelCount(status) {
            const row = (this.stats.funnel || []).find(r => r.status === status);
            return row ? row.count : 0;
        },

        neighborhoodPct(count) {
            const top = (this.stats.by_neighborhood || [])[0]?.count || 1;
            return Math.min(100, Math.round((count / top) * 100));
        },

        formatWhen(ts) {
            if (!ts) return '';
            try { return new Date(ts).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' }); }
            catch (e) { return ts.substr(0, 16); }
        },
    };
}
</script>
@endsection
