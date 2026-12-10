<?php

namespace App\Http\Controllers\Auth\Auctions;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuctionsAuthController extends Controller
{
    public function showLoginForm()
    {
        return view('auctions.auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $request->session()->regenerate();
            return redirect()->intended(route('auction.dashboard'));
        }

        return back()->withErrors([
            'email' => 'The provided credentials do not match our records.',
        ])->onlyInput('email');
    }

    public function showRegisterForm()
    {
        return view('auctions.auth.register');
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

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('public.auctions.index');
    }
}
