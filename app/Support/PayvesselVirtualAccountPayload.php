<?php

namespace App\Support;

use App\Models\User;

/**
 * Builds the PayVessel customer-reserved-account payload.
 *
 * PayVessel approval (2026-12-18): the verified NIN/BVN must be
 * included in the payload for virtual account generation. Only
 * identity values from successful verifications are sent
 * (UserKycIdentifiers); unverified users get no account request.
 * BVN is preferred, NIN is the fallback, per PayVessel docs
 * (bvn required for STATIC, nin when BVN is unavailable).
 */
final class PayvesselVirtualAccountPayload
{
    /**
     * @return array<string, mixed>|null null when the user has no
     *         verified BVN or NIN on record
     */
    public static function build(User $user, ?string $businessId): ?array
    {
        $kyc = UserKycIdentifiers::forPaymentKyc($user);
        if ($kyc['bvn'] === null && $kyc['nin'] === null) {
            return null;
        }

        $payload = [
            'email' => $user->email,
            'name' => $user->fullname ?? $user->username ?? $user->email,
            'phoneNumber' => self::phone($user->number ?? null),
            // 9PSB static account; stored in bank_details.psb9.
            'bankcode' => [(string) config('services.payvessel.bank_code', '120001')],
            'account_type' => 'STATIC',
        ];

        if ($kyc['bvn'] !== null) {
            $payload['bvn'] = $kyc['bvn'];
        } else {
            $payload['nin'] = $kyc['nin'];
        }

        if ($businessId) {
            // Docs field is `businessid`; `businessId` kept for the
            // previously configured endpoint shape.
            $payload['businessid'] = $businessId;
            $payload['businessId'] = $businessId;
        }

        return $payload;
    }

    public static function phone(?string $number): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $number);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '234')) {
            return '+'.$digits;
        }
        if (str_starts_with($digits, '0') && strlen($digits) === 11) {
            return '+234'.substr($digits, 1);
        }

        return $number;
    }

    /**
     * Webhook source IPs PayVessel sends from. 3.255.23.38 was
     * confirmed by PayVessel on approval (2026-12-18) as the new
     * address to whitelist; 162.246.254.36 is their previously
     * published sender. Override with PAYVESSEL_WEBHOOK_IPS
     * (comma-separated; empty disables the IP layer, signature
     * verification still applies).
     *
     * @return list<string>
     */
    public static function webhookIps(): array
    {
        $raw = (string) config('services.payvessel.webhook_ips', '3.255.23.38,162.246.254.36');

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }
}
