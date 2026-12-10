<?php

namespace App\Http\Controllers\Auth\Logistics;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\SSOBridgeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class LogisticsAuthController extends Controller
{
    public function showLoginForm()
    {
        return view('logistics.auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $request->session()->regenerate();
            return redirect()->intended(route('logistics.dashboard'));
        }

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    public function showRegisterForm()
    {
        return view('logistics.auth.register');
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'fullname' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password' => ['required', 'string', 'min:8'],
            'phone' => ['nullable', 'string', 'max:25'],
            'phone_number' => ['nullable', 'string', 'max:25'],
        ]);

        $phone = $validated['phone'] ?? $validated['phone_number'] ?? $request->input('number');

        $user = User::create([
            'fullname' => $validated['fullname'],
            'email' => $validated['email'],
            'number' => $phone,
            'username' => User::generateUniqueUsername($validated['email']),
            'password' => Hash::make($validated['password']),
            'user_status' => 'active',
            // No auto-verification: registering with another person's
            // email must not mark it verified (P0-31).
            'email_verified_at' => null,
        ]);

        Auth::login($user);

        try {
            $user->sendEmailVerificationNotification();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Registration verification email failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        return redirect()->route('verification.notice')
            ->with('success', 'Registration received. We sent a verification link to your email. Click it to verify your account.');
    }

    public function ssoLogin(Request $request, SSOBridgeService $ssoService)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json(['status' => false, 'message' => 'Unauthenticated'], 401);
        }

        $token = $ssoService->generateServiceToken($user, 'logistics');

        return response()->json([
            'status' => true,
            'sso_token' => $token,
            'redirect_url' => route('logistics.dashboard', ['sso_token' => $token]),
        ]);
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('logistics.home');
    }
}
