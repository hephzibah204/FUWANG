<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\Speedmap\SpeedmapCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SidebarVerificationHubTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function sidebar_verification_hub_shows_phone_and_all_21_services(): void
    {
        $user = User::create([
            'fullname' => 'Test User', 'username' => 'sidebartest',
            'email' => 'sidebar@fuwa.ng', 'password' => Hash::make('Password@123'),
            'number' => '08012345679', 'email_verified_at' => now(),
        ]);
        $res = $this->actingAs($user)->get('/dashboard');
        $res->assertOk();
        $res->assertSee('Verification Hub');
        $res->assertSee('Phone Verify');
        foreach (array_keys(SpeedmapCatalog::all()) as $slug) {
            $res->assertSee('/services/identity/' . $slug, false);
        }
        $this->assertCount(18, SpeedmapCatalog::all());
        $res->assertSee(route('services.tin_verify'), false);
        $res->assertSee(route('services.plate_number'), false);
        $res->assertSee(route('services.address_verify'), false);
    }
}
