<?php

namespace Tests\Feature;

use App\Services\Verification\SmartSwitcherService;
use App\Support\NetworkBandResolver;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class Batch14InternalsLeakSweepTest extends TestCase
{
    #[Test]
    public function provider_names_become_band_labels(): void
    {
        foreach (['Robosttech', 'DataVerify', 'Vuvaa', 'VerifyMe'] as $name) {
            $band = NetworkBandResolver::resolve($name);
            $this->assertStringStartsWith('Band ', $band, $name);
            $this->assertStringNotContainsStringIgnoringCase($name, $band);
        }
    }

    #[Test]
    public function classifier_buckets_technical_and_terminal(): void
    {
        $c = fn ($m, $h = null, $code = null, $t = false) => SmartSwitcherService::classifyProviderError($m, $h, $code, $t);

        $this->assertTrue($c('Insufficient balance, fund at least N120')['technical']);
        $this->assertFalse($c('Insufficient balance, fund at least N120')['terminal']);
        $this->assertTrue($c('Too many requests', 429)['technical']);
        $this->assertTrue($c('Service under maintenance')['technical']);
        $this->assertTrue($c('Quota exceeded')['technical']);
        $this->assertTrue($c('NIN not found')['terminal']);
        $this->assertFalse($c('NIN not found')['technical']);
        // Substring traps must not fire.
        $this->assertFalse($c('Community record not found')['technical']);
        $this->assertTrue($c('Community record not found')['terminal']);
        // Terminal flag never overrides a technical classification.
        $this->assertTrue($c('Insufficient balance', null, null, true)['technical']);
        $this->assertFalse($c('Insufficient balance', null, null, true)['terminal']);
    }

    #[Test]
    public function customer_safe_message_blocks_internals_allows_plain(): void
    {
        $svc = new SmartSwitcherService();
        foreach ([
            'Submitted to Robosttech API queue',
            'DataVerify wallet balance is 40, top up',
            '{"success":false,"message":"Unauthorised"}',
            'See https://provider.example/api for details',
        ] as $raw) {
            $safe = $svc->customerSafeMessage($raw);
            $this->assertStringNotContainsStringIgnoringCase('robosttech', $safe);
            $this->assertStringNotContainsStringIgnoringCase('dataverify', $safe);
            $this->assertStringNotContainsString('http', $safe);
        }
        $this->assertSame('Record not found.', $svc->customerSafeMessage('Record not found.'));
    }

    #[Test]
    public function customer_views_have_no_provider_names_or_instant_guarantees(): void
    {
        $dirs = [
            resource_path('views/services/identity'),
            resource_path('views/services/vtu'),
            resource_path('views/services/education'),
        ];
        $files = [resource_path('views/services/virtual-cards.blade.php')];
        foreach ($dirs as $dir) {
            foreach (glob($dir . '/*.blade.php') ?: [] as $f) {
                $files[] = $f;
            }
        }
        foreach ($files as $file) {
            $body = file_get_contents($file);
            foreach (['Robosttech', 'DataVerify', 'Vuvaa', 'VerifyMe', 'Prembly', 'QoreID'] as $name) {
                $this->assertStringNotContainsStringIgnoringCase($name, $body, basename($file) . " leaks $name");
            }
            $this->assertStringNotContainsString('admin_note', $body, basename($file));
            $this->assertDoesNotMatchRegularExpression('/Instant (Delivery|Issuance|Activation|Token)/', $body, basename($file));
        }
    }
}
