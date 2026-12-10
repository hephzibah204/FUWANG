<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\EnrollmentAgent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class Batch6PinAndKycMediaTest extends TestCase
{
    use RefreshDatabase;

    private string $kycPath = 'agent_kyc/batch6-test-doc.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        $dir = storage_path('app/public/agent_kyc');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents(storage_path('app/public/'.$this->kycPath), 'fake-image-bytes');
    }

    protected function tearDown(): void
    {
        @unlink(storage_path('app/public/'.$this->kycPath));
        parent::tearDown();
    }

    #[Test]
    public function plaintext_pin_verifies_once_and_migrates_to_hash(): void
    {
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['transaction_pin' => '1234']);
        $user->refresh();

        $this->assertFalse($user->verifyTransactionPin('9999'));
        $this->assertSame('1234', DB::table('users')->where('id', $user->id)->value('transaction_pin'));

        $this->assertTrue($user->verifyTransactionPin('1234'));
        $stored = DB::table('users')->where('id', $user->id)->value('transaction_pin');
        $this->assertTrue(Hash::isHashed($stored));
        $this->assertTrue(Hash::check('1234', $stored));

        $user->refresh();
        $this->assertTrue($user->verifyTransactionPin('1234'));
        $this->assertFalse($user->verifyTransactionPin('0000'));
    }

    #[Test]
    public function new_pin_is_stored_hashed_and_hidden(): void
    {
        $user = User::factory()->create(['transaction_pin' => '4321']);
        $stored = DB::table('users')->where('id', $user->id)->value('transaction_pin');
        $this->assertTrue(Hash::isHashed($stored));
        $this->assertArrayNotHasKey('transaction_pin', $user->toArray());
    }

    #[Test]
    public function kyc_media_guest_and_other_user_denied_owner_and_admin_allowed(): void
    {
        $owner = User::factory()->create();
        EnrollmentAgent::create([
            'user_id' => $owner->id,
            'full_name' => 'Owner',
            'phone_number' => '08030000000',
            'utility_bill_path' => $this->kycPath,
            'status' => 'pending',
            'residential_address' => 'No 1 Test Street',
            'office_address' => 'No 1 Test Street',
            'bvn' => '22334455667',
            'nin' => '11223344556',
            'state' => 'Lagos',
        ]);
        $url = '/agent-media/'.$this->kycPath;

        $this->get($url)->assertForbidden();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
        $this->actingAs($owner)->get($url)->assertOk();
        $this->actingAs(Admin::factory()->create(), 'admin')->get($url)->assertOk();
        // Same gate on the storage-shaped URL.
        $this->get('/storage/'.$this->kycPath)->assertForbidden();
    }
}
