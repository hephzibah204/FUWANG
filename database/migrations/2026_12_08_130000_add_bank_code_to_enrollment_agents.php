<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner ruling 2026-12-08: agent bank details are verified against
 * the bank's own records before they are saved, which needs the
 * bank code alongside the bank name.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('enrollment_agents')) {
            return;
        }

        if (!Schema::hasColumn('enrollment_agents', 'bank_code')) {
            Schema::table('enrollment_agents', function (Blueprint $table) {
                $table->string('bank_code', 20)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('enrollment_agents') && Schema::hasColumn('enrollment_agents', 'bank_code')) {
            Schema::table('enrollment_agents', function (Blueprint $table) {
                $table->dropColumn('bank_code');
            });
        }
    }
};
