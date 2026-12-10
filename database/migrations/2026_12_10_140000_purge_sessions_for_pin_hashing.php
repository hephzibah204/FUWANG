<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * D3: PINs were copied into session payloads. Purge all sessions so
     * every user signs in fresh and no session retains a plaintext PIN.
     */
    public function up(): void
    {
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->delete();
        }
    }

    public function down(): void
    {
        // Sessions cannot be restored.
    }
};
