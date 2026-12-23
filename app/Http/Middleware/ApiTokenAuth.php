<?php

namespace App\Http\Middleware;

use App\Exceptions\AuthenticationException;
use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class ApiTokenAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $this->extractToken($request);
        if (!$token) {
            throw new AuthenticationException('Missing API token.', 'Missing API token.');
        }

        $tokenHash = hash('sha256', $token);
        $apiToken = ApiToken::query()->where('token_hash', $tokenHash)->first();

        if (!$apiToken) {
            throw new AuthenticationException('Invalid API token.', 'Invalid API token.');
        }

        if ($apiToken->revoked_at) {
            throw new AuthenticationException('API token revoked.', 'API token revoked.');
        }

        if ($apiToken->expires_at && $apiToken->expires_at->isPast()) {
            throw new AuthenticationException('API token expired.', 'API token expired.');
        }

        $user = $apiToken->user;
        if (!$user) {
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
        $userBalance = (float) ($user->balance->user_balance ?? 0.0);

        $isFreeStatusCheck = $request->input('mode') === 'status'
            || str_contains($request->path(), 'status');
        if ($request->isMethod('POST') && !$isFreeStatusCheck && $userBalance < $minBalance) {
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
        $apiToken->forceFill(['last_used_at' => now()])->save();

        return $next($request);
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
        if (str_starts_with($token, 'nx_')) {
            return substr($token, 3);
        }
        return $token;
    }
}

