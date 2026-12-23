<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DeveloperApi\DeveloperDocs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DeveloperDocsRichTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_endpoint_has_four_language_samples_and_examples(): void
    {
        $endpoints = DeveloperDocs::endpoints();
        $this->assertGreaterThanOrEqual(30, count($endpoints));

        foreach ($endpoints as $endpoint) {
            $samples = DeveloperDocs::samples($endpoint, 'https://fuwa.ng/api/v1');
            $this->assertSame(['curl', 'php', 'node', 'python'], array_keys($samples), $endpoint['path']);
            foreach ($samples as $lang => $code) {
                $this->assertStringContainsString($endpoint['path'], $code, "{$endpoint['path']} {$lang}");
                $this->assertStringContainsString('Bearer', $code, "{$endpoint['path']} {$lang}");
            }
            $this->assertNotEmpty($endpoint['response'], $endpoint['path']);
            $this->assertNotEmpty($endpoint['error'][1]['error']['code'], $endpoint['path']);
            if ($endpoint['method'] === 'POST' && str_starts_with($endpoint['path'], '/verifications/')) {
                $this->assertTrue($endpoint['request']['consent']['obtained'], $endpoint['path']);
                $this->assertNotEmpty($endpoint['request']['reason'], $endpoint['path']);
            }
        }
    }

    public function test_docs_page_is_rich_and_names_no_provider(): void
    {
        $user = User::create([
            'fullname' => 'Dev User', 'username' => 'dev_docs_01',
            'email' => 'devdocs@example.com', 'password' => Hash::make('Password@123'),
            'api_access_status' => 'approved',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        $response = $this->actingAs($user)->get(route('developer.docs'))->assertOk();
        foreach (['Quickstart', 'Authentication', 'Consent and statutory reason', 'Test keys',
            'Idempotency', 'Errors', 'Rate limits', 'Pricing', 'Endpoint reference',
            'Webhooks, verify every delivery', 'Reconciliation', 'Changelog'] as $section) {
            $response->assertSee($section);
        }
        foreach (DeveloperDocs::endpoints() as $endpoint) {
            $response->assertSee($endpoint['path'], false);
        }
        $html = $response->getContent();
        foreach (['data-sample-lang="curl"', 'data-sample-lang="php"', 'data-sample-lang="node"', 'data-sample-lang="python"'] as $marker) {
            $this->assertGreaterThanOrEqual(30, substr_count($html, $marker), $marker);
        }
        foreach (['Vuvaa', 'NINAuth', 'Robost', 'DataVerify', 'VerifyMe', 'Prembly', 'QoreID', 'Speedmap', 'StackAPI', 'DataSub'] as $name) {
            $this->assertStringNotContainsStringIgnoringCase($name, $html);
        }
    }

    public function test_integration_guide_matches_definitions_and_names_no_provider(): void
    {
        $guide = file_get_contents(public_path('api-docs/integration-guide.md'));
        foreach (DeveloperDocs::endpoints() as $endpoint) {
            $this->assertStringContainsString($endpoint['method'] . ' ' . $endpoint['path'], $guide);
        }
        foreach (['**Curl**', '**Php**', '**Node**', '**Python**', '## Consent', '## Idempotency',
            '## Webhooks', '## Reconciliation', '## Changelog'] as $marker) {
            $this->assertStringContainsString($marker, $guide);
        }
        foreach (['vuvaa', 'ninauth', 'robost', 'dataverify', 'verifyme', 'prembly', 'qoreid', 'speedmap', 'stackapi', 'datasub'] as $name) {
            $this->assertStringNotContainsStringIgnoringCase($name, $guide);
        }
    }
}
