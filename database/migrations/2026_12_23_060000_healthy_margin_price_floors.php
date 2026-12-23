<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Healthy-margin floors: raise stored prices below floor, keep higher custom values. */
return new class extends Migration {
    public function up(): void {
        if (!Schema::hasTable('system_settings')) return;
        $floors = [
            // Developer (cost: CAC 250, licence 200, voters 150)
            'developer_api_cac_price' => 400,
            'developer_api_drivers_license_price' => 350,
            'developer_api_voters_card_price' => 250,
            // Retail floors = catalogue defaults (all >=100% over list cost)
            'speedmap_price_nin_basic' => 150, 'speedmap_price_nin_advanced' => 200,
            'speedmap_price_share_code' => 200, 'speedmap_price_bvn' => 150,
            'speedmap_price_bvn_advanced' => 250, 'speedmap_price_phone' => 150,
            'speedmap_price_face' => 300, 'speedmap_price_liveness' => 300,
            'speedmap_price_bank_account' => 100, 'speedmap_price_business' => 500,
            'speedmap_price_passport' => 500, 'speedmap_price_drivers_licence' => 500,
            'speedmap_price_voters_card' => 400, 'speedmap_price_aml' => 400,
            'speedmap_price_fraud_signals' => 500, 'speedmap_price_transfer_check' => 100,
            'speedmap_price_document' => 500, 'speedmap_price_otp' => 50,
        ];
        foreach ($floors as $key => $floor) {
            $row = DB::table('system_settings')->where('key', $key)->first();
            if (!$row) {
                \App\Models\SystemSetting::set($key, (string) $floor, 'pricing');
            } elseif (is_numeric($row->value) && (float) $row->value < $floor) {
                DB::table('system_settings')->where('key', $key)->update(['value' => (string) $floor]);
            }
        }
        if (class_exists(\App\Models\SystemSetting::class) && method_exists(\App\Models\SystemSetting::class, 'clearLocalCache')) {
            \App\Models\SystemSetting::clearLocalCache();
        }
    }
    public function down(): void {}
};
