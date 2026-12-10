<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('login_attempts') || Schema::hasColumn('login_attempts', 'email')) {
            return;
        }

        Schema::table('login_attempts', function (Blueprint $table) {
            $table->string('email')->nullable()->after('ip_address');
        });

        Schema::table('login_attempts', function (Blueprint $table) {
            $table->dropUnique(['ip_address']);
            $table->unique(['ip_address', 'email']);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('login_attempts') || ! Schema::hasColumn('login_attempts', 'email')) {
            return;
        }

        Schema::table('login_attempts', function (Blueprint $table) {
            $table->dropUnique(['ip_address', 'email']);
            $table->dropColumn('email');
        });
    }
};
