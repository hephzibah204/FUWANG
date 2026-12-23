<?php

namespace App\Services\DeveloperApi;

use App\Models\ApiToken;
use App\Models\DeveloperApiRequestLog;
use App\Models\SystemSetting;
use App\Services\AdminErrorNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Consent chain + abuse controls for the developer API.
 *
 * Consent: every developer identity/verification POST must carry the
 * developer's attestation that the data subject consented —
 *   consent: {obtained: true, method, timestamp}, reason: <statutory>
 * No attestation, no call: 422 before any debit or provider request.
 * The attestation is passed through to the provider payload (never a
 * hardcoded obtained:true for developer calls) and logged on the
 * verification result and the request log.
 *
 * Abuse: per-key daily spend cap (checked before debit, tracked per
 * day in developer_api_daily_spend), same-identifier velocity across
 * developers (HMAC-hashed identifier on the request log), admin alert
 * at the alert threshold, token auto-suspension at the extreme
 * threshold or on repeated cap breaches.
 *
 * Thresholds/caps are SystemSettings so admin can tune without a
 * deploy; defaults below apply until set.
 */
class DeveloperApiGuard
{
    /** Current DPA / developer terms version accepted at application. */
    public const DPA_VERSION = '2026-12-23';
    public const TERMS_VERSION = '2026-12-23';

    /** Allowed statutory purposes for a verification. */
    public const REASONS = [
        'financialProducts', 'accountOpening', 'kycVerification',
        'creditAssessment', 'fraudPrevention', 'regulatoryCompliance',
        'employmentScreening', 'tenantScreening', 'insuranceUnderwriting',
        'ageVerification',
    ];

    /** How the developer obtained the subject's consent. */
    public const CONSENT_METHODS = [
        'in_person', 'online_checkbox', 'signed_form', 'otp', 'ussd',
        'voice_recording', 'written',
    ];

    /** Default per-key daily spend cap: ₦50,000. 0 on a key = unlimited. */
    public const DEFAULT_DAILY_CAP_KOBO = 5_000_000;

    // ---- Consent ----------------------------------------------------

    /**
     * Validate the attestation on a developer verification POST.
     * Returns a 422 response, or null when valid (attestation and
     * identifier hash are then on the request attributes).
     */
    public function validateConsent(Request $request): ?JsonResponse
    {
        $consent = $request->input('consent');
        $reason = trim((string) $request->input('reason', ''));
        $errors = [];

        if (! is_array($consent)) {
            $errors['consent'] = 'A consent attestation is required: consent {obtained, method, timestamp} plus a statutory reason.';
        } else {
            $obtained = $consent['obtained'] ?? null;
            if ($obtained !== true && $obtained !== 1 && $obtained !== '1' && $obtained !== 'true') {
                $errors['consent.obtained'] = 'consent.obtained must be true: you must have obtained the data subject\'s consent before this call.';
            }
            $method = trim((string) ($consent['method'] ?? ''));
            if (! in_array($method, self::CONSENT_METHODS, true)) {
                $errors['consent.method'] = 'consent.method must be one of: ' . implode(', ', self::CONSENT_METHODS) . '.';
            }
            $ts = $consent['timestamp'] ?? null;
            $parsed = null;
            if (is_string($ts) && trim($ts) !== '') {
                try {
                    $parsed = Carbon::parse($ts);
                } catch (\Throwable) {
                    $parsed = null;
                }
            } elseif (is_numeric($ts)) {
                $parsed = Carbon::createFromTimestamp((int) $ts);
            }
            if (! $parsed) {
                $errors['consent.timestamp'] = 'consent.timestamp must be the ISO 8601 time consent was obtained.';
            } elseif ($parsed->gt(now()->addMinutes(5))) {
                $errors['consent.timestamp'] = 'consent.timestamp cannot be in the future.';
            } elseif ($parsed->lt(now()->subYears(5))) {
                $errors['consent.timestamp'] = 'consent.timestamp is too old to rely on; obtain fresh consent.';
            }
        }
        if (! in_array($reason, self::REASONS, true)) {
            $errors['reason'] = 'reason must be one of: ' . implode(', ', self::REASONS) . '.';
        }

        // Identifier hash is set either way: rejected attempts still
        // count toward velocity, which is the point of detecting it.
        $request->attributes->set('identifier_hash', $this->identifierHash($request));

        if ($errors !== []) {
            return response()->json([
                'status' => false,
                'message' => 'Consent attestation required. ' . implode(' ', $errors),
                'error' => 'consent_required',
                'errors' => $errors,
            ], 422);
        }

        $request->attributes->set('developer_attestation', [
            'obtained' => true,
            'method' => trim((string) $consent['method']),
            'timestamp' => Carbon::parse((string) $consent['timestamp'])->toIso8601String(),
            'reason' => $reason,
        ]);

        return null;
    }

