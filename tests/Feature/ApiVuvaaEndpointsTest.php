<?php
namespace Tests\Feature;
use Tests\TestCase;
class ApiVuvaaEndpointsTest extends TestCase
{
    public function test_retired_provider_routes_are_gone(): void
    {
        foreach (['create_user','verify_nin','in_person_verification','share_code','requery','reasons','login','wallet','transaction_history'] as $endpoint) {
            $this->postJson('/api/v1/vuvaa/' . $endpoint, [])->assertNotFound();
        }
    }
}
