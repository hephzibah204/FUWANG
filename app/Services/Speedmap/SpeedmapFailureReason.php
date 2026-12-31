<?php
namespace App\Services\Speedmap;

/**
 * Customer wording for verification failure reasons. The provider
 * name and raw provider text never reach customers or developers;
 * raw text stays in admin records and operator logs. Refund wording
 * is added by the paid-action layer, which knows whether the refund
 * actually landed, so messages here never promise one.
 */
class SpeedmapFailureReason
{
    private const UNAVAILABLE = 'Verification is temporarily unavailable. Please try again shortly.';

    /** Codes that are our-side faults: fail over, plain unavailable. */
    private const TECHNICAL = [
        'unauthorized','key_expired','insufficient_balance','account_suspended',
        'wallet_frozen','forbidden','email_unverified','mfa_required',
        'mfa_required_by_org','key_scope','ip_not_allowed','live_access_required',
        'not_entitled','product_not_enabled','sandbox_only','unknown_product',
        'idempotency_key_reused','invalid_idempotency_key','invalid_categories',
        'email_required','too_many_items','invalid_amount','phone_required',
        'invalid_token','token_expired','consent_not_found','person_not_found',
        'consent_not_granted','consent_not_pending','payment_not_pending',
        'consent_expired','consent_subject_mismatch','consent_id_required',
        'unsupported_media_type','rate_limited','too_many_attempts',
        'internal_error','consent_service_error','provider_unavailable',
        'verification_unavailable','payments_unavailable','service_paused',
        'consent_service_unavailable','adverse_media_unavailable',
    ];

    private const LABELS = [
        'nin-basic'=>'NIN','nin-advanced'=>'NIN','nin'=>'NIN','share-code'=>'share code',
        'share_code'=>'share code','selfie'=>'NIN','bvn'=>'BVN','bvn-advanced'=>'BVN',
        'phone'=>'phone number','face'=>'face check','liveness'=>'liveness check',
        'bank-account'=>'bank account','business'=>'business','passport'=>'passport',
        'drivers-licence'=>"driver's licence",'voters-card'=>"voter's card",
        'aml'=>'screening','fraud-signals'=>'fraud check','transfer-check'=>'transfer check',
        'document'=>'document','otp'=>'phone number',
    ];

