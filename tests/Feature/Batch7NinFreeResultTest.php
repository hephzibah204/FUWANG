<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Models\User;
use App\Models\VerificationResult;
use App\Services\Vuvaa\VuvaaCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Batch 7 free-result holes in the NIN flow:
 * P0-25 free requery / validation_status, P0-26 validationStatus binding,
 * P0-29 client-supplied verification_type selecting the price.
 */
class Batch7NinFreeResultTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function makeUser(float $balance = 1000): User
    {
        $user = User::factory()->create();
        AccountBalance::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'user_balance' => $balance,
            'api_key' => 'user',
        ]);

        return $user;
    }

    private function balanceOf(User $user): float
    {
        return (float) AccountBalance::where('user_id', $user->id)->value('user_balance');
    }

    private function makeRecord(User $user, array $overrides = []): VerificationResult
    {
        return VerificationResult::create(array_merge([
            'user_id' => $user->id,
            'service_type' => 'nin_verification',
            'identifier' => '74756011111',
            'provider_name' => 'Test Route',
            'status' => 'success',
            'reference_id' => 'NIN-OWNERREF1',
            'response_data' => [
                'nin' => '74756011111',
                'firstname' => 'Ada',
                'surname' => 'Owner',
                'reference_id' => 'PROV-REF-1',
            ],
        ], $overrides));
    }

    // P0-25: another user knowing the reference gets nothing.

    public function test_other_users_reference_is_denied_on_requery_and_creates_nothing(): void
    {
        Http::fake();
        $owner = $this->makeUser();
        $attacker = $this->makeUser();
        $this->makeRecord($owner);
        $before = VerificationResult::count();

        foreach (['NIN-OWNERREF1', 'PROV-REF-1'] as $reference) {
            $res = $this->actingAs($attacker)->postJson(route('services.nin.verify'), [
                'mode' => 'requery',
                'reference_id' => $reference,
            ]);

            $res->assertStatus(403)->assertJson(['status' => false]);
            $res->assertJsonMissingPath('slip_url');
            $res->assertJsonMissingPath('premium_slip_url');
            $res->assertJsonMissingPath('data');
            $this->assertStringNotContainsString('Ada', $res->getContent());
            $this->assertStringNotContainsString('74756011111', $res->getContent());
        }

        $this->assertSame($before, VerificationResult::count());
        $this->assertSame(1000.0, $this->balanceOf($attacker));
        Http::assertNothingSent();
    }

    public function test_owner_requery_returns_status_only_and_creates_nothing(): void
    {
        Http::fake();
        $owner = $this->makeUser();
        $record = $this->makeRecord($owner);
        $before = VerificationResult::count();

        $res = $this->actingAs($owner)->postJson(route('services.nin.verify'), [
            'mode' => 'requery',
            'reference_id' => 'NIN-OWNERREF1',
        ]);

        $res->assertOk()->assertJson([
            'status' => true,
            'ui_state' => 'completed',
            'result_id' => $record->id,
            'reference_id' => 'NIN-OWNERREF1',
        ]);
        $res->assertJsonMissingPath('slip_url');
        $res->assertJsonMissingPath('premium_slip_url');
        $res->assertJsonMissingPath('standard_slip_url');
        $res->assertJsonMissingPath('data.nin');
        $res->assertJsonMissingPath('data.firstname');
        $this->assertSame($before, VerificationResult::count());
        Http::assertNothingSent();
    }

    public function test_validation_status_mode_requires_owned_record_and_creates_nothing(): void
    {
        Http::fake();
        $owner = $this->makeUser();
        $attacker = $this->makeUser();
        $this->makeRecord($owner, [
            'service_type' => 'nin_validation',
            'status' => 'pending',
            'reference_id' => 'NIN-VALREF1',
        ]);
        $before = VerificationResult::count();

        // Another user asking about the owner's NIN is denied with no data.
        $denied = $this->actingAs($attacker)->postJson(route('services.nin.verify'), [
            'mode' => 'validation_status',
            'number' => '74756011111',
        ]);
        $denied->assertStatus(403)->assertJson(['status' => false]);
        $denied->assertJsonMissingPath('data');
        $denied->assertJsonMissingPath('slip_url');

        // The owner gets the stored status, and no fresh pending record
        // is minted per check.
        foreach (range(1, 2) as $ignored) {
            $res = $this->actingAs($owner)->postJson(route('services.nin.verify'), [
                'mode' => 'validation_status',
                'number' => '74756011111',
            ]);
            $res->assertOk()->assertJson([
                'status' => true,
                'ui_state' => 'in_progress',
                'record_status' => 'pending',
            ]);
            $res->assertJsonMissingPath('slip_url');
            $res->assertJsonMissingPath('data.nin');
        }

        $this->assertSame($before, VerificationResult::count());
        Http::assertNothingSent();
    }

    public function test_unknown_reference_is_denied_on_requery(): void
    {
        Http::fake();
        $user = $this->makeUser();

        $this->actingAs($user)->postJson(route('services.nin.verify'), [
            'mode' => 'requery',
            'reference_id' => 'NIN-DOESNOTEXIST',
        ])->assertStatus(403)->assertJson(['status' => false]);

        $this->assertSame(0, VerificationResult::count());
        Http::assertNothingSent();
    }

    // P0-26: validationStatus binds record, owner and NIN, and never
    // flips a finished record.

    private function fakeValidationProvider(array $payload): void
    {
        SystemSetting::set('nin_validation_mode', 'auto');
        CustomApi::create([
            'name' => 'Validation Route',
            'provider_identifier' => 'robosttech',
            'service_type' => 'nin_validation',
            'endpoint' => 'https://robosttech.com/api',
            'api_key' => 'test-key',
            'headers' => [],
            'config' => [],
            'status' => true,
            'priority' => 1,
            'price' => 0,
        ]);
        Http::fake([
            'https://robosttech.com/api/validation_status' => Http::response($payload, 200),
        ]);
    }

    public function test_validation_status_with_mismatched_nin_cannot_mutate_own_record(): void
    {
        $this->fakeValidationProvider([
            'message' => 'Validation successful',
            'status' => 'completed',
            'success' => true,
        ]);
        $user = $this->makeUser();
        $record = $this->makeRecord($user, [
            'service_type' => 'nin_validation',
            'identifier' => '11111111111',
            'status' => 'pending',
            'reference_id' => 'NIN-BADNIN1',
            'response_data' => ['nin' => '11111111111'],
        ]);

        // Own result_id, but the NIN of an already validated record.
        $res = $this->actingAs($user)->postJson(route('services.nin.validation.status'), [
            'nin' => '74756011111',
            'result_id' => $record->id,
        ]);

        $res->assertStatus(403)->assertJson(['status' => false]);
        $res->assertJsonMissingPath('data');
        $this->assertSame('pending', $record->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_validation_status_for_other_users_record_is_denied(): void
    {
        $this->fakeValidationProvider([
            'message' => 'Validation successful',
            'status' => 'completed',
            'success' => true,
        ]);
        $owner = $this->makeUser();
        $attacker = $this->makeUser();
        $record = $this->makeRecord($owner, [
            'service_type' => 'nin_validation',
            'status' => 'pending',
            'reference_id' => 'NIN-VALREF2',
        ]);

        $this->actingAs($attacker)->postJson(route('services.nin.validation.status'), [
            'nin' => '74756011111',
            'result_id' => $record->id,
        ])->assertStatus(403)->assertJson(['status' => false]);

        // Also denied without a result_id: no owned record for that NIN.
        $this->actingAs($attacker)->postJson(route('services.nin.validation.status'), [
            'nin' => '74756011111',
        ])->assertStatus(403)->assertJson(['status' => false]);

        $this->assertSame('pending', $record->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_validation_status_never_flips_terminal_records(): void
    {
        $this->fakeValidationProvider([
            'message' => 'Validation failed',
            'status' => 'failed',
            'success' => false,
        ]);
        $user = $this->makeUser();
        $successful = $this->makeRecord($user, [
            'service_type' => 'nin_validation',
            'status' => 'successful',
            'reference_id' => 'NIN-DONEOK1',
        ]);
        $failed = $this->makeRecord($user, [
            'service_type' => 'nin_validation',
            'identifier' => '22222222222',
            'status' => 'failed',
            'reference_id' => 'NIN-DONEBAD1',
            'response_data' => ['nin' => '22222222222'],
        ]);

        $this->actingAs($user)->postJson(route('services.nin.validation.status'), [
            'nin' => '74756011111',
            'result_id' => $successful->id,
        ])->assertOk()->assertJson(['ui_state' => 'completed', 'record_status' => 'successful']);

        $this->actingAs($user)->postJson(route('services.nin.validation.status'), [
            'nin' => '22222222222',
            'result_id' => $failed->id,
        ])->assertOk()->assertJson(['ui_state' => 'failed', 'record_status' => 'failed']);

        $this->assertSame('successful', $successful->fresh()->status);
        $this->assertSame('failed', $failed->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_validation_status_syncs_own_pending_record_to_successful(): void
    {
        $this->fakeValidationProvider([
            'message' => 'Validation successful',
            'status' => 'completed',
            'success' => true,
        ]);
        $user = $this->makeUser();
        $record = $this->makeRecord($user, [
            'service_type' => 'nin_validation',
            'status' => 'pending',
            'reference_id' => 'NIN-VALREF3',
        ]);
        $before = VerificationResult::count();

        $res = $this->actingAs($user)->postJson(route('services.nin.validation.status'), [
            'nin' => '74756011111',
            'result_id' => $record->id,
        ]);

        $res->assertOk()->assertJson([
            'status' => true,
            'ui_state' => 'completed',
            'record_status' => 'successful',
            'result_id' => $record->id,
        ]);
        $res->assertJsonMissingPath('slip_url');
        $this->assertSame('successful', $record->fresh()->status);
        $this->assertSame($before, VerificationResult::count());
    }

    // P0-29: price is derived from the mode on the server. A tampered
    // verification_type, including a free or cheap one, changes nothing,
    // and a zero configured price never makes a paid mode free.

    private function setUpSelfieFlow(User $user, array $types): void
    {
        Storage::fake('local');
        SystemSetting::set('nin_face_verification_price', 50);

        $provider = CustomApi::create([
            'name' => 'Selfie Route',
            'provider_identifier' => 'vuvaa',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://premiere.vuvaa.com/live/NIN_Validation_LIVE',
            'headers' => [],
            'config' => [
                'username' => 'testLiveUser',
                'password' => 'testLivePass',
                'encryption_key' => 'FD!-F=15B46BAD21',
                'encryption_iv' => '0123456789012345',
                'in_person_path' => 'in_person_verification',
                'token_ttl_seconds' => 300,
                'token_ttl_buffer_seconds' => 0,
            ],
            'status' => true,
            'priority' => 1,
            'price' => 0,
            'timeout_seconds' => 10,
            'retry_count' => 0,
            'retry_delay_ms' => 0,
        ]);

        foreach ($types as $typeKey => $price) {
            $provider->verificationTypes()->create([
                'type_key' => $typeKey,
                'label' => $typeKey,
                'price' => $price,
                'status' => true,
            ]);
        }

        $crypto = new VuvaaCrypto('FD!-F=15B46BAD21', '0123456789012345');
        $loginB64 = $crypto->encryptToBase64(['code' => '00', 'accessToken' => 'abc123']);
        $verifyB64 = $crypto->encryptToBase64(['code' => '00', 'reference_id' => 'REF2', 'fname' => 'Ada', 'lname' => 'Lovelace', 'nin' => '74756011111']);
        $walletB64 = $crypto->encryptToBase64(['code' => '00', 'wallet_units' => 100]);

        Http::fake(function ($request) use ($loginB64, $verifyB64, $walletB64) {
            $url = (string) $request->url();
            if (str_ends_with($url, '/login')) {
                return Http::response(['payload' => $loginB64], 200);
            }
            if (str_ends_with($url, '/get_wallet_details')) {
                return Http::response(['payload' => $walletB64], 200);
            }
            if (str_ends_with($url, '/in_person_verification')) {
                return Http::response(['payload' => $verifyB64], 200);
            }
            return Http::response(['message' => 'not found'], 404);
        });
    }

    public function test_tampered_verification_type_does_not_lower_selfie_price(): void
    {
        $user = $this->makeUser();
        // Free and cheap type keys exist on the route, but neither is the
        // selfie mode being bought.
        $this->setUpSelfieFlow($user, ['requery' => 0, 'validation_status' => 0, 'cheap' => 1]);

        $res = $this->actingAs($user)->post(route('services.nin.verify'), [
            'mode' => 'selfie',
            'number' => '74756011111',
            'verification_type' => 'requery',
            'selfie' => UploadedFile::fake()->image('selfie.jpg', 300, 300),
        ], ['Accept' => 'application/json']);

        $res->assertOk()->assertJson(['status' => true]);
        // Charged the selfie mode price, not the tampered free type.
        $this->assertSame(950.0, $this->balanceOf($user));
    }

    public function test_zero_configured_price_never_makes_paid_mode_free(): void
    {
        $user = $this->makeUser();
        // Even a zero price configured for the mode itself falls back to
        // the mode price.
        $this->setUpSelfieFlow($user, ['selfie' => 0]);

        $res = $this->actingAs($user)->post(route('services.nin.verify'), [
            'mode' => 'selfie',
            'number' => '74756011111',
            'verification_type' => 'selfie',
            'selfie' => UploadedFile::fake()->image('selfie.jpg', 300, 300),
        ], ['Accept' => 'application/json']);

        $res->assertOk()->assertJson(['status' => true]);
        $this->assertSame(950.0, $this->balanceOf($user));
    }
}
