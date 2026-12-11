<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Models\EnrollmentAgent;
use App\Models\PreApprovedAgent;
use App\Models\User;
use App\Services\AccountKycIdentityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AgentRegistrationController extends Controller
{
    public function showForm(Request $request)
    {
        $user = Auth::user();
        $agent = $user ? $user->enrollmentAgent : null;
        $initialType = $request->query('type', 'new');

        // The unclaimed roster is never embedded in the public page;
        // claim lookup is by full name (owner ruling 2026-12-11) with
        // masked contacts, and the OTP goes to the roster email only.
        return view('agent.register', compact('agent', 'initialType'));
    }

    public function searchPreApproved(Request $request)
    {
        // Owner ruling 2026-12-11: claim by registered email, phone
        // number or NIN. Full name and exact agent code also work.
        // Contacts and name stay masked; OTP goes only to the email
        // or phone on file, session-bound, throttled at the route.
        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            return response()->json(['agents' => []]);
        }

        $columns = ['agent_code', 'first_name', 'last_name', 'full_name', 'email', 'phone_number'];
        if (Schema::hasColumn('pre_approved_agents', 'nin')) {
            $columns[] = 'nin';
        }
        $base = PreApprovedAgent::where('is_claimed', false);
        $agents = collect();
        $digits = preg_replace('/\D/', '', $q);

        if (filter_var($q, FILTER_VALIDATE_EMAIL)) {
            $agents = (clone $base)->whereRaw('LOWER(email) = ?', [mb_strtolower($q)])->limit(5)->get($columns);
        } elseif (strlen($digits) === 11 && !str_starts_with($digits, '0')) {
            // NIN: roster column when present, else the live agent record.
            if (in_array('nin', $columns, true)) {
                $agents = (clone $base)->where('nin', $digits)->limit(5)->get($columns);
            }
            if ($agents->isEmpty()) {
                $codes = EnrollmentAgent::where('nin', $digits)->whereNotNull('company_agent_code')
                    ->pluck('company_agent_code');
                if ($codes->isNotEmpty()) {
                    $agents = (clone $base)->whereIn('agent_code', $codes)->limit(5)->get($columns);
                }
            }
        } elseif (strlen($digits) >= 10) {
            $last10 = substr($digits, -10);
            $agents = (clone $base)->where('phone_number', 'like', '%' . $last10)
                ->limit(20)->get($columns)
                ->filter(fn ($a) => substr(preg_replace('/\D/', '', (string) $a->phone_number), -10) === $last10)
                ->take(5)->values();
        }

        if ($agents->isEmpty()) {
            $agents = (clone $base)->whereRaw('UPPER(agent_code) = ?', [strtoupper($q)])->limit(5)->get($columns);
        }
        if ($agents->isEmpty()) {
            $tokens = array_values(array_filter(
                preg_split('/\s+/', mb_strtolower($q)) ?: [],
                fn ($token) => mb_strlen($token) >= 2
            ));
            if (count($tokens) >= 2) {
                $query = clone $base;
                foreach ($tokens as $token) {
                    $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $token) . '%';
                    $query->where(function ($w) use ($like) {
                        $w->whereRaw('LOWER(full_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$like]);
                    });
                }
                $agents = $query->limit(5)->get($columns);
            }
        }

        return response()->json(['agents' => $agents->map(fn ($agent) => [
            'agent_code' => $agent->agent_code,
            'full_name' => $this->maskName($agent->full_name ?: trim($agent->first_name . ' ' . $agent->last_name)),
            'masked_email' => $this->maskEmail($agent->email),
            'masked_phone' => $this->maskPhone($agent->phone_number),
        ])->values()->all()]);
    }

    private function maskName(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));
        if ($parts === []) {
            return 'Agent';
        }
        $masked = [mb_strtoupper(mb_substr($parts[0], 0, 1)) . mb_substr($parts[0], 1)];
        foreach (array_slice($parts, 1) as $part) {
            $masked[] = mb_strtoupper(mb_substr($part, 0, 1)) . '.';
        }

        return implode(' ', $masked);
    }

    private function maskEmail(?string $email): string
    {
        if (empty($email) || !str_contains($email, '@')) {
            return '***@***.***';
        }
        [$user, $domain] = explode('@', $email, 2);
        $len = strlen($user);
        if ($len <= 2) {
            $maskedUser = substr($user, 0, 1) . '***';
        } else {
            $maskedUser = substr($user, 0, 1) . '***' . substr($user, -1);
        }
        return $maskedUser . '@' . $domain;
    }

    private function maskPhone(?string $phone): string
    {
        if (empty($phone)) {
            return '**********';
        }
        $clean = preg_replace('/\s+/', '', $phone);
        $len = strlen($clean);
        if ($len < 7) {
            return substr($clean, 0, 2) . '****';
        }
        return substr($clean, 0, 3) . '****' . substr($clean, -4);
    }

    private function claimOtpCacheKey(string $agentCode): string
    {
        // Bound to a random token held in this browser session, so
        // the OTP issued to one session cannot be redeemed from
        // another, even if the session id itself regenerates.
        $token = session('claim_otp_token');
        if (!is_string($token) || $token === '') {
            $token = Str::random(40);
            session(['claim_otp_token' => $token]);
        }

        return 'agent_claim_otp_' . strtoupper($agentCode) . '_' . hash('sha256', $token);
    }

    public function sendClaimOtp(Request $request)
    {
        $validated = $request->validate([
            'company_agent_code' => ['required', 'string', 'max:50'],
        ]);

        $code = strtoupper(trim($validated['company_agent_code']));

        $preApproved = PreApprovedAgent::where('agent_code', $code)
            ->where('is_claimed', false)
            ->first();

        if (!$preApproved) {
            return response()->json([
                'ok' => false,
                'message' => 'Profile not found or already claimed.',
            ], 422);
        }

        $targetEmail = trim((string)$preApproved->email);
        $targetPhone = trim((string)$preApproved->phone_number);
        if (empty($targetEmail) && empty($targetPhone)) {
            return response()->json([
                'ok' => false,
                'message' => 'This profile has no registered email or phone number for the verification code.',
            ], 422);
        }

        // Cap OTP sends per agent code so requesting a fresh code
        // cannot reset the attempt limit indefinitely (P0-13).
        $sendCountKey = 'agent_claim_otp_sends_' . $preApproved->agent_code;
        $sendCount = (int) Cache::get($sendCountKey, 0);
        if ($sendCount >= 5) {
            return response()->json([
                'ok' => false,
                'message' => 'Too many verification codes requested for this agent code. Please wait an hour and try again, or contact support.',
            ], 429);
        }
        Cache::put($sendCountKey, $sendCount + 1, 3600);

        $otp = (string) random_int(100000, 999999);
        $expiresAt = now()->addMinutes(15);

        // The OTP is stored hashed, bound to this browser session, the
        // agent code and the roster email, with a hard attempt cap.
        // A shared cache entry keyed by code alone let anyone brute
        // force 6 digits against an unthrottled endpoint (P0-13).
        Cache::put($this->claimOtpCacheKey($preApproved->agent_code), [
            'hash' => hash('sha256', $otp),
            'email' => strtolower($targetEmail),
            'attempts' => 0,
            'expires_at' => $expiresAt->toIso8601String(),
        ], 900); // 15 minutes

        $mailSent = false;
        $activeMailerUsed = config('mail.default', 'resend_smtp');
        $dispatchError = null;

        // In testing environment, use standard Mail facade so unit tests with Mail::fake() work seamlessly
        if (empty($targetEmail)) {
            $mailSent = false;
        } elseif (app()->environment('testing')) {
            try {
                Mail::to($targetEmail)->send(new \App\Mail\AgentClaimVerificationMail($preApproved, $otp));
                $mailSent = true;
                $activeMailerUsed = 'testing_mailer';
            } catch (\Throwable $e) {
                $dispatchError = $e->getMessage();
            }
        } else {
            // Attempt 1: Direct Resend HTTPS API (Fastest ~200ms, completely immune to SMTP port blocks/delays)
            $resendKey = null;
            if (Schema::hasTable('api_centers')) {
                $resendKey = DB::table('api_centers')->value('resend_api_key');
            }
            if (empty($resendKey)) {
                $resendKey = env('MAIL_PASSWORD');
            }

            if (!empty($resendKey) && str_starts_with($resendKey, 're_')) {
                try {
                    $htmlBody = view('emails.agent.claim_verification', [
                        'agent' => $preApproved,
                        'otp' => $otp,
                    ])->render();

                    $textBody = view('emails.agent.claim_verification_text', [
                        'agent' => $preApproved,
                        'otp' => $otp,
                    ])->render();

                    $fromAddress = config('mail.from.address', 'support@fuwa.ng');
                    $fromName = config('mail.from.name', 'Fuwa.NG');

                    $response = Http::timeout(8)
                        ->withToken($resendKey)
                        ->post('https://api.resend.com/emails', [
                            'from' => "{$fromName} <{$fromAddress}>",
                            'to' => [$targetEmail],
                            'subject' => "Your OTP is {$otp} — Verify Agent Profile Claim ({$preApproved->agent_code})",
                            'html' => $htmlBody,
                            'text' => $textBody,
                        ]);

                    if ($response->successful()) {
                        $mailSent = true;
                        $activeMailerUsed = 'resend_http_api';
                        $resendId = $response->json('id') ?? 'sent';
                        Log::info("Agent claim OTP successfully sent via resend_http_api to {$targetEmail} for agent {$preApproved->agent_code} (Resend ID: {$resendId})");
                    } else {
                        $dispatchError = "Resend API returned status {$response->status()}: " . $response->body();
                        Log::warning("Resend HTTP API failed for agent claim OTP: " . $dispatchError);
                    }
                } catch (\Throwable $eHttp) {
                    $dispatchError = "Resend HTTP error: " . $eHttp->getMessage();
                    Log::warning("Resend HTTP API exception: " . $dispatchError);
                }
            }

            // Attempt 2: Configured Laravel default mailer (Resend SMTP / active)
            if (!$mailSent) {
                try {
                    Mail::to($targetEmail)->send(new \App\Mail\AgentClaimVerificationMail($preApproved, $otp));
                    $mailSent = true;
                    $activeMailerUsed = config('mail.default', 'resend_smtp');
                    Log::info("Agent claim OTP sent via {$activeMailerUsed} to {$targetEmail} for agent {$preApproved->agent_code}");
                } catch (\Throwable $e1) {
                    $dispatchError = "Primary mailer error: " . $e1->getMessage();
                    Log::warning("Primary mailer ({$activeMailerUsed}) failed for agent claim OTP: " . $dispatchError);

                    // Attempt 3: Explicit Mailtrap SMTP failover
                    try {
                        Mail::mailer('mailtrap_smtp')->to($targetEmail)->send(new \App\Mail\AgentClaimVerificationMail($preApproved, $otp));
                        $mailSent = true;
                        $activeMailerUsed = 'mailtrap_smtp';
                        Log::info("Agent claim OTP sent via fallback mailtrap_smtp to {$targetEmail} for agent {$preApproved->agent_code}");
                    } catch (\Throwable $e2) {
                        $dispatchError = "All mail transports failed. Primary: " . $e1->getMessage() . " | Mailtrap: " . $e2->getMessage();
                        Log::error("All mail transports failed to send claim OTP to {$targetEmail}: " . $dispatchError);
                    }
                }
            }
        }

        // Log into email_logs table if available
        if (!empty($targetEmail) && Schema::hasTable('email_logs')) {
            try {
                EmailLog::create([
                    'id' => (string) Str::uuid(),
                    'to_email' => $targetEmail,
                    'type' => 'agent_claim_otp',
                    'subject' => "Your OTP is {$otp} — Verify Agent Profile Claim ({$preApproved->agent_code})",
                    'status' => $mailSent ? 'sent' : 'failed',
                    'metadata' => [
                        'agent_code' => $preApproved->agent_code,
                        'full_name' => $preApproved->full_name,
                        'mailer' => $activeMailerUsed,
                        'error' => $dispatchError,
                    ],
                    'sent_at' => $mailSent ? now() : null,
                    'failed_at' => !$mailSent ? now() : null,
                ]);
            } catch (\Throwable $logEx) {
                // Ignore log save errors
            }
        }

        // Also text the code to the phone on file when an SMS gateway
        // is configured. Either channel delivering is enough.
        $smsSent = false;
        if (!empty($targetPhone) && !app()->environment('testing')) {
            try {
                $provider = \App\Models\CustomApi::query()
                    ->where('service_type', 'sms_gateway')
                    ->where('status', true)
                    ->orderByDesc('priority')
                    ->first();
                if ($provider) {
                    $result = app(\App\Services\SmsService::class)->send(
                        $provider,
                        $targetPhone,
                        "Fuwa.NG: your agent profile claim code is {$otp}. It expires in 15 minutes."
                    );
                    $smsSent = !empty($result['ok']);
                }
            } catch (\Throwable $e) {
                Log::warning('Agent claim OTP SMS failed: ' . $e->getMessage());
            }
        }

        if (!$mailSent && !$smsSent) {
            return response()->json([
                'ok' => false,
                'message' => 'Unable to send the verification code at this moment. Please try again shortly.',
            ], 500);
        }

        $maskedEmail = $targetEmail !== '' ? $this->maskEmail($targetEmail) : null;
        $maskedPhone = $targetPhone !== '' ? $this->maskPhone($targetPhone) : null;
        $sentTo = $mailSent && $smsSent
            ? "{$maskedEmail} and {$maskedPhone}"
            : ($mailSent ? $maskedEmail : $maskedPhone);

        return response()->json([
            'ok' => true,
            'message' => "Verification code sent to {$sentTo}.",
            'masked_email' => $maskedEmail,
            'masked_phone' => $maskedPhone,
            'cooldown_seconds' => 60,
        ]);
    }

    public function store(Request $request, AccountKycIdentityService $kycService)
    {
        if ($request->filled('company_agent_code')) {
            $request->merge(['company_agent_code' => strtoupper(trim((string)$request->input('company_agent_code')))]);
        }
        if ($request->filled('claim_otp')) {
            $request->merge(['claim_otp' => preg_replace('/\D/', '', (string)$request->input('claim_otp'))]);
        }

        $agentType = $request->input('agent_type', 'new');

        // If existing agent pre-approved profile is being submitted with masked email or phone,
        // hydrate them with authentic pre-approved credentials before validation.
        if ($agentType === 'existing' && $request->filled('company_agent_code')) {
            $preApprovedLookup = PreApprovedAgent::where('agent_code', $request->input('company_agent_code'))->first();
            if ($preApprovedLookup) {
                $submittedEmail = (string)$request->input('email');
                $submittedPhone = (string)$request->input('phone_number');

                if ((empty($submittedEmail) || str_contains($submittedEmail, '*')) && !empty($preApprovedLookup->email)) {
                    $request->merge(['email' => $preApprovedLookup->email]);
                }
                if ((empty($submittedPhone) || str_contains($submittedPhone, '*')) && !empty($preApprovedLookup->phone_number)) {
                    $request->merge(['phone_number' => $preApprovedLookup->phone_number]);
                }
            }
        }
        
        $rules = [
            'agent_type' => ['required', 'string', 'in:existing,new'],
            'company_agent_code' => ['required_if:agent_type,existing', 'nullable', 'string', 'max:50'],
            'claim_otp' => ['nullable', 'string', 'digits:6'],
            'full_name' => ['required', 'string', 'max:255'],
            'phone_number' => ['required', 'string', 'max:20'],
            'email' => ['required', 'email', 'max:255', new \App\Rules\CompleteEmailDomain],
            'password' => [Auth::check() ? 'nullable' : 'required', 'nullable', 'string', 'min:8', 'confirmed'],
            'bvn' => ['required', 'string', 'digits:11'],
            'nin' => ['required', 'string', 'digits:11'],
            'state' => ['required', 'string', 'max:100'],
            'residential_address' => ['required', 'string', 'max:1000'],
            'office_address' => ['required', 'string', 'max:1000'],
            'has_machine' => ['required', 'boolean'],
            // Agents may register without a machine (owner's ruling, 2026-11-27):
            // the IMEI is only required when the agent says they have a device,
            // or when claiming an existing pre-approved profile.
            'machine_imei' => ['nullable', 'string', 'max:100', \Illuminate\Validation\Rule::requiredIf(
                fn () => $request->input('agent_type') === 'existing'
                    || filter_var($request->input('has_machine'), FILTER_VALIDATE_BOOLEAN)
            )],
        ];

        $messages = [
            'machine_imei.required' => 'Machine IMEI / Device Terminal ID is required when you have an enrollment device. If you do not have one yet, choose "No" above — you can register now and add the IMEI later.',
        ];

        $validated = $request->validate($rules, $messages);

        // All existing agents must have machine set to true
        if ($validated['agent_type'] === 'existing') {
            $validated['has_machine'] = true;
        }

        // Existing-agent registration is a claim on a specific
        // unclaimed roster row, proven by OTP. A code that matches no
        // unclaimed row is rejected plainly: no fast-track, no
        // self-chosen company code (P0-32).
        $preApprovedRecord = null;
        $claimOtpProven = false;
        if ($validated['agent_type'] === 'existing') {
            $code = strtoupper(trim((string) ($validated['company_agent_code'] ?? '')));

            $preApprovedRecord = PreApprovedAgent::where('is_claimed', false)
                ->whereRaw('UPPER(agent_code) = ?', [$code])
                ->first();

            if (!$preApprovedRecord) {
                $alreadyClaimed = PreApprovedAgent::where('is_claimed', true)
                    ->whereRaw('UPPER(agent_code) = ?', [$code])
                    ->exists();

                return back()
                    ->withInput()
                    ->withErrors(['company_agent_code' => $alreadyClaimed
                        ? 'This pre-approved agent profile has already been claimed. If this is your profile, log in to your account or contact support.'
                        : 'We could not find an unclaimed pre-approved agent profile with that agent code. Check the code and try again, or register as a new agent.']);
            }

            if (empty($validated['claim_otp'])) {
                return back()
                    ->withInput()
                    ->withErrors(['claim_otp' => 'Profile Claim Verification OTP is required to claim this pre-approved agent profile. Please click "Send Email OTP" to verify account ownership.']);
            }

            $otpKey = $this->claimOtpCacheKey($preApprovedRecord->agent_code);
            $entry = Cache::get($otpKey);
            $otpValid = is_array($entry)
                && !empty($entry['hash'])
                && !empty($entry['expires_at'])
                && now()->lessThanOrEqualTo(\Carbon\Carbon::parse($entry['expires_at']))
                && strtolower(trim((string) $preApprovedRecord->email)) === ($entry['email'] ?? null)
                && hash_equals($entry['hash'], hash('sha256', (string) $validated['claim_otp']));

            if (!$otpValid) {
                // Count the failure against this OTP and destroy it
                // after 5 wrong attempts, so 6 digits cannot be
                // brute forced inside the 15 minute window (P0-13).
                if (is_array($entry)) {
                    $attempts = (int) ($entry['attempts'] ?? 0) + 1;
                    if ($attempts >= 5) {
                        Cache::forget($otpKey);
                    } else {
                        $entry['attempts'] = $attempts;
                        Cache::put($otpKey, $entry, 900);
                    }
                }

                return back()
                    ->withInput()
                    ->withErrors(['claim_otp' => 'Invalid or expired email verification OTP. Please click "Send Email OTP" to receive a fresh verification code.']);
            }

            Cache::forget($otpKey);
            $claimOtpProven = true;

            // Lock prefilled info from the roster record.
            $validated['company_agent_code'] = $preApprovedRecord->agent_code;
            $validated['full_name'] = $preApprovedRecord->full_name ?: trim($preApprovedRecord->first_name . ' ' . $preApprovedRecord->last_name);
            if (!empty($preApprovedRecord->email)) {
                $validated['email'] = $preApprovedRecord->email;
            }
            if (!empty($preApprovedRecord->phone_number)) {
                $validated['phone_number'] = $preApprovedRecord->phone_number;
            }
        }

        // Find or create User record
        $user = Auth::user();
        if (!$user) {
            $existingUser = User::where('email', $validated['email'])->first();
            if ($existingUser) {
                $loginUrl = route('login', [
                    'email' => $validated['email'],
                    'redirect' => route('agent.register', ['type' => $validated['agent_type'] ?? 'existing'])
                ]);
                return back()
                    ->withInput()
                    ->with('existing_account_login_url', $loginUrl)
                    ->withErrors(['email' => 'An account with this email address already exists. Please log in to your account first to link your enrollment agent profile.']);
            }

            // Email is only marked verified when ownership was just
            // proven: the claim OTP was sent to this same address.
            // Everyone else gets the normal verification email, so
            // registering with another person's email grants nothing
            // and does not lock the real owner out (P0-31).
            $emailProven = $claimOtpProven
                && $preApprovedRecord
                && strtolower(trim((string) $preApprovedRecord->email)) === strtolower(trim($validated['email']));

            $user = User::create([
                'fullname' => $validated['full_name'],
                'number' => $validated['phone_number'],
                'email' => $validated['email'],
                'username' => User::generateUniqueUsername($validated['email']),
                'password' => Hash::make($validated['password']),
                'user_status' => 'active',
                'email_verified_at' => $emailProven ? now() : null,
            ]);
            Auth::login($user);

            if (!$emailProven) {
                try {
                    $user->sendEmailVerificationNotification();
                } catch (\Throwable $e) {
                    Log::warning('Agent registration verification email failed', [
                        'user_id' => $user->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        if ($user->enrollmentAgent && $user->enrollmentAgent->isApproved()) {
            return redirect()->route('agent.dashboard')->with('info', 'You are already an approved enrollment agent.');
        }
        if ($user->enrollmentAgent && in_array($user->enrollmentAgent->status, ['suspended', 'rejected'], true)) {
            return back()->withErrors(['email' => 'Your agent application was ' . $user->enrollmentAgent->status . '. Contact support; re-registering cannot reset it.']);
        }
        // Identity fields freeze once set, and BVN/NIN/IMEI are unique
        // across agents (P2-28).
        $existingAgent = $user->enrollmentAgent;
        foreach (['bvn' => 'BVN', 'nin' => 'NIN', 'machine_imei' => 'Machine IMEI'] as $field => $label) {
            $value = $validated[$field] ?? null;
            if ($existingAgent && !empty($existingAgent->{$field})) {
                $validated[$field] = $existingAgent->{$field};
                $value = $validated[$field];
            }
            if (!empty($value) && EnrollmentAgent::where($field, $value)
                ->when($existingAgent, fn ($q) => $q->where('id', '!=', $existingAgent->id))->exists()) {
                return back()->withInput()->withErrors([$field => "This {$label} is already registered to another agent. Contact support if this is an error."]);
            }
        }

        $ninVerificationMeta = null;
        $ninVerified = false;
        $ninServerStatus = 'pending_fallback';
        $finalFullName = $validated['full_name'];

        try {
            // Attempt real-time NIN verification using existing KYC stack
            $verificationRes = $kycService->verifyNinForTier(
                $user,
                $validated['nin']
            );

            if (($verificationRes['status'] ?? null) === true || strtolower((string)($verificationRes['status'] ?? '')) === 'success') {
                $ninVerified = true;
                $ninServerStatus = 'verified';
                $ninVerificationMeta = $verificationRes;

                // Extract official verified NIMC name if returned by provider
                $verifiedName = trim(($verificationRes['data']['firstname'] ?? $verificationRes['firstname'] ?? '') . ' ' . ($verificationRes['data']['lastname'] ?? $verificationRes['lastname'] ?? ''));
                if (!empty($verifiedName)) {
                    $finalFullName = $verifiedName;
                    $user->update(['fullname' => $finalFullName]);
                }
            } else {
                // Non-blocking fallback: if server returns error or unconfigured, allow agent registration to proceed
                $ninServerStatus = 'pending_fallback';
                $ninVerificationMeta = [
                    'status' => 'pending_fallback',
                    'reason' => $verificationRes['message'] ?? 'NIN server gateway unreachable during registration',
                    'timestamp' => now()->toIso8601String(),
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('NIN verification server down during agent pre-login registration', [
                'user_id' => $user->id,
                'nin' => $validated['nin'],
                'error' => $e->getMessage(),
            ]);

            // Server down fallback — DO NOT BLOCK REGISTRATION
            $ninServerStatus = 'pending_fallback';
            $ninVerificationMeta = [
                'status' => 'pending_fallback',
                'reason' => 'Server exception: ' . $e->getMessage(),
                'timestamp' => now()->toIso8601String(),
            ];
        }

        $agent = EnrollmentAgent::updateOrCreate(
            ['user_id' => $user->id],
            [
                'agent_type' => $validated['agent_type'],
                'company_agent_code' => $validated['company_agent_code'] ?? null,
                'is_fast_tracked' => ($validated['agent_type'] === 'existing'),
                'full_name' => $finalFullName,
                'phone_number' => $validated['phone_number'],
                'state' => $validated['state'],
                'residential_address' => $validated['residential_address'],
                'office_address' => $validated['office_address'],
                'bvn' => $validated['bvn'],
                'nin' => $validated['nin'],
                'nin_verified' => $ninVerified,
                'nin_server_status' => $ninServerStatus,
                'nin_verification_meta' => $ninVerificationMeta,
                'has_machine' => (bool)$validated['has_machine'],
                'machine_imei' => (bool)$validated['has_machine'] ? ($validated['machine_imei'] ?? null) : null,
                'status' => 'pending',
                'onboarding_step' => 'basic_info',
            ]
        );

        // Mark pre-approved record as claimed atomically inside transaction
        if ($preApprovedRecord) {
            DB::transaction(function () use ($preApprovedRecord, $user, $agent) {
                $preApproved = PreApprovedAgent::where('is_claimed', false)
                    ->whereKey($preApprovedRecord->id)
                    ->lockForUpdate()
                    ->first();

                if ($preApproved) {
                    $preApproved->update([
                        'is_claimed' => true,
                        'claimed_at' => now(),
                        'claimed_by_user_id' => $user->id,
                    ]);

                    if (empty($agent->company_agent_code)) {
                        $agent->update(['company_agent_code' => $preApproved->agent_code]);
                    }

                    if ($preApproved->has_paid_license && $agent->license_status !== 'paid') {
                        $agent->update([
                            'license_status' => 'paid',
                            'license_fee_paid' => \App\Models\EnrollmentAgent::getEffectiveLicenseFee(),
                            'license_payment_method' => $preApproved->license_payment_method ?: 'legacy_pre_platform',
                            'license_paid_at' => now(),
                            'license_admin_notes' => $preApproved->license_notes ?: 'Accredited via master pre-approved roster',
                        ]);
                    }
                }
            });
        }

        if (!$user->hasVerifiedEmail()) {
            return redirect()->route('verification.notice')
                ->with('success', 'Registration received. We sent a verification link to your email. Click it to verify your account, then continue your agent onboarding.');
        }

        $msg = $ninServerStatus === 'verified'
            ? 'Phase 1 registration complete! Your NIN was verified. Welcome to your Agent Dashboard.'
            : 'Phase 1 registration complete! (NIN server is currently offline; your NIN will be verified in the background). Welcome to your Agent Dashboard.';

        // Pending agents continue on the onboarding portal; the
        // dashboard opens once the application is approved.
        return redirect()->route($agent->isApproved() ? 'agent.dashboard' : 'agent.onboarding.index')->with('success', $msg);
    }
}
