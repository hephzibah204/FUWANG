<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Owner ruling 2026-12-08: enrollment agents must henceforth provide
 * pictures of their shop or office and bank account details for
 * commission payments, alongside the Utility Bill, Passport Picture
 * and BVN number. The CAC certificate stays optional.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('enrollment_agents')) {
            return;
        }

        Schema::table('enrollment_agents', function (Blueprint $table) {
            if (!Schema::hasColumn('enrollment_agents', 'shop_picture_paths')) {
                $table->json('shop_picture_paths')->nullable();
            }
            if (!Schema::hasColumn('enrollment_agents', 'bank_name')) {
                $table->string('bank_name')->nullable();
            }
            if (!Schema::hasColumn('enrollment_agents', 'bank_account_number')) {
                $table->string('bank_account_number', 20)->nullable();
            }
            if (!Schema::hasColumn('enrollment_agents', 'bank_account_name')) {
                $table->string('bank_account_name')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('enrollment_agents')) {
            return;
        }

        Schema::table('enrollment_agents', function (Blueprint $table) {
            foreach (['shop_picture_paths', 'bank_name', 'bank_account_number', 'bank_account_name'] as $column) {
                if (Schema::hasColumn('enrollment_agents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
