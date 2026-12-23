<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function applyForApi(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'intended_use' => ['required', 'string', 'max:500'],
            'website' => ['nullable', 'url'],
            'company_name' => ['nullable', 'string', 'max:120'],
            'accept_dpa_terms' => ['required', 'accepted'],
        ]);

        $user = User::where('email', $request->email)->first();
        if (!$user || !Hash::check($request->password, $user->password)) {
            return response()->json(['status' => false, 'message' => 'Invalid credentials.'], 401);
        }

        if ($user->api_access_status === 'approved') {
            return response()->json(['status' => false, 'message' => 'Your API access is already approved.'], 400);
        }

        if ($user->api_access_status === 'pending') {
            return response()->json(['status' => false, 'message' => 'Your API application is still pending review.'], 400);
        }

        $user->api_access_status = 'pending';
        $user->api_application_details = [
            'intended_use' => $request->intended_use,
            'website' => $request->website,
            'company_name' => $request->company_name,
            'applied_at' => now()->toIso8601String(),
        ];
        $user->dpa_accepted_at = now();
        $user->dpa_version = \App\Services\DeveloperApi\DeveloperApiGuard::DPA_VERSION;
        $user->terms_accepted_at = now();
        $user->terms_version = \App\Services\DeveloperApi\DeveloperApiGuard::TERMS_VERSION;
        $user->save();

        return response()->json([
            'status' => true,
            'message' => 'Your API application has been submitted and is pending review.',
        ]);
    }

    public function me(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        return response()->json([
            'status' => true,
            'data' => [
                'id' => $user->id,
                'email' => $user->email,
                'fullname' => $user->fullname ?? null,
                'username' => $user->username ?? null,
                'currency' => 'NGN',
                'balance_kobo' => \App\Support\Money::toKobo((float) ($user->balance->user_balance ?? 0)),
            ],
        ]);
    }

    public function revokeCurrent(Request $request)
    {
        /** @var ApiToken|null $token */
        $token = $request->attributes->get('api_token');
        if (!$token) {
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $token->forceFill(['revoked_at' => now()])->save();

        return response()->json(['status' => true, 'message' => 'Token revoked.']);
    }
}

