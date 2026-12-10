<?php

namespace App\Services\Payments;

use App\Models\BankDetail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The single place that decides how much of a gateway payment
 * reaches the wallet (Batch 11, P2-09, decision D8).
 *
 * Gateway charges are borne by the customer on every gateway:
 * the wallet is credited the net that remains after the charge,
 * never the gross. The gateway payload's own fee or settlement
 * figure is authoritative; a formula is only a fallback for
 * payloads that report neither. Webhook, manual verify and
 * scheduler reconciliation all resolve through here so the same
 * payment credits the same amount on every path.
 */
class FundingNetAmountResolver
{
    /**
     * @return array{gross: float, fee: float, net: float, source: string}
     */
    public function resolve(string $gateway, array $data, ?User $user = null): array
    {
        return match (strtolower($gateway)) {
            'paystack' => $this->paystack($data),
            'flutterwave' => $this->flutterwave($data),
            'monnify' => $this->monnify($data),
            'payvessel' => $this->payvessel($data, $user),
            'paymentpoint', 'palmpay' => $this->paymentpoint($data),
            default => $this->result((float) ($data['amount'] ?? 0), 0.0, 'unrecognised gateway, amount as reported'),
        };
    }

    /** Paystack reports amount and fees in kobo. */
    public function paystack(array $data): array
    {
        $gross = round(((int) ($data['amount'] ?? 0)) / 100, 2);
        if (isset($data['fees'])) {
            $fee = round(((int) $data['fees']) / 100, 2);
            return $this->result($gross, $fee, 'gateway reported fee');
        }
        // 1.5% + NGN 100 flat at or above NGN 2,500, capped NGN 2,000.
        $fee = min(round($gross * 0.015, 2) + ($gross >= 2500 ? 100.00 : 0.00), 2000.00);
        return $this->result($gross, $fee, 'formula fallback, no fee in payload');
    }

    /** Flutterwave verify data: amount, charged_amount, app_fee, amount_settled. */
    public function flutterwave(array $data): array
    {
        $gross = round((float) ($data['amount'] ?? 0), 2);
        if (isset($data['amount_settled']) && (float) $data['amount_settled'] > 0) {
            $net = round((float) $data['amount_settled'], 2);
            return [
                'gross' => $gross,
                'fee' => round(max(0.0, $gross - $net), 2),
                'net' => $net,
                'source' => 'gateway reported settlement',
            ];
        }
        if (isset($data['app_fee'])) {
            return $this->result($gross, round((float) $data['app_fee'], 2), 'gateway reported fee');
        }
        if (isset($data['charged_amount']) && (float) $data['charged_amount'] > $gross) {
            // Customer paid the charge on top; the funded amount is
            // the amount itself, the excess was the gateway charge.
            return [
                'gross' => round((float) $data['charged_amount'], 2),
                'fee' => round((float) $data['charged_amount'] - $gross, 2),
                'net' => $gross,
                'source' => 'charge paid on top of funded amount',
            ];
        }
        // Nigerian card pricing fallback: 1.4%, capped NGN 2,000.
        $fee = min(round($gross * 0.014, 2), 2000.00);
        return $this->result($gross, $fee, 'formula fallback, no fee in payload');
    }

    /** Monnify: settlementAmount is already net of their charge. */
    public function monnify(array $data): array
    {
        $gross = round((float) ($data['amountPaid'] ?? $data['amount'] ?? 0), 2);
        if (isset($data['settlementAmount']) && (float) $data['settlementAmount'] > 0) {
            $net = round((float) $data['settlementAmount'], 2);
            return [
                'gross' => $gross > 0 ? $gross : $net,
                'fee' => round(max(0.0, $gross - $net), 2),
                'net' => $net,
                'source' => 'gateway reported settlement',
            ];
        }
        foreach (['transactionFee', 'fee', 'charge'] as $key) {
            if (isset($data[$key])) {
                return $this->result($gross, round((float) $data[$key], 2), 'gateway reported fee');
            }
        }
        return $this->result($gross, 0.0, 'no fee or settlement reported');
    }

    /**
     * PayVessel settlement_amount is net of their charge; the
     * configured PSB deduction (admin charges table) is then
     * applied exactly as the webhook path always has. A deposit
     * smaller than the deduction credits in full rather than
     * refusing identified money.
     */
    public function payvessel(array $data, ?User $user = null): array
    {
        $settlement = round((float) (
            $data['order']['settlement_amount']
            ?? $data['settlement_amount']
            ?? $data['transaction']['amount']
            ?? $data['order']['amount']
            ?? $data['amount']
            ?? 0
        ), 2);

        $deduction = 50.0;
        if (Schema::hasTable('charges')) {
            $val = DB::table('charges')->where('id', 1)->value('psb_amount');
            if ($val !== null) {
                $deduction = (float) $val;
            }
        } elseif ($user && Schema::hasTable('bank_details')) {
            $detail = BankDetail::where('email', $user->email)->first();
            if ($detail && $detail->psb_amount !== null && (float) $detail->psb_amount > 0) {
                $deduction = (float) $detail->psb_amount;
            }
        }

        if ($settlement - $deduction <= 0) {
            return [
                'gross' => $settlement,
                'fee' => 0.0,
                'net' => $settlement,
                'source' => 'settlement below configured deduction, credited in full',
            ];
        }

        return $this->result($settlement, round($deduction, 2), 'settlement less configured deduction');
    }

    /** PaymentPoint/PalmPay: settlement less the standing 1% deduction. */
    public function paymentpoint(array $data): array
    {
        $settlement = round((float) (
            $data['settlement_amount']
            ?? $data['data']['settlement_amount']
            ?? $data['amount']
            ?? $data['data']['amount']
            ?? 0
        ), 2);
        $deduction = round($settlement * 0.01, 2);
        if ($settlement - $deduction <= 0) {
            return [
                'gross' => $settlement,
                'fee' => 0.0,
                'net' => $settlement,
                'source' => 'settlement below deduction, credited in full',
            ];
        }
        return $this->result($settlement, $deduction, 'settlement less 1% deduction');
    }

    private function result(float $gross, float $fee, string $source): array
    {
        $gross = round($gross, 2);
        $fee = round(max(0.0, $fee), 2);
        return [
            'gross' => $gross,
            'fee' => $fee,
            'net' => round($gross - $fee, 2),
            'source' => $source,
        ];
    }
}
