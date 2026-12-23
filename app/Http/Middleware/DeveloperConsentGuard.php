<?php

namespace App\Http\Middleware;

use App\Models\DeveloperApiRequestLog;
use App\Services\DeveloperApi\DeveloperApiGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Consent chain + same-identifier velocity for developer identity
 * POSTs. Runs after token auth and before test mode, so test keys
 * enforce the same request shape developers will ship against live
 * (velocity itself is live-only). Status polls (mode=status) are
 * reads of an existing record and need no fresh attestation.
 */
class DeveloperConsentGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST')
            || ! str_contains($request->path(), 'api/v1/verifications')
            || $request->input('mode') === 'status') {
            return $next($request);
        }

        $guard = app(DeveloperApiGuard::class);
        if ($error = $guard->validateConsent($request)) {
            $this->logRejected($request, 422);

            return $error;
        }
        if ($error = $guard->checkVelocity($request)) {
            $this->logRejected($request, $error->getStatusCode());

            return $error;
        }

        return $next($request);
    }

    /** Rejected attempts are logged too: they count toward velocity. */
    private function logRejected(Request $request, int $status): void
    {
        try {
            DeveloperApiRequestLog::query()->create(array_merge([
                'api_token_id' => $request->attributes->get('api_token')?->id,
                'user_id' => $request->user()?->id,
                'endpoint_slug' => basename($request->path()),
                'method' => 'POST',
                'path' => '/' . ltrim($request->path(), '/'),
                'status_code' => $status,
                'identifier_hash' => $request->attributes->get('identifier_hash'),
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 1000),
                'requested_at' => now(),
            ], DeveloperApiGuard::attestationColumns($request)));
        } catch (\Throwable) {
        }
    }
}
