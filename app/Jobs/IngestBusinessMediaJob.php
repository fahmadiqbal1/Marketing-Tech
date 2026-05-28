<?php

namespace App\Jobs;

use App\Models\Business;
use App\Models\BusinessMediaAsset;
use App\Services\AI\AnthropicService;
use App\Services\AiCostTrackerService;
use App\Services\Media\MediaGenerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Comprehends a piece of media the owner sent (already downloaded to storage)
 * and turns it into a usable BusinessMediaAsset:
 *
 *   image → Claude Vision describes it + classifies (team photo? equipment?
 *           interior? service demo?) + tags. If it's equipment/product, an
 *           enhanced version AND a background-removed version are produced so
 *           campaigns can drop the item onto branded backgrounds.
 *   video → first frame extracted via ffmpeg + Claude Vision on the frame +
 *           duration noted. Video is reference-only (understand the setup),
 *           not auto-published.
 *
 * Owner's rule: photos must always have background removed OR improved before
 * being used in a campaign. We satisfy that at ingest by pre-producing both
 * an enhanced copy and (for product/equipment shots) a cutout copy, recording
 * their keys on the asset so the content pipeline can pick the right one.
 */
class IngestBusinessMediaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 2;
    public int $timeout = 180;

    public function __construct(
        public readonly string  $businessId,
        public readonly string  $storageKey,
        public readonly string  $mediaType,        // image | video | audio
        public readonly ?string $ownerCaption = null,
        public readonly ?string $linkedQuestionId = null,
        public readonly string  $source = 'telegram',
    ) {
        $this->onQueue('media');
    }

    public function handle(
        AnthropicService       $anthropic,
        AiCostTrackerService   $costs,
        MediaGenerationService $media,
    ): void {
        $business = Business::find($this->businessId);
        if (! $business) return;

        // Avoid duplicate ingestion of the same file
        if (BusinessMediaAsset::withoutGlobalScopes()
            ->where('business_id', $this->businessId)
            ->where('storage_key', $this->storageKey)
            ->exists()) {
            return;
        }

        $description    = null;
        $extractedFacts = [];
        $tags           = [];
        $linkedDimension = null;
        $assetMeta      = [];

        // ── Resolve an image to run Vision on ────────────────────────────
        // For video, extract the first frame via ffmpeg.
        $imageKeyForVision = null;
        if ($this->mediaType === 'image') {
            $imageKeyForVision = $this->storageKey;
        } elseif ($this->mediaType === 'video') {
            $imageKeyForVision = $this->extractVideoFrame($this->storageKey);
            $assetMeta['frame_key'] = $imageKeyForVision;
        }

        // ── Claude Vision: describe + classify ───────────────────────────
        if ($imageKeyForVision && $costs->canSpend($business, 0.03) !== 'capped') {
            try {
                $bytes  = $this->readBytes($imageKeyForVision);
                $b64    = base64_encode($bytes);
                $anthropic->forBusiness($business->id);
                $vision = $anthropic->visionDescribe(
                    base64Image: $b64,
                    mediaType:   'image/jpeg',
                    businessName: $business->name,
                );
                $description     = $vision['description']     ?? null;
                $extractedFacts  = $vision['facts']           ?? [];
                $tags            = $vision['tags']            ?? [];
                $linkedDimension = $vision['linked_dimension'] ?? null;
            } catch (\Throwable $e) {
                Log::warning('[IngestBusinessMedia] vision failed', [
                    'business' => $business->slug,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        // ── Pre-process images per owner rule (enhance + cutout) ─────────
        if ($this->mediaType === 'image') {
            try {
                $enhanced = $media->forBusiness($business->id)->enhanceImage($this->storageKey);
                if (! empty($enhanced['storage_key'])) {
                    $assetMeta['enhanced_key'] = $enhanced['storage_key'];
                }
            } catch (\Throwable $e) {
                Log::info('[IngestBusinessMedia] enhance skipped: ' . $e->getMessage());
            }

            // Background removal only for equipment/product shots (cutouts are
            // useless for interiors/team photos).
            $isProduct = (bool) ($extractedFacts['is_equipment'] ?? false)
                       || (bool) ($extractedFacts['is_product'] ?? false);
            if ($isProduct) {
                try {
                    $cutout = $media->forBusiness($business->id)->removeBackground($this->storageKey);
                    if (! empty($cutout['storage_key'])) {
                        $assetMeta['cutout_key'] = $cutout['storage_key'];
                    }
                } catch (\Throwable $e) {
                    Log::info('[IngestBusinessMedia] bg-removal skipped: ' . $e->getMessage());
                }
            }
        }

        $asset = BusinessMediaAsset::create([
            'id'                 => (string) Str::uuid(),
            'business_id'        => $business->id,
            'storage_key'        => $this->storageKey,
            'media_type'         => $this->mediaType,
            'source'             => $this->source,
            'owner_caption'      => $this->ownerCaption,
            'ai_description'     => $description,
            'extracted_facts'    => $extractedFacts ?: null,
            'tags'               => $tags ?: null,
            'linked_dimension'   => $linkedDimension,
            'linked_question_id' => $this->linkedQuestionId,
            'file_size_bytes'    => $this->fileSize($this->storageKey),
            'metadata'           => $assetMeta ?: null,
        ]);

        // Record the asset INTO its profile dimension so the assessor knows it
        // was provided and stops re-asking for it (the "send your logo 4 times"
        // loop was caused by media never reaching the dimension). We append a
        // compact marker under the dimension's `_media` bucket.
        if ($linkedDimension && in_array($linkedDimension, array_keys(\App\Models\BusinessProfile::DIMENSION_WEIGHTS), true)) {
            $profile = app(\App\Services\BusinessProfileService::class)->for($business->id);
            $dim     = (array) ($profile->{$linkedDimension} ?? []);
            $dim['_media']   ??= [];
            $dim['_media'][] = [
                'asset_id'    => $asset->id,
                'type'        => $this->mediaType,
                'description' => $description,
                'tags'        => $tags,
                'storage_key' => $this->storageKey,
            ];
            $profile->{$linkedDimension} = $dim;
            $profile->saveQuietly();
        }

        Log::info('[IngestBusinessMedia] ingested', [
            'business'    => $business->slug,
            'asset_id'    => $asset->id,
            'type'        => $this->mediaType,
            'tags'        => $tags,
            'dimension'   => $linkedDimension,
            'has_cutout'  => isset($assetMeta['cutout_key']),
        ]);

        // Re-assess the profile — a clear photo of, say, the lab equipment can
        // raise the services/visual_identity confidence on its own.
        \App\Jobs\AssessBusinessProfileJob::dispatch($business->id);
    }

    private function extractVideoFrame(string $videoKey): ?string
    {
        try {
            $bytes  = $this->readBytes($videoKey);
            $tmpIn  = storage_path('app/temp/' . Str::uuid() . '.mp4');
            $tmpOut = storage_path('app/temp/' . Str::uuid() . '.jpg');
            @mkdir(dirname($tmpIn), 0775, true);
            file_put_contents($tmpIn, $bytes);

            // Grab a frame ~1s in (avoids black intro frames).
            exec('ffmpeg -y -ss 1 -i ' . escapeshellarg($tmpIn) . ' -frames:v 1 ' . escapeshellarg($tmpOut) . ' 2>&1', $o, $code);
            @unlink($tmpIn);
            if ($code !== 0 || ! file_exists($tmpOut)) {
                return null;
            }
            $frameKey = 'generated/frames/' . Str::uuid() . '.jpg';
            $frameBytes = file_get_contents($tmpOut);
            @unlink($tmpOut);
            try {
                Storage::disk('minio')->put($frameKey, $frameBytes);
            } catch (\Throwable) {
                Storage::put($frameKey, $frameBytes);
            }
            return $frameKey;
        } catch (\Throwable $e) {
            Log::warning('[IngestBusinessMedia] frame extraction failed: ' . $e->getMessage());
            return null;
        }
    }

    private function readBytes(string $key): string
    {
        try {
            return Storage::disk('minio')->get($key);
        } catch (\Throwable) {
            return Storage::get($key);
        }
    }

    private function fileSize(string $key): ?int
    {
        try {
            return Storage::disk('minio')->size($key);
        } catch (\Throwable) {
            try { return Storage::size($key); } catch (\Throwable) { return null; }
        }
    }
}