    /**
     * @return array{code:string,message:string,terminal:bool,technical:bool}
     */
    public static function map(array $json, ?int $httpStatus = null, string $service = ''): array
    {
        $status = strtolower(trim((string) ($json['status'] ?? '')));
        $err = is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = strtolower(trim((string) ($err['code'] ?? $json['code'] ?? $json['reason_code'] ?? (is_array($json['summary'] ?? null) ? ($json['summary']['reason_code'] ?? '') : ''))));
        $raw = (string) ($err['message'] ?? (is_string($json['error'] ?? null) ? $json['error'] : '') ?: ($json['message'] ?? $json['detail'] ?? ''));
        $label = self::LABELS[$service] ?? 'record';
        $hay = $code . ' ' . strtolower($raw);

        $out = fn (string $c, string $m, bool $terminal = true, bool $technical = false) =>
            ['code' => $c, 'message' => $m, 'terminal' => $terminal, 'technical' => $technical];

        if ($httpStatus === 202 || $status === 'pending') {
            return $out('pending', 'Verification is still being processed. Please check again shortly.', false);
        }
        // Suspended identity record: a real result about the record,
        // with the only route that can fix it. Never a retry prompt.
        if (str_contains($hay, 'nin_suspended') || str_contains($hay, 'nin is suspended') || str_contains($hay, 'suspended on the national identity')) {
            return $out('nin_suspended', 'This NIN is suspended on the national identity record and cannot be verified. The holder should visit a NIMC office to resolve it, then try again.');
        }
        if (str_contains($hay, 'bvn_suspended') || str_contains($hay, 'bvn is suspended')) {
            return $out('bvn_suspended', 'This BVN is suspended and cannot be verified. The holder should visit their bank to resolve it, then try again.');
        }
        if (in_array($code, self::TECHNICAL, true) || ($httpStatus !== null && ($httpStatus >= 500 || in_array($httpStatus, [401,402,403,408,429], true)))) {
            return $out($code !== '' ? $code : 'unavailable', self::UNAVAILABLE, false, true);
        }
        if ($code === 'payload_too_large' || str_contains($hay, 'too large') || str_contains($hay, '8 mb')) {
            return $out('payload_too_large', 'That image is too large. Please upload a smaller, clear photo and try again.');
        }
        if (in_array($code, ['invalid_otp','invalid_code'], true) || str_contains($hay, 'otp') && (str_contains($hay, 'invalid') || str_contains($hay, 'incorrect') || str_contains($hay, 'expired'))) {
            return $out('invalid_otp', 'That code is incorrect or has expired. Please check it, or request a new code.');
        }
        if (str_contains($hay, 'share code') && (str_contains($hay, 'expired') || str_contains($hay, 'invalid') || str_contains($hay, 'not found'))) {
            return $out('share_code_invalid', 'That share code is invalid or has expired. Please generate a fresh share code and try again.');
        }
        if (preg_match('/face.*(mismatch|does not match|not match)|mismatch.*face|selfie.*(mismatch|does not match)/', $hay)) {
            return $out('face_mismatch', 'The selfie does not match the photo on record. Please retake it in good light, facing the camera, and try again.');
        }
        if (preg_match('/liveness|spoof|not (a )?live/', $hay) && $service === 'liveness') {
            return $out('liveness_failed', 'We could not confirm a live person in that photo. Please retake a clear selfie and try again.');
        }
        if (preg_match('/document.*(unreadable|illegible|blurry|not clear|could not read)|unreadable|illegible/', $hay)) {
            return $out('document_unreadable', 'We could not read that document clearly. Please upload a sharp, well-lit photo of the full card or slip and try again.');
        }
        if (preg_match('/name.*(mismatch|does not match)|account name.*(mismatch|different)/', $hay)) {
            return $out('name_mismatch', 'The account name does not match the name provided. Please check the account number, bank and name, then try again.');
        }
        if ($status === 'not_found' || in_array($code, ['not_found','no_record','record_not_found'], true)
            || preg_match('/no record found|record not found|not found/', $hay)) {
            $msg = match ($service) {
                'nin-basic','nin-advanced','nin','selfie' => 'No record was found for this NIN. Please check the number and try again. If it is correct, the holder may need NIN validation first.',
                'bvn','bvn-advanced' => 'No record was found for this BVN. Please check the number and try again.',
                'phone' => 'No identity record was found for this phone number. Please check the number and try again.',
                'business' => 'No business was found for this RC number. Please check it and try again.',
                'passport' => 'No record was found for this passport number. Please check it and try again.',
                'drivers-licence' => "No record was found for this driver's licence number. Please check it and try again.",
                'voters-card' => "No record was found for this voter's card number. Please check it and try again.",
                'bank-account','transfer-check' => 'That bank account could not be confirmed. Please check the account number and bank, then try again.',
                'document' => 'No matching record was found for that document. Please check the photo is clear and try again.',
                'aml' => 'No screening record was found for those details. Please check the name and date of birth, then try again.',
                default => 'No record was found for the details provided. Please check them and try again.',
            };
            return $out('not_found', $msg);
        }
        if ($code === 'invalid_request' || $code === 'provider_rejected_request'
            || preg_match('/invalid|incorrect|malformed|must be \d+ digits/', $hay)) {
            return $out($code !== '' ? $code : 'invalid_input',
                "The {$label} details provided are not valid. Please check them carefully and try again.");
        }
        if ($status === 'failed') {
            return $out($code !== '' ? $code : 'failed',
                'Verification could not be completed. Please check the details and try again shortly.', false);
        }
        return $out($code !== '' ? $code : 'failed',
            'Verification could not be completed. Please check the details and try again shortly.', false);
    }
}
