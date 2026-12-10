<?php

namespace App\Services\Verification;

/**
 * Terminal-evidence gates for provider payloads.
 *
 * A transport-level success flag (status:true, HTTP 200, a success
 * word in the wrong field) only means the API call worked. A record
 * may be marked successful only on terminal evidence: an explicit
 * terminal request_status, a newly issued identifier, or identity
 * data that matches what was asked for. Anything ambiguous stays
 * pending; explicit failure fails.
 */
class EvidenceGate
{
    public const SUCCESS_WORDS = ['validated', 'successful', 'success', 'completed', 'complete', 'cleared', 'valid', 'resolved', 'approved', 'done', 'passed'];
    public const FAILURE_WORDS = ['failed', 'fail', 'rejected', 'error', 'invalid', 'declined', 'not_found', 'record_not_found', 'unresolved'];
    public const PENDING_WORDS = ['pending', 'processing', 'in_progress', 'in-progress', 'in progress', 'queued', 'sent', 'uploaded', 'waiting', 'waiting_for_review', 'under_review', 'review'];

    /**
     * Classify an async job payload (validation, clearance,
     * personalization status checks).
     *
     * Only request_status (top level or nested in data) carries the
     * job state. A bare status:true / '1' / 'true' is transport
     * noise and never terminal evidence. An in-progress flag or a
     * pending request_status vetoes every success signal.
     *
     * @return 'successful'|'failed'|'pending'
     */
    public static function classifyJob(array $json): string
    {
        $reqStatus = strtolower(trim((string) (
            $json['request_status']
            ?? $json['data']['request_status']
            ?? ''
        )));

        $inProgress = ($json['in-progress'] ?? $json['in_progress'] ?? $json['data']['in-progress'] ?? $json['data']['in_progress'] ?? false) === true
            || in_array($reqStatus, self::PENDING_WORDS, true);

        if ($inProgress) {
            return 'pending';
        }

        if (in_array($reqStatus, self::FAILURE_WORDS, true)) {
            return 'failed';
        }

        if (in_array($reqStatus, self::SUCCESS_WORDS, true)) {
            return 'successful';
        }

        // Robost-style payloads carry the job state in status plus an
        // in-progress flag instead of request_status. Accept a
        // terminal status word only when success is also explicit
        // and nothing says the job is still running.
        $statusWord = strtolower(trim((string) ($json['status'] ?? $json['data']['status'] ?? '')));
        if (($json['success'] ?? null) === true && in_array($statusWord, self::SUCCESS_WORDS, true)) {
            return 'successful';
        }
        if (in_array($statusWord, self::FAILURE_WORDS, true)
            && (($json['success'] ?? null) === false || $reqStatus !== '')) {
            return 'failed';
        }

        return 'pending';
    }

    /**
     * Classify a personalisation payload. Owner ruling 2026-12-10:
     * personalisation does NOT change the tracking ID; it returns a
     * printable NIN slip. Completion needs explicit terminal
     * success plus slip evidence (slip PDF/URL, or an 11-digit NIN
     * with slip identity fields). The same tracking ID is expected.
     * Echoed name/NIN with no slip evidence and no terminal success
     * stays pending. The new-tracking-ID rule is clearance only.
     *
     * @return 'successful'|'failed'|'pending'
     */
    public static function classifyPersonalization(array $json): string
    {
        $reqStatus = strtolower(trim((string) (
            $json['request_status'] ?? $json['data']['request_status'] ?? ''
        )));
        $statusWord = strtolower(trim((string) ($json['status'] ?? $json['data']['status'] ?? '')));

        $inProgress = ($json['in-progress'] ?? $json['in_progress'] ?? $json['data']['in-progress'] ?? $json['data']['in_progress'] ?? false) === true
            || in_array($reqStatus, self::PENDING_WORDS, true)
            || ($reqStatus === '' && in_array($statusWord, self::PENDING_WORDS, true));
        if ($inProgress) {
            return 'pending';
        }
        if (in_array($reqStatus, self::FAILURE_WORDS, true)
            || (in_array($statusWord, self::FAILURE_WORDS, true)
                && (($json['success'] ?? null) === false || $reqStatus !== ''))) {
            return 'failed';
        }

        $terminalSuccess = in_array($reqStatus, self::SUCCESS_WORDS, true)
            || in_array($statusWord, ['completed', 'complete', 'successful', 'done', 'approved', 'personalized', 'personalised'], true)
            || (($json['personalized'] ?? $json['personalised'] ?? false) === true && $reqStatus === '');
        if (!$terminalSuccess) {
            return 'pending';
        }

        return self::slipEvidence($json) ? 'successful' : 'pending';
    }

