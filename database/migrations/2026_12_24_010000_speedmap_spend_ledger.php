<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
/** Every billed Speedmap call (success, not-found and failed alike:
 * the wallet is charged for not-found too) leaves a ledger row from
 * billing.amount_kobo, so the estimated-balance monitor reduces by
 * real spend instead of guessing from successful records only. */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('speedmap_spend_ledger')) {
            Schema::create('speedmap_spend_ledger', function (Blueprint $t) {
                $t->id();
                $t->string('endpoint', 120);
                $t->string('status', 40)->nullable();
                $t->unsignedBigInteger('amount_kobo')->default(0);
                $t->timestamps();
                $t->index('created_at');
            });
        }
    }
    public function down(): void { Schema::dropIfExists('speedmap_spend_ledger'); }
};
