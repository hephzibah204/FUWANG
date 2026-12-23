<?php

namespace Tests\Feature;

use App\Models\EnrollmentAgent;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UniqueAgentCodesTest extends TestCase
{
    use RefreshDatabase;

    private function makeAgent(array $attrs = []): EnrollmentAgent
    {
        return EnrollmentAgent::create(array_merge([
            'user_id' => User::factory()->create()->id,
            'full_name' => 'Test Agent',
            'phone_number' => '080' . random_int(10000000, 99999999),
            'state' => 'Lagos',
            'residential_address' => '1 Test Street',
            'office_address' => '2 Test Street',
            'status' => 'pending',
            'bvn' => '22334455667',
            'nin' => '11223344556',
        ], $attrs));
    }

    public function test_new_agent_gets_stored_unique_code_on_registration(): void
    {
        $a = $this->makeAgent();
        $b = $this->makeAgent();

        $this->assertSame('AG-' . str_pad((string) $a->id, 5, '0', STR_PAD_LEFT), $a->fresh()->company_agent_code);
        $this->assertNotSame($a->fresh()->company_agent_code, $b->fresh()->company_agent_code);
        $this->assertSame(0, EnrollmentAgent::whereNull('company_agent_code')->count());
    }

    public function test_roster_code_preserved_and_collision_avoided(): void
    {
        $roster = $this->makeAgent(['company_agent_code' => 'AG-00002']);
        $this->assertSame('AG-00002', $roster->fresh()->company_agent_code);

        // Next agent's natural code AG-00002 is taken by the roster row.
        $next = $this->makeAgent();
        $this->assertSame(2, $next->id);
        $this->assertSame('AG-00002-2', $next->fresh()->company_agent_code);
    }

    public function test_backfill_migration_fills_all_nulls_and_zero_remain(): void
    {
        $roster = $this->makeAgent(['company_agent_code' => 'KAD-001']);
        // Simulate legacy rows registered before codes existed.
        foreach (range(1, 3) as $i) {
            DB::table('enrollment_agents')->insert([
                'user_id' => User::factory()->create()->id,
                'full_name' => 'Legacy ' . $i,
                'phone_number' => '0800000000' . $i,
                'company_agent_code' => null,
                'bvn' => '22334455667',
                'residential_address' => '1 Legacy Street',
                'office_address' => '2 Legacy Street',
                'nin' => '11223344556',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $this->assertSame(3, EnrollmentAgent::whereNull('company_agent_code')->count());

        $migration = require database_path('migrations/2026_12_23_070000_unique_agent_codes.php');
        $migration->up();

        $this->assertSame(0, EnrollmentAgent::whereNull('company_agent_code')->count());
        $this->assertSame('KAD-001', $roster->fresh()->company_agent_code);
        $codes = EnrollmentAgent::pluck('company_agent_code');
        $this->assertSame($codes->count(), $codes->unique()->count());
    }

    public function test_unique_index_rejects_duplicate_code(): void
    {
        $this->makeAgent(['company_agent_code' => 'DUP-001']);

        $this->expectException(QueryException::class);
        DB::table('enrollment_agents')->insert([
            'user_id' => User::factory()->create()->id,
            'full_name' => 'Copy',
            'phone_number' => '08011111111',
            'company_agent_code' => 'DUP-001',
            'bvn' => '22334455667',
            'residential_address' => '1 Copy Street',
            'office_address' => '2 Copy Street',
            'nin' => '11223344556',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_dashboard_shows_agent_code(): void
    {
        $user = User::factory()->create();
        $agent = $this->makeAgent(['user_id' => $user->id, 'status' => 'approved']);

        $this->actingAs($user)->get(route('agent.dashboard'))
            ->assertOk()
            ->assertSee('Agent Code:')
            ->assertSee($agent->fresh()->company_agent_code);
    }
}