    public static function attestation(Request $request): ?array
    {
        $a = $request->attributes->get('developer_attestation');

        return is_array($a) ? $a : null;
    }

    /** Columns for verification_results / developer_api_request_logs. */
    public static function attestationColumns(Request $request): array
    {
        $a = self::attestation($request);
        if (! $a) {
            return [];
        }

        return [
            'consent_method' => $a['method'],
            'consent_obtained_at' => Carbon::parse($a['timestamp']),
            'consent_reason' => $a['reason'],
        ];
    }

    // ---- Identifier velocity ----------------------------------------

    public function identifierHash(Request $request): ?string
    {
        $raw = '';
        foreach (['number', 'nin', 'bvn', 'phone', 'tracking_id', 'share_code', 'rc_number', 'license_number', 'vin'] as $field) {
            if ($request->filled($field)) {
                $raw = (string) $request->input($field);
                break;
            }
        }
        if ($raw === '' && $request->filled('firstname')) {
            // Demographic mode: name + date of birth is the identifier.
            $raw = $request->input('firstname') . '|' . $request->input('lastname') . '|' . ($request->input('dob') ?: $request->input('dateOfBirth'));
        }
        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $raw) ?? '');
        if (str_starts_with($normalized, '234') && strlen($normalized) === 13) {
            $normalized = '0' . substr($normalized, 3);
        }
        if ($normalized === '') {
            return null;
        }

        return hash_hmac('sha256', $normalized, (string) config('app.key'));
    }

    /**
     * Same identifier hammered across developers in 24h. Alert at the
     * alert threshold; suspend the calling token and 429 at the
     * extreme threshold. Live keys only — test keys never reach a
     * real identity and must not trip this.
     */
    public function checkVelocity(Request $request): ?JsonResponse
    {
        $token = $request->attributes->get('api_token');
        $hash = $request->attributes->get('identifier_hash');
        if (! $token || ! $hash || ($token->environment ?? 'live') === 'test') {
            return null;
        }
        if (! Schema::hasColumn('developer_api_request_logs', 'identifier_hash')) {
            return null;
        }

        try {
            $since = now()->subDay();
            $base = DeveloperApiRequestLog::query()
                ->where('identifier_hash', $hash)
                ->where('requested_at', '>=', $since);
            $total = (int) (clone $base)->count() + 1; // + this request
            $developers = (int) (clone $base)->distinct()->count('user_id');
            if (! (clone $base)->where('user_id', $request->user()?->id)->exists()) {
                $developers++;
            }
        } catch (\Throwable $e) {
            Log::warning('Developer velocity check failed', ['error' => $e->getMessage()]);

            return null;
        }

        $alertDevs = $this->settingInt('developer_velocity_alert_developers', 5);
        $alertTotal = $this->settingInt('developer_velocity_alert_total', 20);
        $suspendDevs = $this->settingInt('developer_velocity_suspend_developers', 10);
        $suspendTotal = $this->settingInt('developer_velocity_suspend_total', 50);

        if ($developers >= $suspendDevs || $total >= $suspendTotal) {
            $this->recordAbuse($request, 'velocity_extreme', ['developers_24h' => $developers, 'requests_24h' => $total]);
            $this->suspendToken($token, 'Extreme same-identifier velocity across developers.');
            $this->alertAdmin($request, $hash, "Extreme developer API velocity: one identifier queried by {$developers} developers / {$total} requests in 24h. Calling token suspended.");

            return response()->json([
                'status' => false,
                'message' => 'This API key has been suspended for unusual verification activity. Contact support.',
                'error' => 'token_suspended',
            ], 429);
        }

        if ($developers >= $alertDevs || $total >= $alertTotal) {
            $this->recordAbuse($request, 'velocity_alert', ['developers_24h' => $developers, 'requests_24h' => $total]);
            $this->alertAdmin($request, $hash, "Developer API velocity alert: one identifier queried by {$developers} developers / {$total} requests in 24h.");
        }

        return null;
    }

    // ---- Daily spend cap --------------------------------------------

    public function capKoboFor(ApiToken $token): int
    {
        if ($token->daily_spend_cap_kobo !== null) {
            return (int) $token->daily_spend_cap_kobo; // 0 = unlimited, set deliberately
        }

        return $this->settingInt('developer_api_daily_spend_cap_kobo', self::DEFAULT_DAILY_CAP_KOBO);
    }

    /**
     * Checked before debit. Returns an error array for
     * PaidActionService (spend_cap flag -> controllers answer 429),
     * or null when the charge fits under today's cap.
     */
    public function checkSpendCap(Request $request, int $amountKobo): ?array
    {
        $token = $request->attributes->get('api_token');
        if (! $token || ($token->environment ?? 'live') === 'test' || $amountKobo <= 0) {
            return null;
        }
        if (! Schema::hasTable('developer_api_daily_spend')) {
            return null;
        }
        $cap = $this->capKoboFor($token);
        if ($cap <= 0) {
            return null;
        }
        $spent = (int) DB::table('developer_api_daily_spend')
            ->where('api_token_id', $token->id)
            ->where('spend_date', now()->toDateString())
            ->value('amount_kobo');
        if ($spent + $amountKobo <= $cap) {
            return null;
        }

        // Breach: count it, audit it, suspend on repetition.
        $this->dailyRow($token);
        DB::table('developer_api_daily_spend')
            ->where('api_token_id', $token->id)->where('spend_date', now()->toDateString())
            ->increment('cap_breach_count');
        $breaches = (int) DB::table('developer_api_daily_spend')
            ->where('api_token_id', $token->id)->where('spend_date', now()->toDateString())
            ->value('cap_breach_count');
        $this->recordAbuse($request, 'spend_cap_breach', [
            'cap_kobo' => $cap, 'spent_kobo' => $spent,
            'attempted_kobo' => $amountKobo, 'breaches_today' => $breaches,
        ]);
        $suspendAfter = $this->settingInt('developer_cap_breach_suspend_after', 5);
        if ($breaches >= $suspendAfter) {
            $this->suspendToken($token, 'Repeated daily spend cap breaches.');
            $this->alertAdmin($request, (string) $request->attributes->get('identifier_hash'),
                "Developer API token suspended after {$breaches} daily spend cap breaches today (cap {$cap} kobo).");
        }

        return [
            'ok' => false,
            'spend_cap' => true,
            'message' => 'Daily spend cap reached for this API key. It resets at midnight; contact support to raise the cap.',
            'error' => 'spend_cap_exceeded',
            'daily_spend_cap_kobo' => $cap,
            'spent_today_kobo' => $spent,
        ];
    }

    public function recordSpend(Request $request, int $amountKobo): void
    {
        $token = $request->attributes->get('api_token');
        if (! $token || ($token->environment ?? 'live') === 'test' || $amountKobo === 0) {
            return;
        }
        if (! Schema::hasTable('developer_api_daily_spend')) {
            return;
        }
        try {
            $this->dailyRow($token);
            DB::table('developer_api_daily_spend')
                ->where('api_token_id', $token->id)->where('spend_date', now()->toDateString())
                ->increment('amount_kobo', $amountKobo);
        } catch (\Throwable $e) {
            Log::warning('Developer daily spend record failed', ['error' => $e->getMessage()]);
        }
    }

    private function dailyRow(ApiToken $token): void
    {
        DB::table('developer_api_daily_spend')->insertOrIgnore([
            'api_token_id' => $token->id,
            'user_id' => $token->user_id,
            'spend_date' => now()->toDateString(),
            'amount_kobo' => 0,
            'cap_breach_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // ---- Shared ------------------------------------------------------

    public function suspendToken(ApiToken $token, string $reason): void
    {
        try {
            if (! $token->suspended_at) {
                $token->forceFill(['suspended_at' => now(), 'suspension_reason' => $reason])->save();
            }
        } catch (\Throwable $e) {
            Log::warning('Developer token suspension failed', ['error' => $e->getMessage()]);
        }
    }

    public function recordAbuse(Request $request, string $type, array $details = []): void
    {
        try {
            if (! Schema::hasTable('developer_api_abuse_events')) {
                return;
            }
            DB::table('developer_api_abuse_events')->insert([
                'user_id' => $request->user()?->id,
                'api_token_id' => $request->attributes->get('api_token')?->id,
                'identifier_hash' => $request->attributes->get('identifier_hash'),
                'event_type' => $type,
                'details' => json_encode($details),
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // Audit must never block the API response.
        }
    }

    private function alertAdmin(Request $request, string $identifierHash, string $message): void
    {
        // One alert per identifier per day; the notifier dedupes
        // further and carries no identifier or payload.
        try {
            if (! Cache::add('developer-velocity-alert:' . $identifierHash, true, now()->addDay())) {
                return;
            }
        } catch (\Throwable) {
        }
        app(AdminErrorNotifier::class)->notify(
            new \RuntimeException($message),
            $request,
            'Developer API abuse alert'
        );
    }

    private function settingInt(string $key, int $default): int
    {
        $v = SystemSetting::get($key, $default);

        return is_numeric($v) ? (int) $v : $default;
    }
}
