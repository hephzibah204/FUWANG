<?php

namespace App\Services\Admin;

use App\Models\AgentLicenseTransaction;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The one revenue definition for every admin surface (P1-41).
 *
 * Revenue = money customers actually paid for services, from ledger rows:
 *  - Wallet service sales: successful wallet DEBITS only
 *    (balance_before > balance_after). Credits never count, so funding,
 *    refunds received and commission credits are not revenue.
 *  - Successful refund credits are SUBTRACTED, so a refunded purchase
 *    stops being revenue.
 *  - Agent licence sales come only from agent_license_transactions
 *    (paid-like statuses). The wallet debit a licence payment also
 *    leaves is excluded by exact order type, never by a broad
 *    "%License%" match, so driver licence sales still count.
 *  - Commission rows are excluded both ways: commission is a cost of
 *    sale paid out, not revenue, and its clawback is not a sale.
 *
 * Period boundaries are Africa/Lagos, converted to UTC ranges for the
 * stored timestamps (P2-36).
 */
class RevenueService
{
    public const STATUSES = ['success', 'successful', 'completed', 'approved', 'paid'];

    /** Exact wallet order types that duplicate agent_license_transactions. */
    private const LICENCE_ORDER_TYPES = [
        'agent_license', 'agent licence', 'agent license',
        'agent accreditation', 'license payment', 'licence payment',
    ];

    public static function lagosDayStartUtc(?Carbon $now = null): Carbon
    {
        return ($now ?? Carbon::now())->copy()->setTimezone('Africa/Lagos')
            ->startOfDay()->setTimezone('UTC');
    }

    public static function lagosMonthStartUtc(?Carbon $now = null): Carbon
    {
        return ($now ?? Carbon::now())->copy()->setTimezone('Africa/Lagos')
            ->startOfMonth()->setTimezone('UTC');
    }

    private function isLicenceOrderType(string $orderType): bool
    {
        $t = strtolower(trim($orderType));
        return in_array($t, self::LICENCE_ORDER_TYPES, true)
            || str_contains($t, 'agent license')
            || str_contains($t, 'agent licence')
            || str_contains($t, 'accreditation');
    }

    /** Wallet service revenue (debits minus refunds) since $fromUtc. */
    public function walletRevenue(?Carbon $fromUtc = null): float
    {
        if (!Schema::hasTable('transactions')) {
            return 0.0;
        }
        $rows = Transaction::whereIn(DB::raw('LOWER(status)'), self::STATUSES)
            ->when($fromUtc, fn ($q) => $q->where('created_at', '>=', $fromUtc))
            ->selectRaw("order_type, SUM(CASE WHEN balance_before > balance_after THEN balance_before - balance_after ELSE 0 END) as debits, SUM(CASE WHEN balance_after > balance_before THEN balance_after - balance_before ELSE 0 END) as credits")
            ->groupBy('order_type')
            ->get();

        $total = 0.0;
        foreach ($rows as $row) {
            $type = strtolower((string) $row->order_type);
            if ($this->isLicenceOrderType($type)) {
                continue;
            }
            if (str_contains($type, 'commission')) {
                continue;
            }
            if (str_contains($type, 'refund')) {
                // Refund credits subtract: a refunded purchase is not revenue.
                $total -= (float) $row->credits;
                continue;
            }
            if (str_contains($type, 'funding') || str_contains($type, 'credit')
                || str_contains($type, 'deposit') || str_contains($type, 'top up')
                || str_contains($type, 'topup')) {
                continue;
            }
            // Only real debits count; credits under a service name are
            // not sales.
            $total += (float) $row->debits;
        }
        return round($total, 2);
    }

    /** Per-order-type wallet revenue, same rules, for breakdowns. */
    public function walletRevenueByService(?Carbon $fromUtc = null): array
    {
        if (!Schema::hasTable('transactions')) {
            return [];
        }
        $rows = Transaction::whereIn(DB::raw('LOWER(status)'), self::STATUSES)
            ->when($fromUtc, fn ($q) => $q->where('created_at', '>=', $fromUtc))
            ->selectRaw("order_type, SUM(CASE WHEN balance_before > balance_after THEN balance_before - balance_after ELSE 0 END) as debits, SUM(CASE WHEN balance_after > balance_before THEN balance_after - balance_before ELSE 0 END) as credits")
            ->groupBy('order_type')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $type = (string) $row->order_type;
            $lower = strtolower($type);
            if ($this->isLicenceOrderType($lower) || str_contains($lower, 'commission')
                || str_contains($lower, 'funding') || str_contains($lower, 'credit')
                || str_contains($lower, 'deposit')) {
                continue;
            }
            $value = str_contains($lower, 'refund') ? -(float) $row->credits : (float) $row->debits;
            if ($value != 0.0) {
                $out[$type] = round(($out[$type] ?? 0.0) + $value, 2);
            }
        }
        arsort($out);
        return $out;
    }

    public function licenceRevenue(?Carbon $fromUtc = null): float
    {
        if (!Schema::hasTable('agent_license_transactions')) {
            return 0.0;
        }
        return round((float) AgentLicenseTransaction::whereIn(DB::raw('LOWER(status)'), self::STATUSES)
            ->when($fromUtc, fn ($q) => $q->where('created_at', '>=', $fromUtc))
            ->sum('amount'), 2);
    }

    public function total(?Carbon $fromUtc = null): float
    {
        return round($this->walletRevenue($fromUtc) + $this->licenceRevenue($fromUtc), 2);
    }

    public function today(): float
    {
        return $this->total(self::lagosDayStartUtc());
    }
}
