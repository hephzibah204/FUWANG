<?php

namespace App\Services;

use App\Models\IdempotencyKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;

/**
 * Client idempotency keys for money-moving submits (P2-03).
 *
 * Same scope + user + key + same payload replays the original
 * result without a second debit. Same key with a different
 * payload is refused. Keys are stored hashed; payloads are stored
 * only as a hash. When the table is not migrated yet the service
 * is inert so a deploy never breaks submits before the migration
 * runs; deterministic wallet transaction ids still guard debits.
 */
class IdempotencyService
{
    public static function canonicalIdentifier(string $value): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($value)) ?? '');
    }

    public static function payloadHash(array $payload): string
    {
        $normalize = function ($value) use (&$normalize) {
            if (is_array($value)) {
                ksort($value);
                return array_map($normalize, $value);
            }
            return is_string($value) ? trim($value) : $value;
        };
        return hash('sha256', json_encode($normalize($payload)) ?: '');
    }

    /**
     * @return array{state:string, record:?IdempotencyKey}
     *  state: claimed (proceed), replay (return stored response),
     *  conflict (key reused with different payload),
     *  processing (same submit in flight), unavailable (no table)
     */
    public function claim(string $scope, ?int $userId, string $key, array $payload, int $ttlHours = 48): array
    {
        if ($key === '' || !Schema::hasTable('idempotency_keys')) {
            return ['state' => 'unavailable', 'record' => null];
        }
        $keyHash = hash('sha256', $key);
        $payloadHash = self::payloadHash($payload);

        $existing = IdempotencyKey::where('scope', $scope)
            ->where('user_id', $userId)
            ->where('key_hash', $keyHash)
            ->first();

        if ($existing && $existing->expires_at && $existing->expires_at->isPast()) {
            $existing->delete();
            $existing = null;
        }

        if ($existing) {
            return $this->verdict($existing, $payloadHash);
        }

        try {
            $record = IdempotencyKey::create([
                'scope' => $scope,
                'user_id' => $userId,
                'key_hash' => $keyHash,
                'payload_hash' => $payloadHash,
                'status' => 'processing',
                'expires_at' => now()->addHours(max(1, $ttlHours)),
            ]);
            return ['state' => 'claimed', 'record' => $record];
        } catch (QueryException) {
            // Concurrent insert won the unique index: replay its verdict.
            $winner = IdempotencyKey::where('scope', $scope)
                ->where('user_id', $userId)
                ->where('key_hash', $keyHash)
                ->first();
            return $winner
                ? $this->verdict($winner, $payloadHash)
                : ['state' => 'processing', 'record' => null];
        }
    }

    private function verdict(IdempotencyKey $record, string $payloadHash): array
    {
        if (!hash_equals($record->payload_hash, $payloadHash)) {
            return ['state' => 'conflict', 'record' => $record];
        }
        if ($record->status === 'completed') {
            return ['state' => 'replay', 'record' => $record];
        }
        // A processing claim older than the worst provider chain is
        // stale (worker died); let the caller reclaim by deleting it.
        if ($record->created_at && $record->created_at->lt(now()->subMinutes(15))) {
            $record->delete();
            return ['state' => 'processing_stale', 'record' => null];
        }
        return ['state' => 'processing', 'record' => $record];
    }

    public function complete(?IdempotencyKey $record, array $response, ?string $reference = null): void
    {
        if (!$record) {
            return;
        }
        $record->update([
            'status' => 'completed',
            'reference' => $reference ?? ($response['txId'] ?? $response['reference'] ?? $response['reference_id'] ?? null),
            'response' => $this->storable($response),
        ]);
    }

    /** Release a claim whose action never debited, so a retry can proceed. */
    public function release(?IdempotencyKey $record): void
    {
        $record?->delete();
    }

    private function storable(array $response): array
    {
        // Store only a replay stub + reference. Full identity records
        // must never sit in idempotency storage; callers re-fetch the
        // record by reference_id/result_id via GET /verifications/{id}.
        $result = is_array($response['result'] ?? null) ? $response['result'] : [];
        return array_filter([
            'ok' => $response['ok'] ?? null,
            'pending' => $response['pending'] ?? null,
            'txId' => $response['txId'] ?? null,
            'refunded' => $response['refunded'] ?? null,
            'message' => $response['message'] ?? null,
            'result' => array_filter([
                'status' => $result['status'] ?? null,
                'result_id' => $result['result_id'] ?? null,
                'reference_id' => $result['reference_id'] ?? null,
            ], fn ($v) => $v !== null),
        ], fn ($v) => $v !== null && $v !== []);
    }
}
