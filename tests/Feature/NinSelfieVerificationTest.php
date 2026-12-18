<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\CustomApi;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NinSelfieVerificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_run_in_person_selfie_verification_via_unified_nin_interface(): void
    {
        Storage::fake('local');
        Cache::flush();

        $user = User::factory()->create();
        AccountBalance::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'user_balance' => 1000,
            'api_key' => 'user',
        ]);

        SystemSetting::set('nin_face_verification_price', 50);

        CustomApi::create([
            'name' => 'NINAuth', 'provider_identifier' => 'ninauth',
            'service_type' => 'nin_verification',
            'endpoint' => 'https://app.ninauth.nimc.gov.ng', 'headers' => [],
            'config' => ['client_id' => 'ENT-TEST', 'client_secret' => 'live_sk_testonly'],
            'status' => true, 'priority' => 1, 'price' => 50,
            'supported_modes' => ['nin', 'phone', 'share_code', 'selfie'],
        ]);

        Http::fake(['*' => Http::response(['status' => 200, 'success' => true, 'message' => 'Verified', 'data' => ['biographicData' => ['nin' => '74756011111', 'firstName' => 'Ada', 'lastName' => 'Lovelace']]], 200)]);

        $res = $this->actingAs($user)->post(route('services.nin.verify'), [
            'mode' => 'selfie',
            'number' => '74756011111',
            'selfie' => UploadedFile::fake()->image('selfie.jpg', 300, 300),
        ], ['Accept' => 'application/json']);

        $res->assertOk()->assertJson([
            'status' => true,
        ])->assertJsonStructure(['result_id', 'data']);

        $this->assertDatabaseHas('verification_results', [
            'user_id' => $user->id,
            'service_type' => 'nin_face_verification',
            'identifier' => '74756011111',
            'status' => 'successful',
        ]);

        $files = Storage::disk('local')->allFiles('private/selfies/' . $user->id);
        $this->assertCount(1, $files);
    }
}
