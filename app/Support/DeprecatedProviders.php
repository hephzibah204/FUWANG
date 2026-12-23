<?php

namespace App\Support;

use App\Models\CustomApi;

/**
 * Providers retired by owner ruling (2026-12-23). They must never
 * receive a new submission on developer or retail routing, even if
 * an old custom_apis row is switched back on. Status polling for a
 * job already submitted to one of them stays allowed so pending
 * customers are not stranded. DataVerify is NOT deprecated: it
 * remains the retail fallback for validation/IPE/personalisation.
 */
class DeprecatedProviders
{
    public const IDENTIFIERS = ['vuvaa', 'ninauth', 'robosttech', 'robost', 'verifyme', 'prembly', 'qoreid'];

    private const ENDPOINT_MARKERS = ['vuvaa', 'ninauth', 'robosttech', 'verifyme.ng', 'prembly', 'qoreid'];

    public static function isDeprecatedIdentifier(?string $identifier): bool
    {
        return in_array(strtolower(trim((string) $identifier)), self::IDENTIFIERS, true);
    }

    public static function isDeprecated(?CustomApi $provider): bool
    {
        if (!$provider) {
            return false;
        }
        if (self::isDeprecatedIdentifier($provider->provider_identifier)) {
            return true;
        }
        $endpoint = strtolower((string) $provider->endpoint);
        foreach (self::ENDPOINT_MARKERS as $marker) {
            if (str_contains($endpoint, $marker)) {
                return true;
            }
        }
        return false;
    }

    /** New submissions blocked; *_status polling of existing jobs allowed. */
    public static function blockedForMode(?CustomApi $provider, string $mode): bool
    {
        return self::isDeprecated($provider) && !str_ends_with($mode, '_status');
    }
}
