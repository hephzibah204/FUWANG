<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /** Create the document files agent fixtures point at (Batch 17 file-existence gate). */
    protected function fakeAgentDocuments(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        foreach (['agent_kyc/test-utility-bill.pdf', 'agent_kyc/test-passport.jpg', 'agent_kyc/test-shop.jpg',
                  'agent_kyc/bill.pdf', 'agent_kyc/passport.jpg', 'agent_kyc/shop.jpg', 'agent_kyc/utility.pdf'] as $path) {
            \Illuminate\Support\Facades\Storage::disk('public')->put($path, 'x');
        }
    }
}

