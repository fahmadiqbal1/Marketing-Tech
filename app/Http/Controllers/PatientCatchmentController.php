<?php

namespace App\Http\Controllers;

use App\Models\PatientEnquiry;
use App\Services\Geo\GeocodingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Patient Catchment — backs the Leaflet map + the sidebar form/stats panels.
 *
 * Tenant isolation comes from BusinessScope on PatientEnquiry. The map endpoint
 * caps payloads (max ~2000 markers) to keep the page snappy; pagination is used
 * for the list/table.
 */
class PatientCatchmentController extends Controller
{
    /** ── Paginated list / table view ─────────────────────────────────────── */
    public function index(Request $request): \Illuminate\Http\JsonResponse
    {
        $q = PatientEnquiry::query()->orderByDesc('created_at');

        if ($s = $request->query('status'))   $q->where('status', $s);
        if ($s = $request->query('source'))   $q->where('source', $s);
        if ($s = $request->query('interest')) $q->where('interest', $s);

        if ($search = trim((string) $request->query('search'))) {
            $safe = addcslashes($search, '%_\\');
            $q->where(function ($w) use ($safe) {
                $w->where('name', 'ilike', "%{$safe}%")
                  ->orWhere('phone', 'ilike', "%{$safe}%")
                  ->orWhere('raw_location', 'ilike', "%{$safe}%")
                  ->orWhere('neighborhood', 'ilike', "%{$safe}%")
                  ->orWhere('notes', 'ilike', "%{$safe}%");
            });
        }

        $page    = max(1, (int) $request->query('page', 1));
        $perPage = 25;
        $rows    = $q->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data'         => $rows->items(),
            'current_page' => $rows->currentPage(),
            'last_page'    => $rows->lastPage(),
            'total'        => $rows->total(),
        ]);
    }

    /** ── Markers for the map (lat/lng only, capped for perf) ─────────────── */
    public function markers(): \Illuminate\Http\JsonResponse
    {
        $rows = PatientEnquiry::query()
            ->whereNotNull('lat')->whereNotNull('lng')
            ->orderByDesc('created_at')
            ->limit(2000)
            ->get(['id', 'lat', 'lng', 'name', 'source', 'interest', 'status', 'neighborhood', 'created_at', 'geocode_precision']);

        return response()->json([
            'markers' => $rows->map(fn ($r) => [
                'id'        => $r->id,
                'lat'       => (float) $r->lat,
                'lng'       => (float) $r->lng,
                'name'      => $r->name,
                'source'    => $r->source,
                'interest'  => $r->interest,
                'status'    => $r->status,
                'neighborhood' => $r->neighborhood,
                'when'      => optional($r->created_at)?->diffForHumans(),
                'precision' => $r->geocode_precision,
            ])->values(),
        ]);
    }

    /** ── Aggregations powering the sidebar stats panels ──────────────────── */
    public function stats(): \Illuminate\Http\JsonResponse
    {
        $total = (int) PatientEnquiry::query()->count();
        $geocoded = (int) PatientEnquiry::query()->whereNotNull('lat')->count();

        $byNeighborhood = PatientEnquiry::query()
            ->selectRaw('coalesce(neighborhood, \'(unknown)\') AS neighborhood, count(*) AS c')
            ->groupBy('neighborhood')
            ->orderByDesc('c')
            ->limit(8)
            ->get()
            ->map(fn ($r) => ['neighborhood' => $r->neighborhood, 'count' => (int) $r->c]);

        $bySource = PatientEnquiry::query()
            ->selectRaw('source, count(*) AS c')
            ->groupBy('source')
            ->orderByDesc('c')
            ->get()
            ->map(fn ($r) => ['source' => $r->source, 'count' => (int) $r->c]);

        $byStatus = PatientEnquiry::query()
            ->selectRaw('status, count(*) AS c')
            ->groupBy('status')
            ->orderByDesc('c')
            ->get()
            ->map(fn ($r) => ['status' => $r->status, 'count' => (int) $r->c]);

        $byInterest = PatientEnquiry::query()
            ->whereNotNull('interest')
            ->selectRaw('interest, count(*) AS c')
            ->groupBy('interest')
            ->orderByDesc('c')
            ->limit(8)
            ->get()
            ->map(fn ($r) => ['interest' => $r->interest, 'count' => (int) $r->c]);

        $last7  = (int) PatientEnquiry::query()->where('created_at', '>=', now()->subDays(7))->count();
        $last30 = (int) PatientEnquiry::query()->where('created_at', '>=', now()->subDays(30))->count();

        $funnelOrder = ['new', 'contacted', 'booked', 'visited', 'converted', 'lost'];
        $funnel = [];
        $byStatusMap = collect($byStatus)->keyBy('status');
        foreach ($funnelOrder as $s) {
            $funnel[] = ['status' => $s, 'count' => (int) ($byStatusMap[$s]['count'] ?? 0)];
        }

        return response()->json([
            'total'           => $total,
            'geocoded'        => $geocoded,
            'pending_geocode' => $total - $geocoded,
            'by_neighborhood' => $byNeighborhood,
            'by_source'       => $bySource,
            'by_status'       => $byStatus,
            'by_interest'     => $byInterest,
            'last_7d'         => $last7,
            'last_30d'        => $last30,
            'funnel'          => $funnel,
        ]);
    }

    /** ── Create an enquiry + try to geocode it now (graceful on failure) ── */
    public function store(Request $request, GeocodingService $geo): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate([
            'source'       => ['required', Rule::in(PatientEnquiry::SOURCES)],
            'source_ref'   => ['nullable', 'string', 'max:80'],
            'name'         => ['nullable', 'string', 'max:120'],
            'phone'        => ['nullable', 'string', 'max:40'],
            'raw_location' => ['nullable', 'string', 'max:200'],
            'interest'     => ['nullable', 'string', 'max:80'],
            'status'       => ['nullable', Rule::in(PatientEnquiry::STATUSES)],
            'notes'        => ['nullable', 'string', 'max:2000'],
            'city'         => ['nullable', 'string', 'max:80'],
            'country'      => ['nullable', 'string', 'max:80'],
        ]);

        $enquiry = new PatientEnquiry();
        $enquiry->fill(array_filter($data, fn ($v) => $v !== null));
        $enquiry->status = $data['status'] ?? 'new';
        $enquiry->city    = $data['city']    ?? GeocodingService::DEFAULT_CITY;
        $enquiry->country = $data['country'] ?? GeocodingService::DEFAULT_COUNTRY;
        $enquiry->save();

        if (! empty($data['raw_location'])) {
            $this->tryGeocode($enquiry, $geo);
        }

        return response()->json(['enquiry' => $enquiry->fresh()]);
    }

    /** ── Update status / notes / interest ────────────────────────────────── */
    public function update(Request $request, string $id): \Illuminate\Http\JsonResponse
    {
        $enquiry = PatientEnquiry::query()->findOrFail($id);

        $data = $request->validate([
            'status'   => ['nullable', Rule::in(PatientEnquiry::STATUSES)],
            'notes'    => ['nullable', 'string', 'max:2000'],
            'interest' => ['nullable', 'string', 'max:80'],
            'name'     => ['nullable', 'string', 'max:120'],
            'phone'    => ['nullable', 'string', 'max:40'],
        ]);

        $enquiry->fill(array_filter($data, fn ($v) => $v !== null))->save();
        return response()->json(['enquiry' => $enquiry->fresh()]);
    }

    /** ── Re-geocode (after fixing the raw_location) ─────────────────────── */
    public function geocode(string $id, GeocodingService $geo): \Illuminate\Http\JsonResponse
    {
        $enquiry = PatientEnquiry::query()->findOrFail($id);
        $ok      = $this->tryGeocode($enquiry, $geo);
        return response()->json(['ok' => $ok, 'enquiry' => $enquiry->fresh()]);
    }

    /** ── Soft delete ─────────────────────────────────────────────────────── */
    public function destroy(string $id): \Illuminate\Http\JsonResponse
    {
        $enquiry = PatientEnquiry::query()->findOrFail($id);
        $enquiry->delete();
        return response()->json(['ok' => true]);
    }

    // ─── helpers ──────────────────────────────────────────────────────────

    private function tryGeocode(PatientEnquiry $enquiry, GeocodingService $geo): bool
    {
        if (empty($enquiry->raw_location)) return false;
        try {
            $hit = $geo->geocode((string) $enquiry->raw_location, $enquiry->city, $enquiry->country);
            if (! $hit) return false;

            $enquiry->lat                  = $hit['lat'];
            $enquiry->lng                  = $hit['lng'];
            $enquiry->normalized_location  = $hit['display_name'];
            $enquiry->neighborhood         = $hit['neighborhood'] ?? $enquiry->neighborhood;
            $enquiry->city                 = $hit['city'] ?? $enquiry->city;
            $enquiry->geocode_provider     = $hit['provider'];
            $enquiry->geocode_precision    = $hit['precision'];
            $enquiry->geocoded_at          = now();
            $enquiry->save();
            return true;
        } catch (\Throwable $e) {
            Log::info('[Catchment] geocode failed: ' . $e->getMessage());
            return false;
        }
    }
}
