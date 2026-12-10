<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 11, P2-06. Run individually on production ONLY after
 * the dedupe check returns no rows:
 *   SELECT provider, provider_event_id, COUNT(*) c FROM payment_webhook_events WHERE provider_event_id IS NOT NULL GROUP BY provider, provider_event_id HAVING c > 1;
 * Code works before and after this index exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('payment_webhook_events')) {
            return;
        }
        if (!Schema::hasColumn('payment_webhook_events', 'provider')) {
            return;
        }
        if (!Schema::hasColumn('payment_webhook_events', 'provider_event_id')) {
            return;
        }
        foreach (Schema::getIndexes('payment_webhook_events') as $index) {
            if (($index['name'] ?? null) === 'uniq_pwe_provider_event') {
                return;
            }
            if (!empty($index['unique']) && ($index['columns'] ?? []) === ['provider', 'provider_event_id']) {
                return;
            }
        }
        Schema::table('payment_webhook_events', function (Blueprint $table) {
            $table->unique(['provider', 'provider_event_id'], 'uniq_pwe_provider_event');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('payment_webhook_events')) {
            return;
        }
        foreach (Schema::getIndexes('payment_webhook_events') as $index) {
            if (($index['name'] ?? null) === 'uniq_pwe_provider_event') {
                Schema::table('payment_webhook_events', function (Blueprint $table) {
                    $table->dropUnique('uniq_pwe_provider_event');
                });
                return;
            }
        }
    }
};
