<?php

namespace Tests\Feature;

use App\Models\AccountBalance;
use App\Models\CustomApi;
use App\Models\FeatureToggle;
use App\Models\InsurancePolicy;
use App\Models\LegalDocument;
use App\Models\NotarySetting;
use App\Models\SystemSetting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VirtualCard;
use App\Services\LegalDrafting\LegalDraftingService;
use App\Services\LegalDrafting\LegalDraftRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Batch 13 product truth: P1-27 virtual cards, P1-28 legal
 * drafting and LegalHub, P1-29 motor insurance.
 */
class Batch13CardLegalInsuranceTest extends TestCase
{
    use RefreshDatabase;

    private function userWithBalance(float $balance = 500000): User
    {
        $user = User::factory()->create(['kyc_tier' => 2]);
        AccountBalance::create([
            'user_id' => $user->id,
            'email' => $user->email,
            'user_balance' => $balance,
            'api_key' => 'user',
        ]);
        return $user;
    }

    private function walletBalance(User $user): float
    {
        return (float) AccountBalance::where('user_id', $user->id)->value('user_balance');
    }

    private function enableFeatures(): void
    {
        foreach (['virtual_cards', 'legal_services', 'insurance_services'] as $feature) {
            FeatureToggle::create(['feature_name' => $feature, 'is_active' => true]);
        }
    }

    // ---- P1-27 virtual cards ----

    public function test_card_create_error_body_on_http_200_is_not_success_and_refunds(): void
    {
        $this->enableFeatures();
        config(['services.flutterwave.secret' => 'test-secret']);
        Http::fake([
            'api.flutterwave.com/v3/virtual-cards' => Http::response([
                'status' => 'error',
                'message' => 'Insufficient balance',
                'data' => null,
            ], 200),
        ]);

        $user = $this->userWithBalance();
        $res = $this->actingAs($user)->postJson(route('virtual_card.create'), [
            'card_type' => 'usd',
            'initial_load' => 10,
        ]);

        $res->assertOk()->assertJson(['status' => false, 'refunded' => true]);
        $this->assertSame(0, VirtualCard::count());
        $this->assertSame(500000.0, $this->walletBalance($user));
    }

