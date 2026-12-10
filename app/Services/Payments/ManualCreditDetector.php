<?php

namespace App\Services\Payments;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Detects whether this exact payment was already credited
 * (Batch 11, P1-18).
 *
 * Exact reference and exact amount on a completed wallet credit
 * only. The previous fuzzy match (any manual credit within 72
 * hours at 95% to 105% plus NGN 65, manual funding REQUEST rows
 * included) swallowed genuine transfers: a customer funded
 * manually for one issue, transferred again for another, and
 * the webhook was marked succeeded without crediting, never to
 * be retried. Amount similarity proves nothing. An admin who
 * settles a stranded payment by hand links it explicitly with
 * payments:mark-manually-credited.
 */
class ManualCreditDetector
{
    public function findExistingManualCredit(User $user, float $amount, ?CarbonInterface $paidAt = null, ?string $reference = null): ?object
    {
        $reference = trim((string) $reference);
        if ($reference === '' || !Schema::hasTable('transactions')) {
            return null;
        }

        $tx = DB::table('transactions')
            ->where('transaction_id', $reference)
            ->where('user_email', $user->email)
            ->where('status', 'success')
            ->first();
        if (!$tx) {
            return null;
        }

        $credited = round((float) $tx->balance_after - (float) $tx->balance_before, 2);
        if ($credited <= 0 || abs($credited - round($amount, 2)) > 0.01) {
            return null;
        }

        return (object) [
            'type' => 'transaction_exact_ref',
            'reference' => $tx->transaction_id,
            'amount' => $credited,
            'created_at' => $tx->created_at,
        ];
    }
}
