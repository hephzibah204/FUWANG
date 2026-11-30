<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Production drift repair (2026-11-30).
 *
 * The repo's create migration defines enrollment_agents.machine_imei as
 * nullable (a machine has not been mandatory at registration since the
 * owner's 2026-11-27 ruling), but the production table was created
 * outside the repo migrations with the column NOT NULL. Every enrollment
 * submission without an IMEI then failed with SQLSTATE 1048
 * "Column 'machine_imei' cannot be null" and the agent saw a 500.
 *
 * This migration only aligns the column with the intended schema. It is
 * a no-op when the column is already nullable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('enrollment_agents') || ! Schema::hasColumn('enrollment_agents', 'machine_imei')) {
            return;
        }

        if (DB::connection()->getDriverName() === 'mysql') {
            $column = DB::selectOne(
                "SELECT IS_NULLABLE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = 'enrollment_agents'
                   AND COLUMN_NAME = 'machine_imei'"
            );

            if ($column && $column->IS_NULLABLE === 'YES') {
                return;
            }
        }

        Schema::table('enrollment_agents', function (Blueprint $table) {
            $table->string('machine_imei')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Intentionally not reversible: restoring NOT NULL could fail on
        // rows that legitimately have no IMEI and would reintroduce the bug.
    }
};
