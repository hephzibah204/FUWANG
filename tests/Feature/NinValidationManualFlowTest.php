<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\Admin;
use App\Models\ApiCenter;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VerificationPrice;
use App\Models\VerificationResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NinValidationManualFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        VerificationPrice::create([
            'validation_price' => 700.00,
        ]);
    }

    private function makeUser(float $initialBalance = 1500.00): User
    {
        $user = User::create([
            'fullname' => 'Alice Validator',
            'username' => 'val_user_' . uniqid(),
            'email' => 'val_' . uniqid() . '@example.com',
            'password' => Hash::make('Secret123!'),
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        AccountBalance::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'user_balance' => $initialBalance,
            'api_key' => 'user',
        ]);

        return $user;
    }

    private function createAdmin(): Admin
    {
        return Admin::create([
            'name' => 'Super Admin',
            'username' => 'admin_' . uniqid(),
            'email' => 'admin_' . uniqid() . '@fuwa.ng',
            'password' => Hash::make('Secret123!'),
            'is_super_admin' => true,
        ]);
    }

    public function test_user_can_submit_nin_validation_in_manual_mode(): void
    {
        SystemSetting::set('nin_validation_mode', 'manual');
        $user = $this->makeUser(1500.00);

        $response = $this->actingAs($user)->postJson(route('services.validation.verify'), [
            'mode' => 'submit',
            'number' => '11223344556',
            'validation_reason' => 'Bank KYC Verification',
            'remarks' => 'Please expedite vetting',
        ]);

        $response->assertOk();
        $response->assertJson([
            'status' => true,
            'provider' => 'ADMIN_MANUAL',
            'data' => [
                'nin' => '11223344556',
                'status' => 'waiting_for_review',
            ],
        ]);

        $this->assertDatabaseHas('verification_results', [
            'identifier' => '11223344556',
            'service_type' => 'validation',
            'provider_name' => 'ADMIN_MANUAL',
            'status' => 'waiting_for_review',
        ]);

        // Balance should be debited 700: 1500 - 700 = 800
        $balance = AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertEquals(800.00, (float) $balance);
    }

    public function test_admin_marking_validation_successful(): void
    {
        $user = $this->makeUser(800.00);
        $admin = $this->makeUser(0.00);

        $record = VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '11223344556',
            'provider_name' => 'ADMIN_MANUAL',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-TEST-SUCCESS',
            'response_data' => [
                'amount_paid' => 700.00,
                'nin' => '11223344556',
            ],
        ]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.verifications.nin_validation.update', $record->id), [
            'status' => 'successful',
            'nin' => '11223344556',
            'admin_note' => 'Identity validated on NIMC portal successfully.',
        ]);

        $response->assertRedirect();
        $record->refresh();
        $this->assertEquals('successful', $record->status);
        $this->assertEquals('Identity validated on NIMC portal successfully.', $record->admin_note);

        // Balance remains unchanged (no refund on success)
        $balance = AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertEquals(800.00, (float) $balance);
    }

    public function test_admin_marking_validation_failed_triggers_refund(): void
    {
        $user = $this->makeUser(800.00);
        $admin = $this->makeUser(0.00);

        // Model the submission honestly: the wallet debit happened
        // first (1500 -> 800) under its own transaction id, and the
        // record carries that id. The refund must find it.
        Transaction::create([
            'user_email' => $user->email,
            'order_type' => 'Document Validation (99887766554)',
            'balance_before' => 1500.00,
            'balance_after' => 800.00,
            'transaction_id' => 'VAL-ORIG-700',
            'status' => 'successful',
        ]);

        $record = VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '99887766554',
            'provider_name' => 'ADMIN_MANUAL',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-TEST-FAIL',
            'response_data' => [
                'amount_paid' => 700.00,
                'nin' => '99887766554',
                'wallet_transaction_id' => 'VAL-ORIG-700',
            ],
        ]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.verifications.nin_validation.update', $record->id), [
            'status' => 'failed',
            'nin' => '99887766554',
            'admin_note' => 'Record mismatch or invalid NIN.',
        ]);

        $response->assertRedirect();
        $record->refresh();
        $this->assertEquals('failed', $record->status);

        // Refunded 700: 800 + 700 = 1500
        $balance = AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertEquals(1500.00, (float) $balance);
    }

    public function test_admin_can_switch_mode_between_manual_and_robosttech(): void
    {
        $admin = $this->makeUser(0.00);

        $this->assertEquals('manual', SystemSetting::get('nin_validation_mode', 'manual'));

        // Switch to robosttech
        $res = $this->actingAs($admin, 'admin')->post(route('admin.verifications.nin_validation.mode'), [
            'mode' => 'robosttech',
        ]);
        $res->assertRedirect();
        $this->assertEquals('robosttech', SystemSetting::get('nin_validation_mode'));

        // Switch to manual
        $res2 = $this->actingAs($admin, 'admin')->post(route('admin.verifications.nin_validation.mode'), [
            'mode' => 'manual',
        ]);
        $res2->assertRedirect();
        $this->assertEquals('manual', SystemSetting::get('nin_validation_mode'));
    }

    public function test_robosttech_array_error_message_does_not_crash_submission(): void
    {
        // Regression 2026-12-08: production log showed a TypeError
        // (stripos() given an array) when the provider's error payload
        // carried its message as a nested array. Two users hit a 500
        // instead of a clean failure.
        SystemSetting::set('nin_validation_mode', 'robosttech');
        ApiCenter::create([
            'robosttech_api_key' => 'test-val-key',
            'robosttech_endpoint_validation' => 'https://robosttech.com/api/validation',
        ]);

        Http::fake([
            'https://robosttech.com/api/validation' => Http::response([
                'success' => false,
                'message' => ['Invalid NIN', 'Try again'],
            ], 400),
        ]);

        $user = $this->makeUser(1000.00);

        $response = $this->actingAs($user)->postJson(route('services.validation.verify'), [
            'mode' => 'submit',
            'number' => '12345678901',
            'validation_reason' => 'Corporate KYC',
        ]);

        $this->assertNotSame(500, $response->getStatusCode());
        $response->assertJsonStructure(['status']);

        // A failed submission must not keep the customer's money.
        $balance = AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertEquals(1000.00, (float) $balance);
    }

    public function test_robosttech_mode_submits_via_api(): void
    {
        SystemSetting::set('nin_validation_mode', 'robosttech');
        ApiCenter::create([
            'robosttech_api_key' => 'test-val-key',
            'robosttech_endpoint_validation' => 'https://robosttech.com/api/validation',
        ]);

        Http::fake([
            'https://robosttech.com/api/validation' => Http::response([
                'status' => 'success',
                'message' => 'Validation queued with provider',
            ], 200),
        ]);

        $user = $this->makeUser(1000.00);

        $response = $this->actingAs($user)->postJson(route('services.validation.verify'), [
            'mode' => 'submit',
            'number' => '12345678901',
            'validation_reason' => 'Corporate KYC',
        ]);

        $response->assertOk();
        $response->assertJsonMissingPath('provider');
        $response->assertJson([
            'status' => true,
            'data' => [
                'nin' => '12345678901',
                'status' => 'waiting_for_review',
            ],
        ]);

        $this->assertDatabaseHas('verification_results', [
            'identifier' => '12345678901',
            'provider_name' => 'Robosttech',
        ]);

        // Debited 700: 1000 - 700 = 300
        $balance = AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertEquals(300.00, (float) $balance);
    }

    public function test_admin_can_export_and_import_bulk_validation_results_csv(): void
    {
        $user = $this->makeUser(800.00);
        $admin = $this->makeUser(0.00);

        $record = VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '55667788990',
            'provider_name' => 'ADMIN_MANUAL',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-BULK-001',
            'response_data' => [
                'amount_paid' => 700.00,
            ],
        ]);

        // Export CSV test
        $exportResponse = $this->actingAs($admin, 'admin')->get(route('admin.verifications.nin_validation.export'));
        $exportResponse->assertOk();

        // Import CSV test (mark validated)
        $csvContent = "Reference ID,Status,Admin Note\n"
                    . "VAL-BULK-001,successful,Validated via bulk NIMC upload\n";

        $file = UploadedFile::fake()->createWithContent('val_results.csv', $csvContent);

        $importResponse = $this->actingAs($admin, 'admin')->post(route('admin.verifications.nin_validation.import'), [
            'file' => $file,
        ]);

        $importResponse->assertRedirect();
        $record->refresh();
        $this->assertEquals('successful', $record->status);
        $this->assertEquals('Validated via bulk NIMC upload', $record->admin_note);
    }

    public function test_admin_mode_switcher_accepts_api_alias(): void
    {
        $admin = $this->createAdmin();

        // Switch to 'api' (alias for auto/smart)
        $res = $this->actingAs($admin, 'admin')->post(route('admin.verifications.nin_validation.mode'), [
            'mode' => 'api',
        ]);
        $res->assertRedirect();
        $this->assertEquals('auto', SystemSetting::get('nin_validation_mode'));

        $indexRes = $this->actingAs($admin, 'admin')->get(route('admin.verifications.nin_validation.index'));
        $indexRes->assertOk();
        $indexRes->assertSee('Auto (Smart API)');
    }

    public function test_desk_and_detail_views_display_correct_api_badges(): void
    {
        $admin = $this->createAdmin();
        $user = $this->makeUser(500.00);

        $dvRecord = VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '11112222333',
            'provider_name' => 'DataVerify API',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-DV-001',
            'response_data' => ['nin' => '11112222333'],
        ]);

        $robostRecord = VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '44445555666',
            'provider_name' => 'Robosttech API',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-ROBO-001',
            'response_data' => ['nin' => '44445555666'],
        ]);

        // Check index view
        $indexRes = $this->actingAs($admin, 'admin')->get(route('admin.verifications.nin_validation.index'));
        $indexRes->assertOk();
        $indexRes->assertSee('DataVerify');
        $indexRes->assertSee('Robosttech');

        // Check show views
        $dvShow = $this->actingAs($admin, 'admin')->get(route('admin.verifications.nin_validation.show', $dvRecord->id));
        $dvShow->assertOk();
        $dvShow->assertSee('DataVerify API');
        $dvShow->assertDontSee('Manual Admin Vetting');

        $robostShow = $this->actingAs($admin, 'admin')->get(route('admin.verifications.nin_validation.show', $robostRecord->id));
        $robostShow->assertOk();
        $robostShow->assertSee('Robosttech API');
        $robostShow->assertDontSee('Manual Admin Vetting');
    }

    public function test_validation_status_check_in_api_mode_does_not_say_manual_review(): void
    {
        SystemSetting::set('nin_validation_mode', 'auto');
        $user = $this->makeUser(1000.00);

        VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '77889900112',
            'provider_name' => 'DataVerify API',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-CHECK-001',
            'response_data' => ['nin' => '77889900112'],
        ]);

        $response = $this->actingAs($user)->postJson(route('services.validation.verify'), [
            'mode' => 'status',
            'number' => '77889900112',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', true);
        $response->assertJsonPath('message', 'Validation status retrieved.');
    }

    public function test_robosttech_nin_validation_follows_strict_documentation_contract(): void
    {
        SystemSetting::set('nin_validation_mode', 'robosttech');
        ApiCenter::create([
            'robosttech_api_key' => 'YmJAeW9wbWFpbC5jb206NTY1NTc3ODc4ODg6MTc0NTM0MTU1MA==',
            'robosttech_endpoint_validation' => 'https://robosttech.com/api/validation',
        ]);

        $subPayloadChecked = false;
        $statusPayloadChecked = false;

        Http::fake([
            'https://robosttech.com/api/validation' => function (\Illuminate\Http\Client\Request $request) use (&$subPayloadChecked) {
                $subPayloadChecked = true;
                $this->assertEquals('YmJAeW9wbWFpbC5jb206NTY1NTc3ODc4ODg6MTc0NTM0MTU1MA==', $request->header('api-key')[0] ?? null);
                $this->assertEquals('application/json', $request->header('Content-Type')[0] ?? null);
                $data = $request->data();
                $this->assertEquals('12345678901', $data['nin']);
                $this->assertArrayNotHasKey('number', $data);
                return Http::response([
                    'status' => 'success',
                    'message' => 'NIN validation queued with provider',
                ], 200);
            },
            'https://robosttech.com/api/validation_status' => function (\Illuminate\Http\Client\Request $request) use (&$statusPayloadChecked) {
                $statusPayloadChecked = true;
                $this->assertEquals('YmJAeW9wbWFpbC5jb206NTY1NTc3ODc4ODg6MTc0NTM0MTU1MA==', $request->header('api-key')[0] ?? null);
                $data = $request->data();
                $this->assertEquals(['nin' => '12345678901'], $data);
                return Http::response([
                    'status' => 'successful',
                    'message' => 'NIN record validated successfully on NIMC',
                ], 200);
            },
        ]);

        $user = $this->makeUser(1000.00);

        // Submit validation
        $response = $this->actingAs($user)->postJson(route('services.validation.verify'), [
            'mode' => 'submit',
            'number' => '12345678901',
            'validation_reason' => 'Corporate KYC',
        ]);

        $response->assertOk();
        $this->assertTrue($subPayloadChecked);

        // Status check
        $statusRes = $this->actingAs($user)->postJson(route('services.validation.verify'), [
            'mode' => 'status',
            'number' => '12345678901',
        ]);

        $statusRes->assertOk();
        $this->assertTrue($statusPayloadChecked);
        $this->assertEquals('successful', $statusRes->json('data.status'));
    }

    public function test_robosttech_nin_validation_handles_already_exists_gracefully(): void
    {
        SystemSetting::set('nin_validation_mode', 'robosttech');
        ApiCenter::create([
            'robosttech_api_key' => 'YmJAeW9wbWFpbC5jb206NTY1NTc3ODc4ODg6MTc0NTM0MTU1MA==',
            'robosttech_endpoint_validation' => 'https://robosttech.com/api/validation',
        ]);

        Http::fake([
            'https://robosttech.com/api/validation' => Http::response([
                'status' => 'failed',
                'message' => 'Validation request already submitted for this NIN',
            ], 400),
        ]);

        $user = $this->makeUser(1000.00);

        $response = $this->actingAs($user)->postJson(route('services.validation.verify'), [
            'mode' => 'submit',
            'number' => '12345678901',
        ]);

        $response->assertOk();
        $this->assertTrue($response->json('status'));
        $this->assertEquals('waiting_for_review', $response->json('data.status'));
    }

    public function test_admin_failed_refund_resolves_legacy_record_without_stored_debit_id(): void
    {
        // Records created before 2026-12-08 never stored the wallet
        // debit id. The refund must still land by finding the debit
        // through its order-type wording and amount.
        $user = $this->makeUser(800.00);
        $admin = $this->makeUser(0.00);

        Transaction::create([
            'user_email' => $user->email,
            'order_type' => 'Document Validation (99887766554)',
            'balance_before' => 1500.00,
            'balance_after' => 800.00,
            'transaction_id' => 'VAL-LEGACY-1',
            'status' => 'successful',
        ]);

        $record = VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '99887766554',
            'provider_name' => 'Robosttech',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-LEGACY-REF',
            'response_data' => [
                'amount_paid' => 700.00,
                'nin' => '99887766554',
                'transaction_id' => 'PROVIDER-TX-999',
            ],
        ]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.verifications.nin_validation.update', $record->id), [
            'status' => 'failed',
            'nin' => '99887766554',
            'admin_note' => 'Record mismatch or invalid NIN.',
        ]);

        $response->assertRedirect();
        $response->assertSessionMissing('error');
        $balance = AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertEquals(1500.00, (float) $balance);
        $this->assertTrue($record->refresh()->response_data['refunded'] ?? false);
    }

    public function test_admin_failed_refund_without_a_matching_debit_warns_and_credits_nothing(): void
    {
        $user = $this->makeUser(800.00);
        $admin = $this->makeUser(0.00);

        $record = VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '99887766554',
            'provider_name' => 'ADMIN_MANUAL',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-TEST-NODEBIT',
            'response_data' => [
                'amount_paid' => 700.00,
                'nin' => '99887766554',
            ],
        ]);

        $response = $this->actingAs($admin, 'admin')->post(route('admin.verifications.nin_validation.update', $record->id), [
            'status' => 'failed',
            'nin' => '99887766554',
            'admin_note' => 'Record mismatch or invalid NIN.',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('error');
        $balance = AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertEquals(800.00, (float) $balance);
        $this->assertEmpty($record->refresh()->response_data['refunded'] ?? null);
    }

    public function test_provider_failover_resubmits_a_failed_robosttech_validation_to_dataverify(): void
    {
        SystemSetting::set('dataverify_endpoint_validation', 'https://dataverify.test/api/validation');
        CustomApi::create([
            'name' => 'DataVerify',
            'service_type' => 'nin_validation',
            'provider_identifier' => 'dataverify',
            'status' => true,
            'api_key' => 'dv-test-key',
        ]);

        Http::fake([
            'https://dataverify.test/api/validation' => Http::response([
                'status' => 'success',
                'transaction_id' => 'DV-NEW-123',
                'message' => 'Validation queued',
            ], 200),
        ]);

        $user = $this->makeUser(800.00);
        $record = VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '99887766554',
            'provider_name' => 'Robosttech',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-FO-1',
            'response_data' => [
                'amount_paid' => 700.00,
                'nin' => '99887766554',
                'service_mode' => 'Robosttech API',
                'validation_type' => 'no_record_found',
                'wallet_transaction_id' => 'VAL-FO-DEBIT',
            ],
        ]);

        $service = app(\App\Services\Verification\ProviderFailoverService::class);
        $this->assertTrue($service->tryFailover($record));

        $record->refresh();
        $this->assertSame('waiting_for_review', $record->status);
        $this->assertSame('DataVerify', $record->getRawOriginal('provider_name'));
        $this->assertTrue($record->response_data['failover_attempted']);
        $this->assertSame('DV-NEW-123', $record->response_data['transaction_id']);
        $this->assertSame('VAL-FO-DEBIT', $record->response_data['wallet_transaction_id']);

        // One switch only: a second failure must end the record.
        $this->assertFalse($service->tryFailover($record));
    }

    public function test_provider_failover_gives_up_cleanly_when_the_alternate_also_fails(): void
    {
        SystemSetting::set('dataverify_endpoint_validation', 'https://dataverify.test/api/validation');
        CustomApi::create([
            'name' => 'DataVerify',
            'service_type' => 'nin_validation',
            'provider_identifier' => 'dataverify',
            'status' => true,
            'api_key' => 'dv-test-key',
        ]);

        Http::fake([
            'https://dataverify.test/api/validation' => Http::response([
                'status' => 'error',
                'message' => 'Insufficient balance',
            ], 402),
        ]);

        $user = $this->makeUser(800.00);
        $record = VerificationResult::create([
            'user_id' => $user->id,
            'service_type' => 'validation',
            'identifier' => '99887766554',
            'provider_name' => 'Robosttech',
            'status' => 'waiting_for_review',
            'reference_id' => 'VAL-FO-2',
            'response_data' => [
                'amount_paid' => 700.00,
                'nin' => '99887766554',
                'service_mode' => 'Robosttech API',
            ],
        ]);

        $service = app(\App\Services\Verification\ProviderFailoverService::class);
        $this->assertFalse($service->tryFailover($record));
        $this->assertSame('waiting_for_review', $record->refresh()->status);
        $this->assertSame('Robosttech', $record->getRawOriginal('provider_name'));
    }

    public function test_switched_off_robosttech_takes_no_new_validation_submissions(): void
    {
        // Production shape 2026-12-21: RobostTech row off (low
        // balance), fallback key still in ApiCenter, auto mode.
        SystemSetting::set('nin_validation_mode', 'auto');
        SystemSetting::set('dataverify_endpoint_validation', 'https://dataverify.test/api/validation');
        ApiCenter::create([
            'robosttech_api_key' => 'robost-fallback-key',
            'robosttech_endpoint_validation' => 'https://robosttech.com/api/validation',
        ]);
        CustomApi::create([
            'name' => 'RobostTech',
            'service_type' => 'nin_verification',
            'provider_identifier' => 'robosttech',
            'status' => false,
            'api_key' => 'robost-fallback-key',
            'priority' => 5,
        ]);
        CustomApi::create([
            'name' => 'DataVerify',
            'service_type' => 'nin_verification',
            'provider_identifier' => 'dataverify',
            'status' => true,
            'api_key' => 'dv-test-key',
            'priority' => 1,
        ]);

        $robostCalled = false;
        Http::fake([
            'https://robosttech.com/*' => function () use (&$robostCalled) {
                $robostCalled = true;
                return Http::response(['success' => false, 'message' => 'Insufficient balance'], 402);
            },
            'https://dataverify.test/api/validation' => Http::response([
                'status' => 'success',
                'transaction_id' => 'DV-VAL-SWITCHED-OFF-01',
                'message' => 'Validation queued',
            ], 200),
        ]);

        $user = $this->makeUser(1000.00);
        $response = $this->actingAs($user)->postJson(route('services.validation.verify'), [
            'mode' => 'submit',
            'number' => '99887766554',
            'validation_reason' => 'no_record_found',
        ]);

        $response->assertOk();
        $this->assertFalse($robostCalled, 'Switched-off provider must not be called for new submissions');
        $this->assertDatabaseHas('verification_results', [
            'identifier' => '99887766554',
            'service_type' => 'validation',
            'provider_name' => 'DataVerify',
        ]);
    }

    public function test_failed_submission_leaves_an_admin_visible_failed_record_and_refunds(): void
    {
        // Owner ruling 2026-12-08: when a paid submission never
        // reaches a provider response (e.g. provider balance low),
        // the admin must still see the failed transaction, and the
        // customer must get the money back.
        SystemSetting::set('nin_validation_mode', 'robosttech');
        ApiCenter::create([
            'robosttech_api_key' => 'test-val-key',
            'robosttech_endpoint_validation' => 'https://robosttech.com/api/validation',
        ]);

        Http::fake([
            'https://robosttech.com/api/validation' => Http::response([
                'success' => false,
                'message' => 'Insufficient balance',
            ], 402),
        ]);

        $user = $this->makeUser(1000.00);

        $response = $this->actingAs($user)->postJson(route('services.validation.verify'), [
            'mode' => 'submit',
            'number' => '12345678901',
            'validation_reason' => 'Corporate KYC',
        ]);

        $this->assertNotSame(500, $response->getStatusCode());
        $response->assertJson(['status' => false]);

        $balance = AccountBalance::where('user_id', $user->id)->value('user_balance');
        $this->assertEquals(1000.00, (float) $balance);

        $record = VerificationResult::where('user_id', $user->id)
            ->where('service_type', 'validation')
            ->latest('id')
            ->first();
        $this->assertNotNull($record, 'A failed submission must leave a record the admin can see.');
        $this->assertSame('failed', $record->status);
        $this->assertTrue($record->response_data['submit_failed'] ?? false);
        $this->assertTrue($record->response_data['refunded'] ?? false);
        $this->assertNotEmpty($record->response_data['wallet_transaction_id'] ?? null);
        $this->assertStringContainsString('Insufficient balance', (string) $record->admin_note);
    }
}
