<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\EnrollmentAgent;
use App\Services\Payments\PaystackBankService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class AgentOnboardingController extends Controller
{
    public function showPortal()
    {
        $user = Auth::user();
        $agent = $user->enrollmentAgent;

        if (!$agent) {
            return redirect()->route('agent.register')->with('info', 'Please submit your basic agent details first.');
        }

        if ($agent->isFullyActivated()) {
            return redirect()->route('agent.dashboard');
        }

        $effectiveFee = EnrollmentAgent::getEffectiveLicenseFee();
        $isPromo = EnrollmentAgent::isPromoActive();
        $promoEndsAt = EnrollmentAgent::licensePromoEndsAt();
        $manualFunding = \Illuminate\Support\Facades\DB::table('manual_funding')->first();
        $walletBalance = $user->wallet_balance;
        $paystackKey = \App\Support\PaymentProviderCredentials::paystack()['public_key'];

        $banks = app(PaystackBankService::class)->banks();

        return view('agent.onboarding.index', compact(
            'agent', 'effectiveFee', 'isPromo', 'promoEndsAt', 'manualFunding', 'walletBalance', 'paystackKey', 'banks'
        ));
    }

    public function uploadDocs(Request $request)
    {
        $user = Auth::user();
        $agent = $user->enrollmentAgent;

        if (!$agent) {
            return redirect()->route('agent.register');
        }

        // Approved, suspended and rejected agents cannot silently
        // replace KYC documents or bank details. Changes after a
        // decision go through admin review (P2-28).
        if (in_array($agent->status, ['approved', 'suspended', 'rejected'], true)) {
            return back()->with('error', 'Your documents and bank details are locked after review. Contact support if something must change.');
        }

        $validated = $request->validate([
            'utility_bill' => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp,pdf', 'max:5120'],
            'picture' => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'business_doc' => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp,pdf', 'max:5120'],
            'business_registration_number' => ['nullable', 'string', 'max:100'],
            'shop_pictures' => ['nullable', 'array', 'max:6'],
            'shop_pictures.*' => ['file', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'bank_code' => ['nullable', 'string', 'max:20'],
            'bank_account_number' => ['nullable', 'string', 'digits:10'],
            'bvn' => ['nullable', 'string', 'digits:11'],
        ]);

        $updates = [];

        if ($request->hasFile('utility_bill')) {
            if (!empty($agent->utility_bill_path)) {
                Storage::disk('public')->delete($agent->utility_bill_path);
            }
            $updates['utility_bill_path'] = $request->file('utility_bill')->store('agent_kyc', 'public');
            AgentMediaController::mirrorToPublicStorage($updates['utility_bill_path']);
        }

        if ($request->hasFile('picture')) {
            if (!empty($agent->picture_path)) {
                Storage::disk('public')->delete($agent->picture_path);
            }
            $updates['picture_path'] = $request->file('picture')->store('agent_kyc', 'public');
            AgentMediaController::mirrorToPublicStorage($updates['picture_path']);
        }

        if ($request->hasFile('business_doc')) {
            if (!empty($agent->business_registration_doc_path)) {
                Storage::disk('public')->delete($agent->business_registration_doc_path);
            }
            $updates['business_registration_doc_path'] = $request->file('business_doc')->store('agent_kyc', 'public');
            AgentMediaController::mirrorToPublicStorage($updates['business_registration_doc_path']);
        }

        if ($request->filled('business_registration_number')) {
            $updates['business_registration_number'] = $validated['business_registration_number'];
        }

        if ($request->hasFile('shop_pictures')) {
            foreach ($agent->shop_picture_paths ?? [] as $oldPath) {
                Storage::disk('public')->delete($oldPath);
            }
            $paths = [];
            foreach ($request->file('shop_pictures') as $picture) {
                $stored = $picture->store('agent_kyc', 'public');
                AgentMediaController::mirrorToPublicStorage($stored);
                $paths[] = $stored;
            }
            $updates['shop_picture_paths'] = $paths;
        }

        // Bank details are verified against the bank's own records
        // before they are saved (owner ruling 2026-12-08): the stored
        // account name is the resolved name, never a typed one. An
        // unchanged, already verified pair is not re-checked.
        if ($request->filled('bank_code') || $request->filled('bank_account_number')) {
            $bankCode = (string) ($validated['bank_code'] ?? '');
            $accountNumber = (string) ($validated['bank_account_number'] ?? '');

            if ($bankCode === '' || $accountNumber === '') {
                throw ValidationException::withMessages([
                    'bank_account_number' => 'Select your bank and enter the full 10-digit account number.',
                ]);
            }

            $unchanged = $agent->bank_code === $bankCode && $agent->bank_account_number === $accountNumber;
            if (!$unchanged) {
                $bankService = app(PaystackBankService::class);
                $resolved = $bankService->resolve($bankCode, $accountNumber);
                if ($resolved === null) {
                    throw ValidationException::withMessages([
                        'bank_account_number' => 'We could not confirm that account number with the bank. Check the bank and the account number, then try again.',
                    ]);
                }
                $updates['bank_code'] = $bankCode;
                $updates['bank_name'] = $bankService->bankName($bankCode);
                $updates['bank_account_number'] = $accountNumber;
                $updates['bank_account_name'] = $resolved['account_name'];
                $nameWords = array_filter(preg_split('/\s+/', strtoupper((string) $agent->full_name)));
                $resolvedUpper = strtoupper((string) $resolved['account_name']);
                $matches = collect($nameWords)->contains(fn ($w) => strlen($w) > 2 && str_contains($resolvedUpper, $w));
                $meta = (array) ($agent->meta ?? []);
                $meta['bank_name_matches_agent'] = $matches;
                $updates['meta'] = $meta;
            }
        }

        // BVN is collected at registration; agents whose record predates
        // that (or was created for them) supply it here. Once set it is
        // not editable from this form.
        if (empty($agent->bvn) && $request->filled('bvn')) {
            $updates['bvn'] = $validated['bvn'];
        }

        if (!empty($updates)) {
            $updates['onboarding_step'] = 'kyc_docs';
            $agent->update($updates);
        }

        return back()->with('success', 'Profile photo and KYC documents updated. Your account still needs admin approval before it is activated.');
    }

    public function acceptCompliance(Request $request)
    {
        $user = Auth::user();
        $agent = $user->enrollmentAgent;

        if (!$agent) {
            return redirect()->route('agent.register');
        }

        if (in_array($agent->status, ['approved', 'suspended', 'rejected'], true)) {
            return back()->with('error', 'Your application has already been decided. Contact support if you need help.');
        }

        $missingDocuments = $agent->missingRequiredDocuments();
        if (!empty($missingDocuments)) {
            return back()->with('error', 'Please provide the following before accepting compliance terms: ' . implode(', ', $missingDocuments) . '.');
        }

        $request->validate([
            'agree_no_non_appearance' => ['required', 'accepted'],
            'agree_no_illegal_enrollment' => ['required', 'accepted'],
            'agree_data_privacy' => ['required', 'accepted'],
            'agree_no_terminal_tampering' => ['required', 'accepted'],
            'agree_legal_liability' => ['required', 'accepted'],
        ]);

        $agent->update([
            'accepted_terms' => true,
            'terms_accepted_at' => now(),
            'onboarding_step' => 'submitted',
            'status' => 'pending',
        ]);

        return back()->with('success', 'Your full Agency KYC application & NIMC Code of Conduct agreement have been submitted! An administrator will review your application shortly.');
    }

    public function resolveBank(Request $request)
    {
        if (!Auth::user()?->enrollmentAgent) {
            return response()->json(['status' => false, 'message' => 'Agent profile required.'], 403);
        }
        $validated = $request->validate([
            'bank_code' => ['required', 'string', 'max:20'],
            'bank_account_number' => ['required', 'string', 'digits:10'],
        ]);

        $resolved = app(PaystackBankService::class)->resolve($validated['bank_code'], $validated['bank_account_number']);

        if ($resolved === null) {
            return response()->json([
                'status' => false,
                'message' => 'We could not confirm that account number with the bank. Check the bank and the account number, then try again.',
            ], 422);
        }

        return response()->json([
            'status' => true,
            'account_name' => $resolved['account_name'],
        ]);
    }
}
