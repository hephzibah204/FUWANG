<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('enrollment_agents', 'license_fee_amount')) {
            Schema::table('enrollment_agents', function (Blueprint $table) {
                $table->decimal('license_fee_amount', 12, 2)->nullable()->default(null)->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('enrollment_agents', 'license_fee_amount')) {
            Schema::table('enrollment_agents', function (Blueprint $table) {
                $table->decimal('license_fee_amount', 12, 2)->nullable()->default(null)->change();
            });
        }
    }
};
