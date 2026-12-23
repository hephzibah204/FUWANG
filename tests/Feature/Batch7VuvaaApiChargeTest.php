<?php
namespace Tests\Feature;
use Tests\TestCase;
class Batch7VuvaaApiChargeTest extends TestCase
{
    public function test_retired_provider_routes_charge_nothing(): void
    {
        $this->postJson('/api/v1/vuvaa/verify_nin', ['nin' => '12345678901'])->assertNotFound();
    }
}