    public function test_card_create_currency_mismatch_is_not_success(): void
    {
        $this->enableFeatures();
        config(['services.flutterwave.secret' => 'test-secret']);
        Http::fake([
            'api.flutterwave.com/v3/virtual-cards' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'card_mismatch',
                    'card_pan' => '4111222233334445',
                    'cvv' => '123',
                    'expiration' => '01/30',
                    'amount' => 10,
                    'currency' => 'GBP',
                    'is_active' => true,
                ],
            ], 200),
        ]);

        $user = $this->userWithBalance();
        $res = $this->actingAs($user)->postJson(route('virtual_card.create'), [
            'card_type' => 'usd',
            'initial_load' => 10,
        ]);

        $res->assertOk()->assertJsonPath('status', false);
        $this->assertSame(0, VirtualCard::count());
    }

    public function test_card_fund_uses_card_currency_not_request_currency(): void
    {
        $this->enableFeatures();
        config(['services.flutterwave.secret' => 'test-secret']);
        SystemSetting::set('virtual_card_fx_rate_usd', 1000, 'pricing');
        SystemSetting::set('virtual_card_fx_rate_gbp', 2000, 'pricing');
        SystemSetting::set('virtual_card_funding_fee_ngn', 100, 'pricing');

        Http::fake([
            'api.flutterwave.com/v3/virtual-cards/card_gbp/fund' => Http::response(['status' => 'success'], 200),
            'api.flutterwave.com/v3/virtual-cards/card_gbp' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'card_gbp',
                    'card_pan' => '4111222233334445',
                    'expiration' => '01/30',
                    'amount' => 15,
                    'currency' => 'GBP',
                    'is_active' => true,
                ],
            ], 200),
        ]);

        $user = $this->userWithBalance();
        $card = VirtualCard::create([
            'user_id' => $user->id,
            'card_name' => 'Main GBP Card',
            'card_number' => '4111222233334445',
            'expiry_date' => '01/30',
            'cvv' => '123',
            'currency' => 'GBP',
            'balance' => 5,
            'status' => 'active',
            'reference' => 'VC-GBP-001',
            'provider_card_id' => 'card_gbp',
        ]);

        // Request says USD. Pricing and funding must follow the GBP card:
        // 10 GBP at 2000 plus 100 fee is 20100, not the USD rate.
        $res = $this->actingAs($user)->postJson(route('virtual_card.fund'), [
            'card_ref' => 'VC-GBP-001',
            'amount' => 10,
            'currency' => 'usd',
        ]);

        $res->assertOk()->assertJson(['status' => true, 'funded' => '10 GBP']);
        $this->assertSame(500000.0 - 20100.0, $this->walletBalance($user));
        $this->assertSame(15.0, (float) $card->fresh()->balance);
    }

    public function test_card_fund_without_provider_id_refuses_without_debit(): void
    {
        $this->enableFeatures();
        $user = $this->userWithBalance();
        VirtualCard::create([
            'user_id' => $user->id,
            'card_name' => 'Local only',
            'card_number' => '4111222233334445',
            'expiry_date' => '01/30',
            'cvv' => '123',
            'currency' => 'USD',
            'balance' => 5,
            'status' => 'active',
            'reference' => 'VC-LOCAL-001',
            'provider_card_id' => null,
        ]);

        $res = $this->actingAs($user)->postJson(route('virtual_card.fund'), [
            'card_ref' => 'VC-LOCAL-001',
            'amount' => 10,
            'currency' => 'usd',
        ]);

        $res->assertOk()->assertJsonPath('status', false);
        $this->assertSame(500000.0, $this->walletBalance($user));
        $this->assertSame(0, Transaction::count());
    }

    public function test_card_fund_double_click_debits_once(): void
    {
        $this->enableFeatures();
        config(['services.flutterwave.secret' => 'test-secret']);
        SystemSetting::set('virtual_card_fx_rate_usd', 1000, 'pricing');
        SystemSetting::set('virtual_card_funding_fee_ngn', 100, 'pricing');

        Http::fake([
            'api.flutterwave.com/v3/virtual-cards/card_dup/fund' => Http::response(['status' => 'success'], 200),
            'api.flutterwave.com/v3/virtual-cards/card_dup' => Http::response([
                'status' => 'success',
                'data' => [
                    'id' => 'card_dup',
                    'amount' => 20,
                    'currency' => 'USD',
                    'is_active' => true,
                ],
            ], 200),
        ]);

        $user = $this->userWithBalance();
        VirtualCard::create([
            'user_id' => $user->id,
            'card_name' => 'Main USD Card',
            'card_number' => '4111222233334445',
            'expiry_date' => '01/30',
            'cvv' => '123',
            'currency' => 'USD',
            'balance' => 10,
            'status' => 'active',
            'reference' => 'VC-DUP-001',
            'provider_card_id' => 'card_dup',
        ]);

        $payload = ['card_ref' => 'VC-DUP-001', 'amount' => 10, 'currency' => 'usd'];
        $first = $this->actingAs($user)->postJson(route('virtual_card.fund'), $payload);
        $second = $this->actingAs($user)->postJson(route('virtual_card.fund'), $payload);

        $first->assertOk()->assertJsonPath('status', true);
        $second->assertOk()->assertJsonPath('duplicate', true);
        // One debit of 10 USD at 1000 plus 100 fee.
        $this->assertSame(500000.0 - 10100.0, $this->walletBalance($user));
    }

    // ---- P1-28 legal drafting and LegalHub ----

    public function test_unconfigured_drafting_fails_honestly(): void
    {
        config(['services.openai.key' => null, 'services.gemini.key' => null]);

        $svc = new LegalDraftingService();
        $this->assertFalse($svc->isAvailable());

        $res = $svc->draftHtml(new LegalDraftRequest('nda', 'Business', ['principal_name' => 'Test']));
        $this->assertFalse($res['ok']);
        $this->assertNull($res['html']);
    }

    public function test_unconfigured_drafting_endpoint_creates_nothing_and_charges_nothing(): void
    {
        $this->enableFeatures();
        config(['services.openai.key' => null, 'services.gemini.key' => null]);
        NotarySetting::create([
            'document_type' => 'nda',
            'category' => 'Business',
            'price' => 5000,
        ]);

        $user = $this->userWithBalance();
        $res = $this->actingAs($user)->postJson(route('services.legal-hub.draft'), [
            'document_type' => 'nda',
            'category' => 'Business',
            'principal_name' => 'Test Person',
            'document_details' => 'Keep it confidential.',
        ]);

        $res->assertOk()->assertJsonPath('status', false);
        $this->assertSame(0, LegalDocument::count());
        $this->assertSame(500000.0, $this->walletBalance($user));
    }

    public function test_legal_finalize_without_stamp_refuses_without_debit(): void
    {
        $this->enableFeatures();
        $user = $this->userWithBalance();
        $doc = LegalDocument::create([
            'user_id' => $user->id,
            'document_type' => 'nda',
            'document_name' => 'Nda',
            'reference_id' => 'DFT-TEST1234',
            'form_data' => [],
            'content' => '<p>Real draft content.</p>',
            'status' => 'draft',
            'price' => 5000,
        ]);

        $res = $this->actingAs($user)->postJson(route('services.legal-hub.finalize'), [
            'doc_id' => $doc->id,
        ]);

        $res->assertOk()->assertJsonPath('status', false);
        $this->assertSame(500000.0, $this->walletBalance($user));
        $this->assertSame('draft', $doc->fresh()->status);
        $this->assertFalse((bool) $doc->fresh()->is_stamped);
    }

    public function test_draft_documents_do_not_claim_certification(): void
    {
        $legal = view('pdf.legal_document', [
            'content' => '<p>Draft.</p>',
            'reference' => 'DFT-TEST',
            'date' => 'December 10, 2026',
            'is_final' => false,
            'stamp_url' => null,
        ])->render();
        $this->assertStringNotContainsString('generated and certified', $legal);
        $this->assertStringContainsString('has not been certified', $legal);

        $notary = view('pdf.notary_document', [
            'content' => '<p>Draft.</p>',
            'reference' => 'NTR-TEST',
            'date' => 'December 10, 2026',
            'isDraft' => true,
            'stamp_path' => null,
            'signature_path' => null,
            'signature_text' => '',
        ])->render();
        $this->assertStringNotContainsString('generated and certified', $notary);
        $this->assertStringContainsString('has not been certified', $notary);
    }

    // ---- P1-29 motor insurance ----

    private function insurancePayload(): array
    {
        return [
            'variation_code' => 'plan1',
            'amount' => 15000,
            'phone' => '08012345678',
            'email' => 'buyer@example.com',
            'insured_name' => 'Test Buyer',
            'plate_number' => 'LAG-123-ABC',
            'chasis_number' => 'VIN123456789',
            'engine_capacity' => '2.0',
            'vehicle_make' => 'Toyota',
            'vehicle_model' => 'Corolla',
            'vehicle_color' => 'Silver',
            'year_of_make' => '2015',
            'state' => 'Lagos',
            'lga' => 'Ikeja',
        ];
    }

    public function test_insurance_unavailable_endpoint_refuses_without_debit(): void
    {
        $this->enableFeatures();
        $user = $this->userWithBalance();

        // No provider wired at all.
        $res = $this->actingAs($user)->postJson(route('services.insurance.motor.buy'), $this->insurancePayload());
        $res->assertOk()->assertJsonPath('status', false);
        $this->assertSame(500000.0, $this->walletBalance($user));

        // A sandbox endpoint is not a real provider either.
        CustomApi::create([
            'name' => 'Insurance',
            'service_type' => 'insurance_motor',
            'endpoint' => 'https://sandbox.insurer.example/api/pay',
            'headers' => [],
            'status' => true,
        ]);
        $res = $this->actingAs($user)->postJson(route('services.insurance.motor.buy'), $this->insurancePayload());
        $res->assertOk()->assertJsonPath('status', false);
        $this->assertSame(500000.0, $this->walletBalance($user));
        $this->assertSame(0, Transaction::count());
    }

    public function test_insurance_code_000_without_certificate_is_not_success_and_refunds(): void
    {
        $this->enableFeatures();
        CustomApi::create([
            'name' => 'Insurance',
            'service_type' => 'insurance_motor',
            'endpoint' => 'https://insurer.example/api/pay',
            'headers' => [],
            'status' => true,
        ]);
        Http::fake([
            'insurer.example/api/pay' => Http::response([
                'code' => '000',
                'response_description' => 'TRANSACTION SUCCESSFUL',
                'certUrl' => null,
            ], 200),
        ]);

        $user = $this->userWithBalance();
        $res = $this->actingAs($user)->postJson(route('services.insurance.motor.buy'), $this->insurancePayload());

        $res->assertOk()->assertJson(['status' => false, 'refunded' => true]);
        $this->assertSame(500000.0, $this->walletBalance($user));
        $this->assertSame(0, InsurancePolicy::count());
    }

    public function test_insurance_code_000_with_certificate_succeeds_and_persists_evidence(): void
    {
        $this->enableFeatures();
        CustomApi::create([
            'name' => 'Insurance',
            'service_type' => 'insurance_motor',
            'endpoint' => 'https://insurer.example/api/pay',
            'headers' => [],
            'status' => true,
        ]);
        Http::fake([
            'insurer.example/api/pay' => Http::response([
                'code' => '000',
                'certUrl' => 'https://insurer.example/certificates/abc.pdf',
                'policy_number' => 'POL-12345',
            ], 200),
        ]);

        $user = $this->userWithBalance();
        $res = $this->actingAs($user)->postJson(route('services.insurance.motor.buy'), $this->insurancePayload());

        $res->assertOk()->assertJson([
            'status' => true,
            'certUrl' => 'https://insurer.example/certificates/abc.pdf',
            'policy_number' => 'POL-12345',
        ]);
        $this->assertSame(500000.0 - 15000.0, $this->walletBalance($user));
        $this->assertDatabaseHas('insurance_policies', [
            'user_id' => $user->id,
            'plate_number' => 'LAG-123-ABC',
            'certificate_url' => 'https://insurer.example/certificates/abc.pdf',
            'policy_number' => 'POL-12345',
            'status' => 'active',
        ]);
    }
}
