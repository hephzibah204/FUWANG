<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 11, P2-06. Run individually on production ONLY after
 * the dedupe check returns no rows:
 *   SELECT reference, COUNT(*) c FROM fundings WHERE reference IS NOT NULL GROUP BY reference HAVING c > 1;
 * Code works before and after this index exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('fundings')) {
            return;
        }
        if (!Schema::hasColumn('fundings', 'reference')) {
            return;
        }
        foreach (Schema::getIndexes('fundings') as $index) {
            if (($index['name'] ?? null) === 'uniq_fundings_reference') {
                return;
            }
            if (!empty($index['unique']) && ($index['columns'] ?? []) === ['reference']) {
                return;
            }
        }
        Schema::table('fundings', function (Blueprint $table) {
            $table->unique('reference', 'uniq_fundings_reference');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('fundings')) {
            return;
        }
        foreach (Schema::getIndexes('fundings') as $index) {
            if (($index['name'] ?? null) === 'uniq_fundings_reference') {
                Schema::table('fundings', function (Blueprint $table) {
                    $table->dropUnique('uniq_fundings_reference');
                });
                return;
            }
        }
    }
};
