<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pre_approved_agents') && !Schema::hasColumn('pre_approved_agents', 'nin')) {
            Schema::table('pre_approved_agents', function (Blueprint $table) {
                $table->string('nin', 11)->nullable()->index()->after('phone_number');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pre_approved_agents') && Schema::hasColumn('pre_approved_agents', 'nin')) {
            Schema::table('pre_approved_agents', function (Blueprint $table) {
                $table->dropColumn('nin');
            });
        }
    }
};
