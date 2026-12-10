<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 11, P2-06. Run individually on production ONLY after
 * the dedupe check returns no rows:
 *   SELECT transaction_id, COUNT(*) c FROM transactions WHERE transaction_id IS NOT NULL GROUP BY transaction_id HAVING c > 1;
 * Code works before and after this index exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('transactions')) {
            return;
        }
        if (!Schema::hasColumn('transactions', 'transaction_id')) {
            return;
        }
        foreach (Schema::getIndexes('transactions') as $index) {
            if (($index['name'] ?? null) === 'uniq_transactions_transaction_id') {
                return;
            }
            if (!empty($index['unique']) && ($index['columns'] ?? []) === ['transaction_id']) {
                return;
            }
        }
        Schema::table('transactions', function (Blueprint $table) {
            $table->unique('transaction_id', 'uniq_transactions_transaction_id');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('transactions')) {
            return;
        }
        foreach (Schema::getIndexes('transactions') as $index) {
            if (($index['name'] ?? null) === 'uniq_transactions_transaction_id') {
                Schema::table('transactions', function (Blueprint $table) {
                    $table->dropUnique('uniq_transactions_transaction_id');
                });
                return;
            }
        }
    }
};
