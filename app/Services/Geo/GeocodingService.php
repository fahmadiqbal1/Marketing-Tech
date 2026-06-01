<?php

namespace App\Services\Geo;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Geocoding for the Patient Catchment Map.
 *
 * v1 uses OpenStreetMap's Nominatim — free, no API key required. Honours OSM's
 * usage policy: identifying User-Agent + cached results (30 days) so we never
 * hammer the service for the same query twice.
 *
 * Pluggable by env (GEOCODER_PROVIDER): nominatim (default), with adapter
 * stubs for mapbox / google added later without touching callers.
 */
class GeocodingService
{
    /** Default centre used when caller asks for a city anchor. */
    public const DEFAULT_CITY    = 'Faisalabad';
    public const DEFAULT_COUNTRY = 'Pakistan';

    /**
     * Geocode a free-text location. Caller can pass a city/country to bias the
     * search ("Madina Town" + "Faisalabad, Pakistan" → the right Madina Town).
     *
     * @return array{lat: float, lng: float, display_name: string, neighborhood: ?string, city: ?string, precision: string, provider: string}|null
     */
    public function geocode(string $query, ?string $city = null, ?string $country = null): ?array
    {
        $query = trim($query);
        if ($query === '') {
            return null;
        }

        $city    = $city    ?? self::DEFAULT_CITY;
        $country = $country ?? self::DEFAULT_COUNTRY;

        $cacheKey = 'geocode:' . md5(strtolower("{$query}|{$city}|{$country}"));
        $cached   = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached + ['cached' => true];
        }

        $provider = strtolower((string) (config('services.geocoder.provider') ?? env('GEOCODER_PROVIDER', 'nominatim')));
        $result   = match ($provider) {
            'nominatim' => $this->geocodeNominatim($query, $city, $country),
            default     => $this->geocodeNominatim($query, $city, $country),
        };

        if ($result !== null) {
            Cache::put($cacheKey, $result, now()->addDays(30));
        }
        return $result;
    }

    /**
     * Nominatim adapter. Required: identifying User-Agent + 1 req/sec at most;
     * the cache above means we rarely hit it twice for the same string.
     */
    private function geocodeNominatim(string $query, string $city, string $country): ?array
    {
        // Bias: include city + country if not already mentioned, so "Madina Town"
        // resolves to the Faisalabad one and not the Karachi/Lahore one.
        $augmented = stripos($query, $city) !== false || stripos($query, $country) !== false
            ? $query
            : "{$query}, {$city}, {$country}";

        try {
            $resp = Http::withHeaders([
                'User-Agent' => 'Marketing-Tech Catchment (' . config('app.url', 'aviva') . ')',
                'Accept'     => 'application/json',
            ])->timeout(10)->get('https://nominatim.openstreetmap.org/search', [
                'q'              => $augmented,
                'format'         => 'json',
                'limit'          => 1,
                'addressdetails' => 1,
                'countrycodes'   => 'pk',
            ]);

            if ($resp->failed()) {
                Log::info('[Geocoder] nominatim http ' . $resp->status());
                return null;
            }

            $rows = $resp->json() ?? [];
            $first = $rows[0] ?? null;
            if (! is_array($first) || empty($first['lat']) || empty($first['lon'])) {
                return null;
            }

            $addr = (array) ($first['address'] ?? []);
            $neighborhood = $addr['neighbourhood'] ?? $addr['suburb'] ?? $addr['quarter'] ?? $addr['city_district'] ?? null;
            $foundCity    = $addr['city']         ?? $addr['town']   ?? $addr['village']  ?? $city;
            $type         = (string) ($first['type'] ?? 'unknown');
            $precision    = match (true) {
                in_array($type, ['house', 'building'], true)             => 'point',
                in_array($type, ['road', 'street'], true)                => 'street',
                in_array($type, ['suburb', 'neighbourhood', 'quarter'], true) => 'neighborhood',
                in_array($type, ['city', 'town', 'village', 'administrative'], true) => 'city',
                default                                                   => 'neighborhood',
            };

            return [
                'lat'           => (float) $first['lat'],
                'lng'           => (float) $first['lon'],
                'display_name'  => (string) ($first['display_name'] ?? $augmented),
                'neighborhood'  => $neighborhood ? (string) $neighborhood : null,
                'city'          => (string) $foundCity,
                'precision'     => $precision,
                'provider'      => 'nominatim',
            ];
        } catch (\Throwable $e) {
            Log::info('[Geocoder] failed: ' . $e->getMessage());
            return null;
        }
    }
}
