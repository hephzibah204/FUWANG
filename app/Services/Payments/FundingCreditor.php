<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Services\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Idempotent wallet funding credit (Batch 11, P1-19, P2-06).
 *
 * "Already processed" means a completed wallet credit exists for
 * the reference, nothing less. A fundings row alone proves
 * nothing: manual funding requests and non-crediting paths write
 * those rows, and treating them as processed burned references
 * and stranded paid money. The same reference credits exactly
 * once across webhook, manual verify and scheduler reprocess;
 * the fundings history row is written once, after the credit,
 * and a declined credit throws so callers never mark success.
 */
class FundingCreditor
{
    public function alreadyCredited(string $reference): bool
    {
        $reference = trim($reference);
        if ($reference === '' || !Schema::hasTable('transactions')) {
            return false;
        }
        $tx = DB::table('transactions')->where('transaction_id', $reference)->first();
        return $tx
            && $tx->status === 'success'
            && round((float) $tx->balance_after - (float) $tx->balance_before, 2) > 0;
    }

    /**
     * @return array{credited: bool, already: bool}
     * @throws \RuntimeException when the wallet credit is declined
     *         or the reference belongs to a different credit.
     */
    public function creditOnce(
        User $user,
        float $netAmount,
        string $reference,
        string $label,
        string $fundingType = 'Card Funding',
        ?string $fullname = null
    ): array {
        $netAmount = round($netAmount, 2);
        if ($netAmount <= 0) {
            throw new \RuntimeException('Funding amount does not cover gateway charges.');
        }

        return DB::transaction(function () use ($user, $netAmount, $reference, $label, $fundingType, $fullname) {
            $credit = app(WalletService::class)->credit($user, $netAmount, $label, $reference);
            if (!$credit['ok']) {
                throw new \RuntimeException('Wallet credit was declined.');
            }
            $already = !empty($credit['duplicate']);

            if (Schema::hasTable('fundings')
                && !DB::table('fundings')->where('reference', $reference)->exists()) {
                try {
                    DB::table('fundings')->insert([
                        'email' => $user->email,
                        'amount' => $netAmount,
                        'reference' => $reference,
                        'description' => 'Funding Wallet',
                        'funding_type' => $fundingType,
                        'fullname' => $fullname ?? $user->fullname ?? $user->username ?? $user->email,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                } catch (QueryException $e) {
                    // Unique index on fundings.reference: a concurrent
                    // path wrote the history row first. The wallet
                    // credit above is the money; history is once.
                    if (!DB::table('fundings')->where('reference', $reference)->exists()) {
                        throw $e;
                    }
                }
            }

            if (!$already) {
                try {
                    app(\App\Services\Referrals\ReferralService::class)
                        ->handleFunding($user, $netAmount, $reference, $label);
                } catch (\Throwable $e) {
                    Log::warning('Referral funding handler failed', ['error' => $e->getMessage()]);
                }
            }

            return ['credited' => !$already, 'already' => $already];
        });
    }
}
