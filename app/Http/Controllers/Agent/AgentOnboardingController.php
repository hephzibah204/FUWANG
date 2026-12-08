<?php

namespace App\Http\Controllers\Agent;

use App\Http\Controllers\Controller;
use App\Models\EnrollmentAgent;
use Illuminate\Http\Request;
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
        $promoEndsAt = \App\Models\SystemSetting::get('agent_license_promo_ends_at', '2026-10-10 23:59:59');
        $manualFunding = \Illuminate\Support\Facades\DB::table('manual_funding')->first();
        $walletBalance = $user->wallet_balance;
        $paystackKey = \App\Support\PaymentProviderCredentials::paystack()['public_key'];

        return view('agent.onboarding.index', compact(
            'agent', 'effectiveFee', 'isPromo', 'promoEndsAt', 'manualFunding', 'walletBalance', 'paystackKey'
        ));
    }

    public function uploadDocs(Request $request)
    {
        $user = Auth::user();
        $agent = $user->enrollmentAgent;

        if (!$agent) {
            return redirect()->route('agent.register');
        }

        $validated = $request->validate([
            'utility_bill' => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp,pdf', 'max:5120'],
            'picture' => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'business_doc' => ['nullable', 'file', 'mimes:jpeg,png,jpg,webp,pdf', 'max:5120'],
            'business_registration_number' => ['nullable', 'string', 'max:100'],
            'shop_pictures' => ['nullable', 'array', 'max:6'],
            'shop_pictures.*' => ['file', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'bank_account_number' => ['nullable', 'string', 'digits:10'],
            'bank_account_name' => ['nullable', 'string', 'max:150'],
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

        foreach (['bank_name', 'bank_account_number', 'bank_account_name'] as $field) {
            if ($request->filled($field)) {
                $updates[$field] = $validated[$field];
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

        return back()->with('success', 'Profile photo & KYC documents updated successfully. Uploading a clear profile photo activates your agent account.');
    }

    public function acceptCompliance(Request $request)
    {
        $user = Auth::user();
        $agent = $user->enrollmentAgent;

        if (!$agent) {
            return redirect()->route('agent.register');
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
}
