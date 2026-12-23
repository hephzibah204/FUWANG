<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('custom_apis')) {
            return;
        }
        DB::table('custom_apis')
            ->where(function ($q) {
                $q->whereIn('provider_identifier', ['vuvaa', 'ninauth', 'robosttech', 'robost', 'verifyme', 'prembly', 'qoreid'])
                    ->orWhere('endpoint', 'like', '%vuvaa%')
                    ->orWhere('endpoint', 'like', '%ninauth%')
                    ->orWhere('endpoint', 'like', '%robosttech%')
                    ->orWhere('endpoint', 'like', '%verifyme.ng%')
                    ->orWhere('endpoint', 'like', '%prembly%')
                    ->orWhere('endpoint', 'like', '%qoreid%');
            })
            ->update(['status' => false]);
    }

    public function down(): void
    {
        // Retired providers stay off; no rollback re-enables them.
    }
};
