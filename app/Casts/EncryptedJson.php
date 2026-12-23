<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * JSON encrypted at rest (verification_results.response_data holds
 * full identity records and photos). Stored as "enc:v1:" . ciphertext.
 *
 * Plaintext fallback on read: rows written before the encryption
 * migration, or by any path that bypassed this cast, still decode as
 * plain JSON instead of erroring. Writes always encrypt, so a legacy
 * row is upgraded the next time it is saved. A value that is already
 * ciphertext is stored as-is (no double encryption).
 */
class EncryptedJson implements CastsAttributes
{
    public const PREFIX = 'enc:v1:';

    public function get(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        $raw = (string) $value;
        if (str_starts_with($raw, self::PREFIX)) {
            try {
                $raw = Crypt::decryptString(substr($raw, strlen(self::PREFIX)));
            } catch (\Throwable $e) {
                // Wrong/rotated APP_KEY must not 500 every reader; the
                // record reads as empty and the failure is logged.
                Log::error('EncryptedJson decrypt failed', ['model' => $model::class, 'id' => $model->getKey()]);
                return null;
            }
        }
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return $raw;
        }

        return $decoded;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && str_starts_with($value, self::PREFIX)) {
            return $value;
        }
        $json = is_string($value) ? $value : json_encode($value);
        if ($json === false) {
            return null;
        }

        return self::PREFIX . Crypt::encryptString($json);
    }
}
