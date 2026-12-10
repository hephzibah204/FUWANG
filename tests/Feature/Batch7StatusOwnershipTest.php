<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Batch 7: P0-27 (personalization status sync scope) and P0-28 (status
 * lookup strictly owner-scoped, no refund to a non-owner).
 */
class Batch7StatusOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware();

        // Production's legacy table allows a null owner (the records P0-28
        // is about); the fresh-install migration does not. Mirror prod.
        \Illuminate\Support\Facades\Schema::table('verification_results', function (\Illuminate\Database\Schema\Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
    }

    private function makeRecord(?int $userId, string $serviceType, string $identifier, array $overrides = []): VerificationResult
    {
        return VerificationResult::create(array_merge([
            'user_id' => $userId,
            'service_type' => $serviceType,
            'identifier' => $identifier,
            'provider_name' => 'Robosttech',
            'status' => 'pending',
            'reference_id' => 'REF-'.strtoupper(bin2hex(random_bytes(4))),
            'admin_note' => 'In progress.',
            'response_data' => ['amount_paid' => 700],
        ], $overrides));
    }

    private function configureProvider(string $serviceType): void
    {
        CustomApi::create([
            'name' => 'Gateway',
            'provider_identifier' => 'robosttech',
            'service_type' => $serviceType,
            'endpoint' => 'https://provider.example/api',
            'api_key' => 'test-key',
            'status' => true,
            'priority' => 1,
        ]);
    }

    #[Test]
    public function personalization_cross_record_sync_is_refused_and_record_unchanged(): void
    {
        $owner = User::factory()->create();
        $this->configureProvider('personalization');

        $recordA = $this->makeRecord($owner->id, 'personalization', 'TRACKAAAA111');
        $recordB = $this->makeRecord($owner->id, 'personalization', 'TRACKBBBB222');
        // A validation record sharing tracking B's identifier must also refuse.
        $validationRecord = $this->makeRecord($owner->id, 'validation', 'TRACKBBBB222');

        Http::fake([
            '*' => Http::response([
                'status' => 'completed',
                'nin' => '12345678901',
                'user_data' => ['firstname' => 'Other', 'nin' => '12345678901'],
                'pdf_base64' => 'ZmFrZS1wZGY=',
            ], 200),
        ]);

        // Tracking B's result must not land on record A.
        $this->actingAs($owner)->postJson('/services/personalization/verify', [
            'mode' => 'status',
            'result_id' => $recordA->id,
            'tracking_id' => 'TRACKBBBB222',
        ])->assertStatus(404)->assertJson(['status' => false]);

        // Nor on a record of a different service type.
        $this->actingAs($owner)->postJson('/services/personalization/verify', [
            'mode' => 'status',
            'result_id' => $validationRecord->id,
            'tracking_id' => 'TRACKBBBB222',
        ])->assertStatus(404)->assertJson(['status' => false]);

        Http::assertNothingSent();

        foreach ([$recordA, $recordB, $validationRecord] as $record) {
            $fresh = $record->fresh();
            $this->assertSame('pending', $fresh->status);
            $this->assertSame(['amount_paid' => 700], $fresh->response_data);
        }
    }

    #[Test]
    public function personalization_owner_status_sync_still_works_for_own_record(): void
    {
        $owner = User::factory()->create();
        $this->configureProvider('personalization');
        $record = $this->makeRecord($owner->id, 'personalization', 'TRACKAAAA111');

        Http::fake([
            '*' => Http::response([
                'status' => 'completed',
                'new_tracking_id' => 'TRACKNEW9999',
                'nin' => '12345678901',
                'user_data' => ['firstname' => 'Owner', 'nin' => '12345678901'],
            ], 200),
        ]);

        $this->actingAs($owner)->postJson('/services/personalization/verify', [
            'mode' => 'status',
            'result_id' => $record->id,
            'tracking_id' => 'TRACKAAAA111',
        ])->assertOk()->assertJson(['status' => true, 'result_id' => $record->id]);

        $this->assertSame('successful', $record->fresh()->status);
    }

    #[Test]
    public function null_owner_validation_record_is_invisible_to_other_user_but_owner_sees_own(): void
    {
        SystemSetting::clearLocalCache();
        SystemSetting::set('nin_validation_mode', 'manual');

        $owner = User::factory()->create();
        $other = User::factory()->create();

        $nullOwner = $this->makeRecord(null, 'validation', '11122233344', [
            'status' => 'successful',
            'response_data' => ['nin' => '11122233344', 'secret_detail' => 'paid-result'],
        ]);
        $own = $this->makeRecord($owner->id, 'validation', '55566677788', [
            'status' => 'successful',
            'response_data' => ['nin' => '55566677788'],
        ]);

        // Web status lookup: null-owner record is not found, no details leak.
        $response = $this->actingAs($other)->postJson('/services/validation/verify', [
            'mode' => 'status',
            'number' => '11122233344',
        ]);
        $response->assertJson(['status' => false]);
        $this->assertStringNotContainsString('paid-result', $response->getContent());
        $this->assertStringNotContainsString((string) $nullOwner->reference_id, $response->getContent());

        // Another user's owned record is equally invisible.
        $this->actingAs($other)->postJson('/services/validation/verify', [
            'mode' => 'status',
            'number' => '55566677788',
        ])->assertJson(['status' => false]);

        // API status lookup: same.
        $apiResponse = $this->actingAs($other)->postJson('/api/v1/verifications/validation', [
            'mode' => 'status',
            'number' => '11122233344',
        ]);
        $apiResponse->assertStatus(404)->assertJson(['status' => false]);
        $this->assertStringNotContainsString('paid-result', $apiResponse->getContent());

        // Owner still sees their own record on both surfaces.
        $this->actingAs($owner)->postJson('/services/validation/verify', [
            'mode' => 'status',
            'number' => '55566677788',
        ])->assertOk()->assertJson(['status' => true, 'result_id' => $own->id]);

        $this->actingAs($owner)->postJson('/api/v1/verifications/validation', [
            'mode' => 'status',
            'number' => '55566677788',
        ])->assertOk()->assertJson(['status' => true, 'result_id' => $own->id]);
    }

    #[Test]
    public function null_owner_clearance_record_is_invisible_to_other_user_but_owner_sees_own(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();

        $this->makeRecord(null, 'ipe_clearance', 'TRACKNULL999', [
            'status' => 'successful',
            'response_data' => ['tracking_id' => 'TRACKNULL999', 'secret_detail' => 'paid-result'],
        ]);
        $own = $this->makeRecord($owner->id, 'ipe_clearance', 'TRACKOWN888', [
            'status' => 'successful',
            'response_data' => ['tracking_id' => 'TRACKOWN888'],
        ]);

        Http::fake(['*' => Http::response(['status' => 'pending'], 200)]);

        $response = $this->actingAs($other)->postJson('/services/clearance/verify', [
            'mode' => 'status',
            'number' => 'TRACKNULL999',
        ]);
        $response->assertJson(['status' => false]);
        $this->assertStringNotContainsString('paid-result', $response->getContent());

        $apiResponse = $this->actingAs($other)->postJson('/api/v1/verifications/clearance', [
            'mode' => 'status',
            'tracking_id' => 'TRACKNULL999',
        ]);
        $apiResponse->assertStatus(404)->assertJson(['status' => false]);
        $this->assertStringNotContainsString('paid-result', $apiResponse->getContent());

        $this->actingAs($owner)->postJson('/api/v1/verifications/clearance', [
            'mode' => 'status',
            'tracking_id' => 'TRACKOWN888',
        ])->assertOk()->assertJson(['status' => true, 'result_id' => $own->id]);
    }

    #[Test]
    public function non_owner_status_sync_cannot_trigger_refund(): void
    {
        $victim = User::factory()->create();
        $attacker = User::factory()->create();
        $this->configureProvider('validation');

        // Pending record owned by someone else, and a null-owner twin.
        $victimRecord = $this->makeRecord($victim->id, 'validation', '99988877766');
        $nullRecord = $this->makeRecord(null, 'validation', '99988877755');

        // Give the attacker a matching debit so a refund would be payable
        // if the sync wrongly ran against either record.
        AccountBalance::create([
            'user_id' => $attacker->id,
            'email' => $attacker->email,
            'user_balance' => 300,
        ]);
        foreach (['99988877766', '99988877755'] as $i => $identifier) {
            Transaction::create([
                'user_email' => $attacker->email,
                'order_type' => 'Document Validation ('.$identifier.')',
                'balance_before' => 1000,
                'balance_after' => 300,
                'transaction_id' => 'VALTEST'.$i,
                'status' => 'success',
            ]);
        }

        // Provider would report failure, which is the refund trigger.
        Http::fake([
            '*' => Http::response(['success' => false, 'status' => 'failed', 'message' => 'Rejected.'], 200),
        ]);

        foreach (['99988877766', '99988877755'] as $identifier) {
            $this->actingAs($attacker)->postJson('/services/validation/verify', [
                'mode' => 'status',
                'number' => $identifier,
            ])->assertJson(['status' => false]);
        }

        $this->assertSame(300.0, (float) AccountBalance::where('user_id', $attacker->id)->value('user_balance'));
        $this->assertSame(0, Transaction::where('transaction_id', 'like', '%-RF')->count());
        $this->assertSame('pending', $victimRecord->fresh()->status);
        $this->assertSame('pending', $nullRecord->fresh()->status);
        $this->assertEmpty($victimRecord->fresh()->response_data['refunded'] ?? null);
        $this->assertEmpty($nullRecord->fresh()->response_data['refunded'] ?? null);
    }
}
