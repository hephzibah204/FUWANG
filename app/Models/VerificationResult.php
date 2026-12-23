<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class VerificationResult extends Model
{
    use LogsActivity;

    protected static function booted(): void
    {
        static::creating(function (self $r) {
            if (empty($r->public_id)) $r->public_id = 'vrf_' . bin2hex(random_bytes(16));
            if (empty($r->reference_id)) $r->reference_id = 'VRF-' . strtoupper(bin2hex(random_bytes(8)));
        });
        // Legacy plaintext response_data upgrades to ciphertext on
        // the next save, even when only another field changed.
        static::saving(function (self $r) {
            $raw = $r->getAttributes()['response_data'] ?? null;
            if (is_string($raw) && $raw !== '' && ! str_starts_with($raw, \App\Casts\EncryptedJson::PREFIX)) {
                $decoded = json_decode($raw, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $r->response_data = $decoded;
                }
            }
        });
        // Signed developer webhooks on terminal clearance/validation.
        static::updated(function (self $r) {
            if (! $r->wasChanged('status') || ! $r->isTerminal() || ! $r->user_id) return;
            $kind = in_array($r->service_type, ['ipe_clearance', 'clearance'], true) ? 'clearance'
                : (in_array($r->service_type, ['validation', 'nin_validation'], true) ? 'validation' : null);
            if (! $kind) return;
            $event = $kind . ($r->isSuccessful() ? '.completed' : '.failed');
            app(\App\Services\DeveloperApi\DeveloperWebhookService::class)->dispatch((int) $r->user_id, $event, [
                'result_id' => $r->id, 'reference_id' => $r->reference_id,
                'status' => $r->canonical(), 'poll' => '/api/v1/verifications/' . ($r->public_id ?: $r->id), 'id' => $r->public_id,
            ]);
        });
    }

    // Canonical status vocabulary (Batch 12, P2-14). Writers emit only
    // these; readers accept the legacy aliases below during transition.
    public const STATUS_SUCCESSFUL = 'successful';
    public const STATUS_FAILED = 'failed';
    public const STATUS_PENDING = 'pending';
    public const STATUS_WAITING = 'waiting_for_review';
    public const CANONICAL_STATUSES = [self::STATUS_SUCCESSFUL, self::STATUS_FAILED, self::STATUS_PENDING, self::STATUS_WAITING];
    public const SUCCESS_ALIASES = ['successful', 'success', 'completed', 'approved'];
    public const FAILED_ALIASES = ['failed', 'failure', 'error', 'rejected'];
    public const PENDING_ALIASES = ['pending', 'waiting_for_review', 'processing', 'in_progress', 'queued'];

    public static function canonicalStatus(?string $status): ?string
    {
        $v = strtolower(trim((string) $status));
        return match (true) {
            in_array($v, self::SUCCESS_ALIASES, true) => self::STATUS_SUCCESSFUL,
            in_array($v, self::FAILED_ALIASES, true) => self::STATUS_FAILED,
            $v === self::STATUS_WAITING => self::STATUS_WAITING,
            in_array($v, self::PENDING_ALIASES, true) => self::STATUS_PENDING,
            $v === '' => null,
            default => $v,
        };
    }

    public function canonical(): ?string { return self::canonicalStatus($this->status); }
    public function isSuccessful(): bool { return $this->canonical() === self::STATUS_SUCCESSFUL; }
    public function isFailed(): bool { return $this->canonical() === self::STATUS_FAILED; }
    public function isTerminal(): bool { return in_array($this->canonical(), [self::STATUS_SUCCESSFUL, self::STATUS_FAILED], true); }
    public function isPendingLike(): bool { return in_array($this->canonical(), [self::STATUS_PENDING, self::STATUS_WAITING], true); }

    public function scopeSuccessful($q) { return $q->whereIn('status', self::SUCCESS_ALIASES); }
    public function scopeFailed($q) { return $q->whereIn('status', self::FAILED_ALIASES); }
    public function scopePendingLike($q) { return $q->whereIn('status', self::PENDING_ALIASES); }
    public function scopeTerminal($q) { return $q->whereIn('status', array_merge(self::SUCCESS_ALIASES, self::FAILED_ALIASES)); }

    /**
     * Conditional state transition (P1-36): terminal records are
     * immutable here; a late poll can never flip successful/failed.
     */
    public function transitionTo(string $status, array $attributes = []): bool
    {
        $target = self::canonicalStatus($status);
        if ($target === null || !in_array($target, self::CANONICAL_STATUSES, true)) return false;
        if ($this->isTerminal()) return $this->canonical() === $target;
        $affected = static::query()->whereKey($this->getKey())
            ->whereIn('status', self::PENDING_ALIASES)
            ->update(array_merge($attributes, ['status' => $target, 'updated_at' => now()]));
        if ($affected) { $this->forceFill(array_merge($attributes, ['status' => $target]))->syncOriginal(); }
        return (bool) $affected;
    }

    /** One message extractor for nested provider payloads (P1-40). */
    public static function extractMessage(mixed $value, string $fallback = 'Request failed. Please try again shortly.'): string
    {
        if (is_string($value) && trim($value) !== '') return trim($value);
        if (is_array($value)) {
            foreach (['message', 'detail', 'error', 'reason'] as $k) {
                if (array_key_exists($k, $value)) { $m = self::extractMessage($value[$k], ''); if ($m !== '') return $m; }
            }
            foreach ($value as $item) { $m = self::extractMessage($item, ''); if ($m !== '') return $m; }
        }
        if (is_scalar($value) && trim((string) $value) !== '') return trim((string) $value);
        return $fallback;
    }

    protected function status(): Attribute
    {
        return Attribute::make(set: fn ($value) => self::canonicalStatus(is_string($value) ? $value : null) ?? $value);
    }

    protected $fillable = [
        'user_id',
        'service_type',
        'identifier',
        'provider_name',
        'response_data',
        'status',
        'reference_id',
        'public_id',
        'report_path',
        'admin_note',
        'consent_method',
        'consent_obtained_at',
        'consent_reason',
        'amount_charged_kobo',
        'data_erased_at',
    ];

    protected $casts = [
        // Encrypted at rest; plaintext legacy rows still read (cast fallback).
        'response_data' => \App\Casts\EncryptedJson::class,
        'consent_obtained_at' => 'datetime',
        'data_erased_at' => 'datetime',
        'amount_charged_kobo' => 'integer',
    ];

    protected $appends = [
        'resolved_new_tracking_id',
    ];

    /**
     * Provider payloads sometimes carry their message as a nested array.
     * admin_note is a string column; coerce anything non-string to a
     * readable string so a save can never die with "Array to string
     * conversion" (personalization setup, 2026-12-10).
     */
    protected function adminNote(): Attribute
    {
        return Attribute::make(
            set: function ($value) {
                if ($value === null || is_string($value)) {
                    return $value;
                }
                if (is_array($value)) {
                    foreach ($value as $item) {
                        if (is_string($item) && trim($item) !== '') {
                            return $item;
                        }
                    }
                    return json_encode($value) ?: null;
                }
                return is_scalar($value) ? (string) $value : null;
            }
        );
    }

    /**
     * Robustly extract a newly assigned tracking ID from any response payload or nested structure.
     */
    public static function extractNewTrackingId(mixed $payload, ?string $originalTrackingId = null): ?string
    {
        if (empty($payload)) {
            return null;
        }

        $orig = $originalTrackingId ? trim(strtoupper($originalTrackingId)) : null;

        // If string passed, check regex for tracking ID patterns
        if (is_string($payload)) {
            // Check for explicit "new tracking id: XXX" or "tracking id: XXX"
            if (preg_match('/(?:new\s*(?:tracking\s*(?:id|no|number)?|tid|id)?[:\s=]+)([A-Z0-9]{8,35})/i', $payload, $m)) {
                $candidate = trim(strtoupper($m[1]));
                if (!$orig || $candidate !== $orig) {
                    return $candidate;
                }
            }
            return null;
        }

        if (!is_array($payload)) {
            return null;
        }

        // 1. Direct candidate keys
        $candidateKeys = [
            'new_tracking_id',
            'newTrackingID',
            'newTrackingId',
            'new_tracking',
            'new_tid',
            'newTrackingNumber',
            'new_tracking_number',
            'assigned_tracking_id',
            'cleared_tracking_id',
            'new_nin',
            'newNIN',
            'newNin',
        ];

        foreach ($candidateKeys as $k) {
            if (!empty($payload[$k]) && is_string($payload[$k])) {
                $val = trim($payload[$k]);
                if (strlen($val) >= 7 && (!$orig || strtoupper($val) !== $orig)) {
                    return $val;
                }
            }
        }

        // Check 'reply' key (used by RobostTech IPE clearance status e.g. "reply": "2GVZ0SI8KO000VK")
        if (!empty($payload['reply']) && is_string($payload['reply'])) {
            $reply = trim($payload['reply']);
            if (preg_match('/^[A-Z0-9]{7,35}$/i', $reply) && (!$orig || strtoupper($reply) !== $orig)) {
                return strtoupper($reply);
            }
        }

        // 2. Check known sub-objects
        $nestedSections = ['data', 'response', 'api_response', 'provider_last_status', 'robosttech_sync', 'payload', 'result'];
        foreach ($nestedSections as $section) {
            if (!empty($payload[$section]) && (is_array($payload[$section]) || is_string($payload[$section]))) {
                $nestedVal = self::extractNewTrackingId($payload[$section], $originalTrackingId);
                if ($nestedVal) {
                    return $nestedVal;
                }
            }
        }

        // 3. Check any "tracking_id" or "trackingID" field if it exists and differs from original
        foreach (['tracking_id', 'trackingID', 'trackingId', 'tracking_no', 'trackingNumber'] as $k) {
            if (!empty($payload[$k]) && is_string($payload[$k])) {
                $val = trim($payload[$k]);
                if ($orig && strtoupper($val) !== $orig && strlen($val) >= 7) {
                    return $val;
                }
            }
        }

        // 4. Check status/message/note text fields for embedded new tracking ID
        foreach (['message', 'admin_note', 'remarks', 'comment', 'detail', 'details'] as $field) {
            if (!empty($payload[$field]) && is_string($payload[$field])) {
                $found = self::extractNewTrackingId($payload[$field], $originalTrackingId);
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Dynamic attribute to get resolved new tracking ID for this verification record.
     */
    public function getResolvedNewTrackingIdAttribute(): ?string
    {
        $data = $this->response_data ?? [];
        return self::extractNewTrackingId($data, $this->identifier)
            ?: self::extractNewTrackingId($this->admin_note, $this->identifier);
    }

    public function getProviderNameAttribute($value)
    {
        if (request()->is('admin*') || request()->is('api/admin*')) {
            return $value;
        }

        return \App\Support\NetworkBandResolver::resolve($value);
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Never log the identity payload or the identifier itself:
        // response_data holds the full record/photo, identifier is
        // the NIN/BVN. Reference/status/charge/consent are enough
        // for an audit trail.
        return LogOptions::defaults()
            ->logOnly(['service_type', 'status', 'reference_id', 'public_id',
                'consent_method', 'consent_reason', 'amount_charged_kobo', 'data_erased_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /**
     * Retention / erasure: strip the identity payload, photo (inside
     * response_data), report and identifier, keeping reference,
     * status, charge and consent attestation for billing/audit.
     */
    public function erasePersonalData(): bool
    {
        if ($this->data_erased_at) {
            return false;
        }
        $this->forceFill([
            'response_data' => null,
            'report_path' => null,
            'admin_note' => null,
            'identifier' => 'erased:' . substr(hash('sha256', (string) $this->identifier . '|' . $this->id), 0, 12),
            'data_erased_at' => now(),
        ])->save();

        return true;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