    /** Printable-slip evidence in a personalisation payload. */
    public static function slipEvidence(array $json): bool
    {
        $flat = self::flatten($json);
        foreach (['pdf_base64', 'pdf', 'slip_pdf', 'slip_base64', 'slip_url', 'pdf_url', 'slip'] as $key) {
            $value = $flat[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }
        $nin = preg_replace('/\D/', '', (string) ($flat['nin'] ?? ''));
        if (strlen($nin) !== 11) {
            return false;
        }
        $first = trim((string) ($flat['firstname'] ?? $flat['first_name'] ?? $flat['firstName'] ?? ''));
        $last = trim((string) ($flat['surname'] ?? $flat['lastname'] ?? $flat['last_name'] ?? $flat['lastName'] ?? ''));
        $fullName = trim((string) ($flat['full_name'] ?? $flat['fullname'] ?? $flat['name'] ?? ''));
        $hasName = ($first !== '' && $last !== '') || $fullName !== '';
        $hasSlipField = false;
        foreach (['dob', 'birthdate', 'date_of_birth', 'gender', 'sex', 'photo', 'image', 'photo_base64', 'photoBase64'] as $key) {
            if (!empty($flat[$key])) { $hasSlipField = true; break; }
        }
        return $hasName && $hasSlipField;
    }

    /**
     * Whether a submit response proves the provider accepted a job
     * we can poll later. Explicit failure anywhere rejects, even
     * when a transaction id or success flag is also present.
     * Acceptance needs a pollable id or an explicit pending state.
     */
    public static function submitAccepted(array $json): bool
    {
        $reqStatus = strtolower(trim((string) ($json['request_status'] ?? $json['data']['request_status'] ?? '')));
        $statusWord = strtolower(trim((string) ($json['status'] ?? $json['data']['status'] ?? '')));

        if (in_array($reqStatus, self::FAILURE_WORDS, true)
            || in_array($statusWord, self::FAILURE_WORDS, true)
            || ($json['status'] ?? null) === false
            || ($json['success'] ?? null) === false
            || ($json['accepted'] ?? null) === false) {
            return false;
        }

        $txId = $json['transaction_id'] ?? $json['data']['transaction_id']
            ?? $json['reference'] ?? $json['data']['reference'] ?? null;
        if (!empty($txId)) {
            return true;
        }

        return in_array($reqStatus, self::PENDING_WORDS, true)
            || in_array($statusWord, self::PENDING_WORDS, true)
            || ($json['accepted'] ?? null) === true;
    }

    /**
     * Identity evidence for a NIN lookup: a name plus a returned
     * 11-digit NIN. When the caller asked for a specific NIN, the
     * returned NIN must be that NIN. The requested number echoed
     * back without identity data is not evidence.
     */
    public static function identityEvidence(array $data, ?string $expectedNin = null): bool
    {
        $flat = self::flatten($data);

        $nin = preg_replace('/\D/', '', (string) ($flat['nin'] ?? $flat['national_identity_number'] ?? ''));
        if (strlen($nin) !== 11) {
            return false;
        }
        if ($expectedNin !== null && $expectedNin !== '') {
            $expected = preg_replace('/\D/', '', $expectedNin);
            if (strlen($expected) === 11 && $nin !== $expected) {
                return false;
            }
        }

        $first = trim((string) ($flat['firstname'] ?? $flat['first_name'] ?? $flat['firstName'] ?? ''));
        $last = trim((string) ($flat['surname'] ?? $flat['lastname'] ?? $flat['last_name'] ?? $flat['lastName'] ?? ''));

        return $first !== '' && $last !== '';
    }

    /**
     * BVN evidence: identity fields present, returned BVN matches
     * the requested BVN when one is returned, and match modes
     * require an explicit match result.
     */
    public static function bvnEvidence(array $data, string $requestedBvn, bool $matchMode = false): bool
    {
        $flat = self::flatten($data);

        if (isset($flat['found']) && $flat['found'] === false) {
            return false;
        }

        $returnedBvn = preg_replace('/\D/', '', (string) ($flat['bvn'] ?? $flat['bvn_number'] ?? ''));
        $requested = preg_replace('/\D/', '', $requestedBvn);
        if ($returnedBvn !== '' && $requested !== '' && $returnedBvn !== $requested) {
            return false;
        }

        if ($matchMode) {
            $match = $flat['match'] ?? $flat['matched'] ?? $flat['is_match'] ?? null;
            if ($match !== true && strtolower((string) $match) !== 'true' && strtolower((string) $match) !== 'matched') {
                return false;
            }
        }

        $first = trim((string) ($flat['firstname'] ?? $flat['first_name'] ?? $flat['firstName'] ?? ''));
        $last = trim((string) ($flat['surname'] ?? $flat['lastname'] ?? $flat['last_name'] ?? $flat['lastName'] ?? ''));
        $fullName = trim((string) ($flat['full_name'] ?? $flat['fullname'] ?? $flat['name'] ?? ''));

        return ($first !== '' && $last !== '') || $fullName !== '';
    }

    /**
     * Generic lookup evidence (licence, CAC, TIN, passport, plate,
     * face, biometric and similar): explicit success, a non-empty
     * data payload with at least one substantive field, found not
     * false, and a match score that is not a mismatch when the
     * provider reports one.
     */
    public static function lookupEvidence(array $json): bool
    {
        $statusWord = strtolower(trim((string) ($json['status'] ?? '')));
        $explicitSuccess = ($json['status'] ?? null) === true
            || ($json['success'] ?? null) === true
            || in_array($statusWord, ['success', 'successful', 'completed', 'valid', 'found'], true);
        if (!$explicitSuccess) {
            return false;
        }
        if (in_array($statusWord, self::FAILURE_WORDS, true) || ($json['success'] ?? null) === false) {
            return false;
        }

        $data = $json['data'] ?? $json['user_data'] ?? $json['result'] ?? null;
        if (!is_array($data) || $data === []) {
            return false;
        }
        $flat = self::flatten($data);
        if (isset($flat['found']) && $flat['found'] === false) {
            return false;
        }
        if (isset($flat['match']) && $flat['match'] === false) {
            return false;
        }

        foreach (['match_score', 'match_percentage', 'similarity', 'score', 'confidence'] as $scoreKey) {
            if (isset($flat[$scoreKey]) && is_numeric($flat[$scoreKey])) {
                $score = (float) $flat[$scoreKey];
                if ($score <= 1) {
                    $score *= 100;
                }
                if ($score < 50) {
                    return false;
                }
            }
        }

        // At least one substantive field beyond status echoes.
        foreach ($flat as $key => $value) {
            if (in_array($key, ['status', 'success', 'message', 'found'], true)) {
                continue;
            }
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
            if (is_numeric($value) && (float) $value != 0.0) {
                return true;
            }
        }

        return false;
    }

    public static function flatten(array $data): array
    {
        $flat = $data;
        foreach (['data', 'user_data', 'response', 'result'] as $nest) {
            if (isset($data[$nest]) && is_array($data[$nest])) {
                $flat = array_merge($flat, $data[$nest]);
                if (isset($data[$nest]['data']) && is_array($data[$nest]['data'])) {
                    $flat = array_merge($flat, $data[$nest]['data']);
                }
            }
        }

        return $flat;
    }
}
