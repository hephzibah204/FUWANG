<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('idempotency_keys')) {
            Schema::create('idempotency_keys', function (Blueprint $table) {
                $table->id();
                $table->string('scope', 100);
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('key_hash', 64);
                $table->string('payload_hash', 64);
                $table->string('status', 20)->default('processing'); // processing|completed
                $table->string('reference', 191)->nullable();
                $table->json('response')->nullable();
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamps();
                $table->unique(['scope', 'user_id', 'key_hash'], 'idem_scope_user_key_unique');
            });
        }
        // Long provider references overflowed the 255-char column (P2-13).
        if (Schema::hasTable('vtu_transactions') && Schema::hasColumn('vtu_transactions', 'provider_reference')) {
            Schema::table('vtu_transactions', function (Blueprint $table) {
                $table->text('provider_reference')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
