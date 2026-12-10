<?php

namespace Tests\Feature;

use App\Services\Verification\SmartSwitcherService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SmartSwitcherProviderBalanceTest extends TestCase
{
    private SmartSwitcherService $switcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->switcher = app(SmartSwitcherService::class);
    }

    #[Test]
    public function provider_balance_error_is_technical_so_failover_kicks_in(): void
    {
        // Production case 2026-12-10: our provider wallet held
        // NGN 40.00 against a NGN 120.00 minimum. The message
        // contains neither "insufficient" nor "wallet", so it was
        // misclassified as an identity result and shown raw to the
        // customer instead of triggering failover.
        $message = 'Your balance must be N120.00 or above to continue. You have N40.00 available. You need to fund at least N80.00 more.';
        $this->assertTrue($this->switcher->isTechnicalError($message));
        $this->assertFalse($this->switcher->isTerminalIdentityError($message));
    }

    #[Test]
    public function nested_provider_message_is_extracted_not_json_encoded(): void
    {
        $raw = ['balance' => 'Your balance must be N120.00 or above to continue.'];
        $this->assertSame(
            'Your balance must be N120.00 or above to continue.',
            $this->switcher->extractProviderMessage($raw, 'fallback')
        );
        $this->assertSame('fallback', $this->switcher->extractProviderMessage(null, 'fallback'));
        $this->assertSame('fallback', $this->switcher->extractProviderMessage([], 'fallback'));
    }

    #[Test]
    public function customer_never_sees_provider_balance_or_raw_json(): void
    {
        $generic = 'Verification is temporarily unavailable. Please try again shortly.';
        $this->assertSame($generic, $this->switcher->customerSafeMessage(
            '{"balance":"Your balance must be N120.00 or above to continue. You have N40.00 available."}'
        ));
        $this->assertSame($generic, $this->switcher->customerSafeMessage(
            'Your balance must be N120.00 or above to continue.'
        ));
        $this->assertSame($generic, $this->switcher->customerSafeMessage(
            'RobostTech verification failed.'
        ));
    }

    #[Test]
    public function genuine_identity_result_still_reaches_customer(): void
    {
        $this->assertSame(
            'NIN not found. Please check the number and try again.',
            $this->switcher->customerSafeMessage('NIN not found. Please check the number and try again.')
        );
    }
}
