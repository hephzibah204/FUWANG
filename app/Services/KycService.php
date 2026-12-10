<?php

namespace App\Services;

use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VerificationResult;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class KycService
{
    /**
     * Check if the entire KYC system is enabled.
     */
    public function isKycEnabled(): bool
    {
        return (bool) SystemSetting::get('kyc_enabled', true);
    }

    /**
     * Tier limits configuration
     * Returns limits for daily, monthly, and single transactions based on tier.
     */
    public function getTierLimits(int $tier): array
    {
        $limits = [
            0 => [
                'daily' => (float) SystemSetting::get('kyc_tier_0_daily_limit', 5000),
                'monthly' => (float) SystemSetting::get('kyc_tier_0_monthly_limit', 20000),
                'single' => (float) SystemSetting::get('kyc_tier_0_single_limit', 2000),
                'label' => 'Unverified',
            ],
            1 => [
                'daily' => (float) SystemSetting::get('kyc_tier_1_daily_limit', 50000),
                'monthly' => (float) SystemSetting::get('kyc_tier_1_monthly_limit', 200000),
                'single' => (float) SystemSetting::get('kyc_tier_1_single_limit', 20000),
                'label' => 'Tier 1 (Basic)',
            ],
            2 => [
                'daily' => (float) SystemSetting::get('kyc_tier_2_daily_limit', 500000),
                'monthly' => (float) SystemSetting::get('kyc_tier_2_monthly_limit', 2000000),
                'single' => (float) SystemSetting::get('kyc_tier_2_single_limit', 100000),
                'label' => 'Tier 2 (NIN/BVN)',
            ],
            3 => [
                'daily' => (float) SystemSetting::get('kyc_tier_3_daily_limit', 5000000),
                'monthly' => (float) SystemSetting::get('kyc_tier_3_monthly_limit', 20000000),
                'single' => (float) SystemSetting::get('kyc_tier_3_single_limit', 2000000),
                'label' => 'Tier 3 (VIP)',
            ],
        ];

        return $limits[$tier] ?? $limits[0];
    }

    /**
     * Check if a transaction is allowed for a user based on their KYC tier limits.
     */
    public function canTransact(User $user, float $amount): array
    {
        if (! $this->isKycEnabled()) {
            return ['allowed' => true];
        }

        $tier = (int) ($user->kyc_tier ?? 0);
        $limits = $this->getTierLimits($tier);

        // 1. Single transaction limit check
        if ($amount > $limits['single']) {
            return [
                'allowed' => false,
                'message' => "Tier {$tier} limit: single transactions are capped at ₦".number_format($limits['single'], 2).'. Please upgrade your KYC to increase limits.',
            ];
        }

        // 2. Daily limit check
        $dailySpent = $this->getDailySpent($user);
        if (($dailySpent + $amount) > $limits['daily']) {
            $remaining = max(0, $limits['daily'] - $dailySpent);

            return [
                'allowed' => false,
                'message' => 'Daily limit exceeded. Your current Tier allows ₦'.number_format($limits['daily'], 2).' daily. You have already spent ₦'.number_format($dailySpent, 2).'. Remaining today: ₦'.number_format($remaining, 2).'.',
            ];
        }

        // 3. Monthly limit check
        $monthlySpent = $this->getMonthlySpent($user);
        if (($monthlySpent + $amount) > $limits['monthly']) {
            $remaining = max(0, $limits['monthly'] - $monthlySpent);

            return [
                'allowed' => false,
                'message' => "Monthly limit exceeded for Tier {$tier}. Total monthly allowed: ₦".number_format($limits['monthly'], 2).'. Remaining for this month: ₦'.number_format($remaining, 2).'.',
            ];
        }

        return ['allowed' => true];
    }

    /**
     * Get total spent today by the user.
     */
    public function getDailySpent(User $user): float
    {
        return (float) Transaction::where('user_email', $user->email)
            ->whereIn('status', ['success', 'pending'])
            ->whereIn('order_type', $this->getDebitTypes())
            ->where('created_at', '>=', \App\Services\Admin\RevenueService::lagosDayStartUtc())
            ->sum(DB::raw('CASE WHEN balance_before > balance_after THEN balance_before - balance_after ELSE 0 END'));
    }

    /**
     * Get total spent this month by the user.
     */
    public function getMonthlySpent(User $user): float
    {
        return (float) Transaction::where('user_email', $user->email)
            ->whereIn('status', ['success', 'pending'])
            ->whereIn('order_type', $this->getDebitTypes())
            ->where('created_at', '>=', \App\Services\Admin\RevenueService::lagosMonthStartUtc())
            ->sum(DB::raw('CASE WHEN balance_before > balance_after THEN balance_before - balance_after ELSE 0 END'));
    }

    /**
     * List of transaction types that represent user debits/expenses.
     */
    public function getDebitTypes(): array
    {
        return [
            'Airtime Purchase',
            'Data Purchase',
            'Cable TV Payment',
            'Electricity Payment',
            'Educational E-PIN',
            'NIN Verification',
            'BVN Verification',
            'Account KYC NIN',
            'Account KYC BVN',
            'Identity Verification',
            'Service Payment',
            'Wallet Debit',
            'Admin Deduction',
            'Agency Banking Withdrawal',
        ];
    }

    /**
     * Refresh user KYC tier based on their existing verification records.
     */
    public function refreshUserTier(User $user): int
    {
        $currentTier = (int) ($user->kyc_tier ?? 0);
        $newTier = 0;

        // Tier 1: Email verified
        if ($user->email_verified_at) {
            $newTier = 1;
        }

        // Tier 2: successful NIN or BVN verification (match VerificationResultService / controllers)
        if ($this->userHasSuccessfulNinOrBvn($user)) {
            $newTier = 2;
        }

        // Tier 3: Advanced verification (Manual check usually)
        // We only upgrade to tier 3 if specifically set, but we can auto-upgrade to Tier 2

        if ($newTier > $currentTier) {
            $user->kyc_tier = $newTier;
            $user->save();

            return $newTier;
        }

        return $currentTier;
    }

    /**
     * UI copy: current tier, limits, and what the user should do next to upgrade.
     *
     * @return array{
     *     kyc_enabled: bool,
     *     tier: int,
     *     label: string,
     *     daily_limit: float,
     *     single_limit: float,
     *     email_verified: bool,
     *     has_nin_or_bvn: bool,
     *     needs_email: bool,
     *     needs_identity: bool,
     *     nin_service_enabled: bool,
     *     bvn_service_enabled: bool
     * }
     */
    public function tierUpgradeSummary(User $user): array
    {
        $kycEnabled = $this->isKycEnabled();
        $tier = (int) ($user->kyc_tier ?? 0);
        $limits = $this->getTierLimits($tier);
        $emailVerified = (bool) $user->email_verified_at;
        $hasIdentity = $this->userHasSuccessfulNinOrBvn($user);

        return [
            'kyc_enabled' => $kycEnabled,
            'tier' => $tier,
            'label' => $limits['label'],
            'daily_limit' => $limits['daily'],
            'single_limit' => $limits['single'],
            'email_verified' => $emailVerified,
            'has_nin_or_bvn' => $hasIdentity,
            'needs_email' => $kycEnabled && ! $emailVerified,
            'needs_identity' => $kycEnabled && $tier < 2 && ! $hasIdentity,
            'nin_service_enabled' => SystemSetting::get('nin_service_enabled', 'true') === 'true',
            'bvn_service_enabled' => SystemSetting::get('bvn_service_enabled', 'true') === 'true',
        ];
    }

    private function userHasSuccessfulNinOrBvn(User $user): bool
    {
        // Only account-KYC records count (P1-23): verifying a stranger's
        // NIN/BVN as a paid service must not raise the buyer's tier.
        $ninTypes = ['kyc_tier_nin'];
        $bvnTypes = ['kyc_tier_bvn'];

        return VerificationResult::query()
            ->where('user_id', $user->id)
            ->whereIn('status', VerificationResult::SUCCESS_ALIASES)
            ->where(function ($q) use ($ninTypes, $bvnTypes) {
                $q->whereIn('service_type', $ninTypes)
                    ->orWhereIn('service_type', $bvnTypes);
            })
            ->exists();
    }
}
