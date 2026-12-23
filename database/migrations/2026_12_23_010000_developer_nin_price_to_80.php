<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Developer NIN verification price: ₦100 -> ₦80 (Abiodun, 2026-12-23).
 * Only the old default value is moved; a deliberately customised global
 * price is left untouched. Per-developer custom pricing is not affected.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('system_settings')) {
            return;
        }

        DB::table('system_settings')
            ->where('key', 'developer_api_nin_price')
            ->whereIn('value', ['100', '100.0', '100.00'])
            ->update(['value' => '80', 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('system_settings')) {
            return;
        }

        DB::table('system_settings')
            ->where('key', 'developer_api_nin_price')
            ->where('value', '80')
            ->update(['value' => '100', 'updated_at' => now()]);
    }
};
