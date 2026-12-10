<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 11, P2-08. Run individually on production ONLY after
 * the dedupe check returns no rows:
 *   SELECT gateway, account_number, COUNT(*) c FROM virtual_accounts WHERE account_number IS NOT NULL GROUP BY gateway, account_number HAVING c > 1;
 * Code works before and after this index exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('virtual_accounts')) {
            return;
        }
        if (!Schema::hasColumn('virtual_accounts', 'gateway')) {
            return;
        }
        if (!Schema::hasColumn('virtual_accounts', 'account_number')) {
            return;
        }
        foreach (Schema::getIndexes('virtual_accounts') as $index) {
            if (($index['name'] ?? null) === 'uniq_va_gateway_account') {
                return;
            }
            if (!empty($index['unique']) && ($index['columns'] ?? []) === ['gateway', 'account_number']) {
                return;
            }
        }
        Schema::table('virtual_accounts', function (Blueprint $table) {
            $table->unique(['gateway', 'account_number'], 'uniq_va_gateway_account');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('virtual_accounts')) {
            return;
        }
        foreach (Schema::getIndexes('virtual_accounts') as $index) {
            if (($index['name'] ?? null) === 'uniq_va_gateway_account') {
                Schema::table('virtual_accounts', function (Blueprint $table) {
                    $table->dropUnique('uniq_va_gateway_account');
                });
                return;
            }
        }
    }
};
