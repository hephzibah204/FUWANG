<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NINAuth base URL defaults to the official developers host.
 * Backfill the provider row endpoint where it is still empty.
 * No credentials are seeded; the secret stays admin-entered only
 * and the row status is left untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_apis')) {
            return;
        }

        DB::table('custom_apis')
            ->where('provider_identifier', 'ninauth')
            ->where(function ($query) {
                $query->whereNull('endpoint')->orWhere('endpoint', '');
            })
            ->update([
                'endpoint' => 'https://app.ninauth.nimc.gov.ng',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        // Default host backfill is harmless to keep.
    }
};
