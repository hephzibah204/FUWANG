<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\KycService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use PragmaRX\Google2FA\Google2FA;

class ProfileController extends Controller
{
    private const PENDING_2FA_SESSION_KEY = 'profile_2fa_pending_secret';

    public function index()
    {
        $user = Auth::user();

        $kycService = app(KycService::class);
        $kycService->refreshUserTier($user);
        $user->refresh();
        $kycSummary = $kycService->tierUpgradeSummary($user);

        $google2fa_secret = '';
        if (! $user->google2fa_secret) {
            $google2fa_secret = session(self::PENDING_2FA_SESSION_KEY);
            if (! $google2fa_secret) {
                $google2fa_secret = (new Google2FA)->generateSecretKey();
                session([self::PENDING_2FA_SESSION_KEY => $google2fa_secret]);
            }
        }

        $google2fa_qr_url = '';
        if ($google2fa_secret !== '') {
            $g2fa = new Google2FA;
            $otpauth = $g2fa->getQRCodeUrl(config('app.name'), (string) $user->email, $google2fa_secret);
            $google2fa_qr_url = \App\Support\QrCodeDataUri::make($otpauth, 200) ?? '';
        }

        return view('profile.index', [
            'user' => $user,
            'google2fa_secret' => $google2fa_secret,
            'google2fa_qr_url' => $google2fa_qr_url,
            'kycSummary' => $kycSummary,
        ]);
    }

    public function enableTwoFactor(Request $request)
    {
        $request->validate([
            'secret' => ['nullable', 'string', 'min:16', 'max:64'],
            'one_time_password' => ['required', 'string', 'size:6'],
            'current_password' => ['required', 'string'],
        ]);

        $user = Auth::user();
        if ($user->google2fa_secret) {
            return response()->json(['status' => false, 'message' => 'Two-factor authentication is already enabled.']);
        }

        if (! Hash::check($request->current_password, $user->password)) {
            return response()->json(['status' => false, 'message' => 'Current password is incorrect.']);
        }

        // Only the secret this session was issued can be enrolled.
        $pendingSecret = (string) session(self::PENDING_2FA_SESSION_KEY, '');
        if ($pendingSecret === '' || ($request->filled('secret') && ! hash_equals($pendingSecret, (string) $request->secret))) {
            return response()->json(['status' => false, 'message' => 'Setup session expired. Reload the page and try again.']);
        }

        $google2fa = new Google2FA;
        if (! $google2fa->verifyKey($pendingSecret, $request->one_time_password)) {
            return response()->json(['status' => false, 'message' => 'Invalid verification code. Try again.']);
        }

        $user->forceFill(['google2fa_secret' => $pendingSecret])->save();
        session()->forget(self::PENDING_2FA_SESSION_KEY);

        return response()->json(['status' => true, 'message' => 'Two-factor authentication enabled.']);
    }

    public function disableTwoFactor(Request $request)
    {
        $request->validate([
            'current_password' => ['required', 'string'],
        ]);

        $user = Auth::user();
        if (! $user->google2fa_secret) {
            return response()->json(['status' => false, 'message' => 'Two-factor authentication is not enabled.']);
        }

        if (! Hash::check($request->current_password, $user->password)) {
            return response()->json(['status' => false, 'message' => 'Current password is incorrect.']);
        }

        $user->forceFill(['google2fa_secret' => null])->save();
        session()->forget(self::PENDING_2FA_SESSION_KEY);

        return response()->json(['status' => true, 'message' => 'Two-factor authentication disabled.']);
    }

    public function security()
    {
        return redirect()->route('profile');
    }

    public function update(Request $request)
    {
        /** @var User $user */
        $user = Auth::user();

        $request->validate([
            'fullname' => 'nullable|string|max:100',
            'number' => ['nullable', 'string', 'max:25'],
            'username' => ['nullable', 'string', 'max:60', Rule::unique('users')->ignore($user->id)],
            'avatar' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:2048',
            'remove_avatar' => 'nullable|boolean',
            'current_password' => 'required_with:new_password|string',
            'new_password' => ['nullable', 'string', 'confirmed', Password::min(8)->mixedCase()->numbers()->symbols()],
            'current_pin' => 'required_with:new_pin|string',
            'new_pin' => 'nullable|string|digits:4',
        ]);

        $data = [];

        if ($request->has('fullname')) {
            $data['fullname'] = trim((string) $request->fullname);
        }

        if ($request->has('number')) {
            $data['number'] = trim((string) $request->number);
        }

        if ($request->filled('username')) {
            $data['username'] = strtolower(trim((string) $request->username));
        }

        // Handle Avatar Upload or Removal
        if ($request->boolean('remove_avatar')) {
            if ($user->avatar && Storage::disk('public')->exists($user->avatar)) {
                Storage::disk('public')->delete($user->avatar);
            }
            $data['avatar'] = null;
        } elseif ($request->hasFile('avatar')) {
            if ($user->avatar && Storage::disk('public')->exists($user->avatar)) {
                Storage::disk('public')->delete($user->avatar);
            }
            $path = $request->file('avatar')->store('avatars', 'public');
            $data['avatar'] = $path;
        }

        // Handle Password Change
        if ($request->filled('new_password')) {
            if (! Hash::check($request->current_password, $user->password)) {
                $err = 'Current password is incorrect.';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['status' => false, 'message' => $err], 422);
                }
                return back()->with('error', $err);
            }
            $data['password'] = Hash::make($request->new_password);
        }

        // Handle Transaction PIN Change
        if ($request->filled('new_pin')) {
            if (! $this->transactionPinMatches($user, (string) $request->current_pin)) {
                $err = 'Current PIN is incorrect.';
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json(['status' => false, 'message' => $err], 422);
                }
                return back()->with('error', $err);
            }
            $data['transaction_pin'] = $request->new_pin;
        }

        if (! empty($data)) {
            $user->update($data);
            if (array_key_exists('password', $data)) {
                \App\Support\CredentialRevocation::revokeAll($user, session()->getId());
            }
            if (array_key_exists('transaction_pin', $data)) {
                session(['transaction_pin' => $data['transaction_pin']]);
            }
        }

        $user->refresh();

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'status' => true,
                'message' => 'Profile updated successfully.',
                'user' => [
                    'fullname' => $user->fullname,
                    'username' => $user->username,
                    'email' => $user->email,
                    'number' => $user->number,
                    'avatar_url' => $user->avatar_url,
                ],
            ]);
        }

        return back()->with('success', 'Profile updated successfully.');
    }

    /**
     * Registration stores PIN as plain digits; older profile updates may have used Hash::make.
     */
    private function transactionPinMatches(User $user, string $candidate): bool
    {
        $stored = $user->transaction_pin;
        if ($stored === null || $stored === '') {
            return false;
        }
        $stored = (string) $stored;
        if (str_starts_with($stored, '$2y$')
            || str_starts_with($stored, '$2a$')
            || str_starts_with($stored, '$2b$')
            || str_starts_with($stored, '$argon')) {
            return Hash::check($candidate, $stored);
        }

        return hash_equals($stored, $candidate);
    }
}
