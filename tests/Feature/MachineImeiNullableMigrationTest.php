<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MachineImeiNullableMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_makes_a_not_null_machine_imei_column_nullable(): void
    {
        // Recreate the drifted production shape: machine_imei NOT NULL.
        Schema::drop('enrollment_agents');
        Schema::create('enrollment_agents', function ($table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('machine_imei');
            $table->timestamps();
        });

        // Before the repair, an enrollment without an IMEI is rejected,
        // exactly like production (SQLSTATE 1048).
        $rejected = false;
        try {
            DB::table('enrollment_agents')->insert(['user_id' => 1]);
        } catch (QueryException $e) {
            $rejected = true;
        }
        $this->assertTrue($rejected, 'Insert without IMEI should fail while the column is NOT NULL');

        $migration = require database_path('migrations/2026_11_30_120000_make_machine_imei_nullable_on_enrollment_agents.php');
        $migration->up();

        DB::table('enrollment_agents')->insert(['user_id' => 1]);
        $this->assertSame(1, DB::table('enrollment_agents')->count());
        $this->assertNull(DB::table('enrollment_agents')->first()->machine_imei);

        // Running it again (already nullable) must be a safe no-op.
        $migration->up();
        $this->assertSame(1, DB::table('enrollment_agents')->count());
    }
}
