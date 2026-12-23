<?php

namespace App\Http\Middleware;

use App\Exceptions\AuthenticationException;
use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use App\Models\DeveloperApiRequestLog;
use Symfony\Component\HttpFoundation\Response;

class ApiTokenAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->authFailures($request) >= 30) {
            return response()->json(['status' => false, 'message' => 'Too many failed authentication attempts.', 'error' => 'rate_limited'], 429)
                ->header('Retry-After', '60');
        }
        $token = $this->extractToken($request);
        if (!$token) {
            $this->recordAuthFailure($request);
            throw new AuthenticationException('Missing API token.', 'Missing API token.');
        }

        $tokenHash = hash('sha256', $token);
        $apiToken = ApiToken::query()->where('token_hash', $tokenHash)->first();

        if (!$apiToken) {
            $this->recordAuthFailure($request);
            throw new AuthenticationException('Invalid API token.', 'Invalid API token.');
        }

        if ($apiToken->suspended_at) {
            return response()->json(['status'=>false,'message'=>'This API token has been suspended. Contact support.','error'=>'token_suspended'],403);
        }

        if ($apiToken->revoked_at) {
            $this->recordAuthFailure($request);
            throw new AuthenticationException('API token revoked.', 'API token revoked.');
        }

        if ($apiToken->expires_at && $apiToken->expires_at->isPast()) {
            $this->recordAuthFailure($request);
            throw new AuthenticationException('API token expired.', 'API token expired.');
        }

        $allow = is_array($apiToken->ip_allowlist ?? null) ? $apiToken->ip_allowlist : [];
        if ($allow !== [] && ! in_array($request->ip(), $allow, true)) {
            $this->recordAuthFailure($request);
            return response()->json(['status'=>false,'message'=>'This API token is not allowed from this IP address.','error'=>'ip_not_allowed'],403);
        }
        $user = $apiToken->user;
        if (!$user) {
            $this->recordAuthFailure($request);
            throw new AuthenticationException('API token user not found.', 'API token user not found.');
        }

        if ($user->api_access_status !== 'approved') {
            return response()->json([
                'status'        => false,
                'message'       => 'API access is not approved. Please contact support.',
                'error'         => 'api_access_denied',
                'access_status' => $user->api_access_status ?: 'none',
            ], 403);
        }

        // Token abilities are enforced per route group. Legacy '*'
        // tokens keep full access; scoped tokens only reach their group.
        $abilities = is_array($apiToken->abilities) ? $apiToken->abilities : [];
        // Empty abilities = legacy token issued before scopes existed.
        if ($abilities !== [] && ! in_array('*', $abilities, true)) {
            $path = trim($request->path(), '/');
            $required = str_starts_with($path, 'api/v1/vtu') ? 'vtu'
                : ((str_starts_with($path, 'api/v1/verifications') || str_starts_with($path, 'api/v1/legal')) ? 'verifications' : 'account');
            if (! in_array($required, $abilities, true)) {
                return response()->json([
                    'status' => false,
                    'message' => 'This API token does not have access to this service.',
                    'error' => 'insufficient_scope',
                    'required_ability' => $required,
                ], 403);
            }
        }

        // The minimum-balance gate applies to billable actions only.
        // Every billable API operation is a POST; reads (GET) and token
        // housekeeping (DELETE) must stay usable at any balance, so a
        // developer can always check their account or revoke a key.
        $minBalance = (float) \App\Models\SystemSetting::get('api_min_wallet_balance', 100.0);
        $userBalance = \App\Support\WalletBalance::forUser($user);

        $isFreeStatusCheck = $request->input('mode') === 'status'
            || str_contains($request->path(), 'status');
        if (($apiToken->environment ?? 'live') !== 'test' && $request->isMethod('POST') && !$isFreeStatusCheck && $userBalance < $minBalance) {
            app(\App\Services\DeveloperApi\DeveloperWebhookService::class)->dispatch($user->id, 'wallet.low_balance', ['balance' => $userBalance, 'minimum' => $minBalance]);
            // Do NOT revoke the token — the user may top up and retry.
            // Notify them via a 402 so they know to fund their wallet.
            return response()->json([
                'status'  => false,
                'message' => 'Insufficient wallet balance. Please fund your account to continue using the API.',
                'error'   => 'fund_not_sufficient',
                'minimum' => $minBalance,
            ], 402);
        }

        Auth::setUser($user);
        $request->attributes->set('api_token', $apiToken);
        try { $apiToken->forceFill(['last_used_at' => now(), 'last_used_ip' => $request->ip()])->save(); }
        catch (\Throwable) { try { $apiToken->forceFill(['last_used_at' => now()])->save(); } catch (\Throwable) {} }

        return $next($request);
    }

    private function authFailures(Request $request): int
    {
        return (int) Cache::get('api_auth_fail:' . hash('sha256', (string) $request->ip()), 0);
    }

    private function recordAuthFailure(Request $request): void
    {
        $key = 'api_auth_fail:' . hash('sha256', (string) $request->ip());
        Cache::add($key, 0, 60);
        Cache::increment($key);
        try {
            DeveloperApiRequestLog::query()->create([
                'endpoint_slug' => 'auth_failure', 'method' => strtoupper($request->method()),
                'path' => '/' . ltrim($request->path(), '/'), 'status_code' => 401,
                'ip_address' => $request->ip(), 'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'requested_at' => now(),
            ]);
        } catch (\Throwable) {
        }
    }

    private function extractToken(Request $request): ?string
    {
        $header = (string) ($request->header('Authorization') ?? '');
        if (stripos($header, 'Bearer ') === 0) {
            $value = trim(substr($header, 7));
            return $this->normalizeToken($value);
        }

        $value = (string) ($request->header('X-Api-Token') ?? $request->header('X-API-Token') ?? '');
        $value = trim($value);
        if ($value !== '') {
            return $this->normalizeToken($value);
        }

        return null;
    }

    private function normalizeToken(string $token): string
    {
        $token = trim($token);
        foreach (['nx_test_', 'nx_live_', 'nx_'] as $prefix) {
            if (str_starts_with($token, $prefix)) {
                return substr($token, strlen($prefix));
            }
        }
        return $token;
    }
}

