<?php
namespace App\Services\Speedmap;
use App\Models\SystemSetting;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
/** Speedmap has no balance endpoint (OpenAPI checked 2026-12-22: only
 * billing.amount_kobo per check + 402 insufficient_balance). Monitor =
 * admin-set opening balance minus tracked spend on successful Speedmap
 * records since it was set. Spend uses stored billing amount when
 * present, else catalogue list cost. Estimated, labelled as such. */
class SpeedmapWalletMonitor
{
    public static function summary(): array
    {
        $opening = SystemSetting::get('speedmap_wallet_opening_balance');
        $setAt = SystemSetting::get('speedmap_wallet_opening_set_at');
        $threshold = (float) (SystemSetting::get('speedmap_wallet_low_threshold') ?: 5000);
        $configured = SpeedmapClient::resolveConfig()['api_key'] !== '';
        if (!is_numeric($opening)) {
            return ['name'=>'Speedmap','configured'=>$configured,'balance'=>null,
                'formatted'=>'Set opening balance','status'=>'not_configured',
                'status_label'=>'Opening balance not set','badge_class'=>'bg-secondary',
                'message'=>'No balance endpoint: set the funded amount and spend is tracked from billing.','spend'=>0.0,'threshold'=>$threshold];
        }
        // Ledger rows are exact billed spend (not-found included) from
        // the day the ledger shipped; successful records before that
        // are estimated. Provider name is stored 'Speedmap' on the
        // main NIN/BVN paths and 'speedmap' on catalogue paths, so
        // match case-insensitively, never exact-case.
        $spend = 0.0; $count = 0; $ledgerFrom = null;
        if (Schema::hasTable('speedmap_spend_ledger')) {
            $lq = DB::table('speedmap_spend_ledger');
            if ($setAt) $lq->where('created_at','>=',$setAt);
            $spend += ((float)$lq->sum('amount_kobo'))/100;
            $count += (int)$lq->count();
            $ledgerFrom = DB::table('speedmap_spend_ledger')->min('created_at');
        }
        $q = VerificationResult::query()
            ->whereRaw('LOWER(provider_name) = ?', ['speedmap'])
            ->where('status','successful');
        if ($setAt) $q->where('created_at','>=',$setAt);
        if ($ledgerFrom) $q->where('created_at','<',$ledgerFrom);
        foreach ($q->get(['response_data','service_type']) as $r) {
            $d = is_array($r->response_data) ? $r->response_data : [];
            $kobo = $d['_billing_amount_kobo'] ?? ($d['billing']['amount_kobo'] ?? null);
            if (is_numeric($kobo) && (float)$kobo > 0) { $spend += ((float)$kobo)/100; }
            else {
                $slug = $d['_service'] ?? null;
                // Negotiated NIN cost is ₦50, BVN core ₦65 list.
                $spend += $slug && SpeedmapCatalog::get($slug) ? (float)SpeedmapCatalog::get($slug)['cost']
                    : match ((string)$r->service_type) {
                        'nin_verification' => 50.0,
                        'bvn_verification' => 65.0,
                        default => 100.0,
                    };
            }
            $count++;
        }
        $balance = (float)$opening - $spend;
        $low = $balance < $threshold;
        return ['name'=>'Speedmap','configured'=>$configured,'balance'=>$balance,
            'formatted'=>'NGN '.number_format($balance,2).' (est.)',
            'status'=>$low?'low':'ok',
            'status_label'=>$low?'Low Balance (< ₦'.number_format($threshold).')':'Operational',
            'badge_class'=>$low?'bg-warning':'bg-success',
            'message'=>'Opening ₦'.number_format((float)$opening,2).' minus ₦'.number_format($spend,2)." spend on {$count} checks. Estimated, no balance endpoint.",
            'spend'=>$spend,'threshold'=>$threshold];
    }
    public static function setOpening(float $amount, ?float $threshold = null): void
    {
        SystemSetting::set('speedmap_wallet_opening_balance', (string)$amount, 'integrations');
        SystemSetting::set('speedmap_wallet_opening_set_at', now()->toDateTimeString(), 'integrations');
        if ($threshold !== null && $threshold > 0) SystemSetting::set('speedmap_wallet_low_threshold', (string)$threshold, 'integrations');
    }
}
