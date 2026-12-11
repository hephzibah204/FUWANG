<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 6 (2026-12-10) started hashing transaction PINs, but the
 * users.transaction_pin column was still varchar(4) from the
 * original schema. A bcrypt hash is 60 characters, so on MySQL in
 * strict mode every registration insert (and every legacy PIN
 * rehash on use) failed with "Data too long for column
 * 'transaction_pin'", surfacing to the customer as a generic 500.
 * SQLite ignores varchar lengths, which is why tests never caught
 * it. Widen the column to hold a hash.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'transaction_pin')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('transaction_pin', 255)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Deliberately no shrink back to varchar(4): that would
        // truncate stored PIN hashes and lock customers out.
    }
};
