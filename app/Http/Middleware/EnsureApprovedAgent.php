<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureApprovedAgent
{
    /**
     * Only approved enrollment agents pass. Pending agents keep the
     * onboarding portal (document upload, compliance, licence) which
     * sits outside this middleware; rejected and suspended agents
     * lose dashboard, developer API and ID card access (P0-16).
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        $agent = $user?->enrollmentAgent;

        if (! $user || ! $agent) {
            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Access denied. You must be an enrollment agent.',
                ], 403);
            }

            return redirect()->route('agent.register')->with('info', 'Please submit your agent registration first.');
        }

        if (! $agent->isApproved()) {
            $message = match ($agent->status) {
                'suspended' => 'Your agent account is suspended. Contact support if you believe this is a mistake.',
                'rejected' => 'Your agent application was not approved. Contact support if you need help.',
                default => 'Your agent application is still under review. Complete your onboarding documents while you wait.',
            };

            if ($request->expectsJson()) {
                return response()->json([
                    'status' => 'error',
                    'message' => $message,
                ], 403);
            }

            return redirect()->route('agent.onboarding.index')->with('info', $message);
        }

        session(['active_dashboard_mode' => 'agency']);

        return $next($request);
    }
}
