<?php

namespace App\Models;

use App\Workflows\ExecutionEnvelope;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Durable proof that an external / irreversible action was attempted and how it
 * ended. Claim before you act; settle after.
 *
 *   $receipt = ExecutionReceipt::claim($key, self::KIND_SOCIAL_PUBLISH, ...);
 *   if ($receipt === null) { ...someone already claimed this key — do not act... }
 *   try   { $res = $api->publish(); $receipt->succeed($res['id'], $res['url'], $res); }
 *   catch { $receipt->fail($e->getMessage()); }
 */
class ExecutionReceipt extends Model
{
    use HasUuids;

    public const KIND_SOCIAL_PUBLISH     = 'social_publish';
    public const KIND_WORKFLOW_EXECUTION = 'workflow_execution';
    public const KIND_NO_EXTERNAL_ACTION = 'no_external_action';

    public const STATUS_IN_FLIGHT = 'in_flight';
    public const STATUS_SUCCEEDED = 'succeeded';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_SIMULATED = 'simulated';
    public const STATUS_SKIPPED   = 'skipped';

    /** Terminal states that must NOT be retried under the same key. */
    public const SETTLED_STATES = [self::STATUS_SUCCEEDED, self::STATUS_SIMULATED, self::STATUS_SKIPPED];

    protected $fillable = [
        'business_id', 'kind', 'idempotency_key',
        'subject_type', 'subject_id', 'status',
        'platform', 'account_id',
        'external_id', 'external_url',
        'attempt', 'request', 'response', 'error', 'occurred_at',
    ];

    protected $casts = [
        'request'     => 'array',
        'response'    => 'array',
        'attempt'     => 'integer',
        'occurred_at' => 'datetime',
    ];

    /**
     * Atomically claim the right to perform an action.
     *
     * Returns the claimed receipt, or NULL when the key is already taken —
     * meaning another attempt is in flight or already settled. The caller must
     * treat NULL as "do not perform the action".
     */
    public static function claim(
        string $idempotencyKey,
        string $kind,
        ?string $businessId,
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $attributes = [],
    ): ?self {
        try {
            // Wrapped in a transaction so the expected unique violation is
            // contained. On PostgreSQL a failed statement aborts the whole
            // enclosing transaction ("current transaction is aborted, commands
            // ignored"), so an unguarded duplicate claim would poison any
            // transaction the caller had already opened. Nested here, Laravel
            // issues a SAVEPOINT and rolls back only to it.
            return DB::transaction(fn () => static::create(array_merge([
                'business_id'     => $businessId,
                'kind'            => $kind,
                'idempotency_key' => $idempotencyKey,
                'subject_type'    => $subjectType,
                'subject_id'      => $subjectId,
                'status'          => self::STATUS_IN_FLIGHT,
                'attempt'         => 1,
                'occurred_at'     => now(),
            ], $attributes)));
        } catch (QueryException $e) {
            // 23505 = unique_violation. Anything else is a real failure.
            if (($e->errorInfo[0] ?? null) !== '23505' && ! str_contains($e->getMessage(), 'Unique')) {
                throw $e;
            }

            Log::info('ExecutionReceipt: duplicate claim rejected', [
                'idempotency_key' => $idempotencyKey,
                'kind'            => $kind,
            ]);

            return null;
        }
    }

    /**
     * Claim, or hand back the existing receipt so the caller can decide.
     * @return array{0: ?self, 1: ?self} [claimed, existing]
     */
    public static function claimOrExisting(
        string $idempotencyKey,
        string $kind,
        ?string $businessId,
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $attributes = [],
    ): array {
        $claimed = static::claim($idempotencyKey, $kind, $businessId, $subjectType, $subjectId, $attributes);

        if ($claimed !== null) {
            return [$claimed, null];
        }

        return [null, static::where('idempotency_key', $idempotencyKey)->first()];
    }

    public static function forEnvelope(
        ExecutionEnvelope $envelope,
        string $operation,
        string $kind,
        array $keyParts = [],
        ?string $subjectType = null,
        ?string $subjectId = null,
        array $attributes = [],
    ): array {
        return static::claimOrExisting(
            $envelope->idempotencyKey($operation, $keyParts),
            $kind,
            $envelope->businessId,
            $subjectType,
            $subjectId,
            array_merge(['request' => $envelope->toArray()], $attributes),
        );
    }

    // ── Settlement ────────────────────────────────────────────────

    public function succeed(?string $externalId, ?string $url = null, array $response = []): self
    {
        $this->update([
            'status'       => self::STATUS_SUCCEEDED,
            'external_id'  => $externalId,
            'external_url' => $url,
            'response'     => $response,
            'error'        => null,
            'occurred_at'  => now(),
        ]);

        return $this;
    }

    public function simulate(array $response = []): self
    {
        $this->update([
            'status'      => self::STATUS_SIMULATED,
            'response'    => $response,
            'occurred_at' => now(),
        ]);

        return $this;
    }

    public function skip(string $reason): self
    {
        $this->update([
            'status'      => self::STATUS_SKIPPED,
            'error'       => $reason,
            'occurred_at' => now(),
        ]);

        return $this;
    }

    /**
     * Mark this attempt failed. `$releaseKey` deletes the receipt so a later
     * retry may claim it again — correct only when we are certain the external
     * action did NOT happen (e.g. rate-limited before the call).
     */
    public function fail(string $error, bool $releaseKey = false): self
    {
        if ($releaseKey) {
            $this->delete();
            return $this;
        }

        $this->update([
            'status'      => self::STATUS_FAILED,
            'error'       => substr($error, 0, 2000),
            'occurred_at' => now(),
        ]);

        return $this;
    }

    public function isSettled(): bool
    {
        return in_array($this->status, self::SETTLED_STATES, true);
    }

    public function business(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
