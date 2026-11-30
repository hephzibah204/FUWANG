<?php

namespace Tests\Feature;

use App\Models\DeveloperApiEndpoint;
use App\Models\SystemSetting;
use App\Services\DeveloperApi\DeveloperApiCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The endpoint catalogue drives the public docs page and the Postman
 * collection. These tests pin the 2026-11-30 documentation fixes:
 * core endpoints ship with request/response examples, the previously
 * undocumented real endpoints are catalogued, and URL matching sends
 * the download routes to their own entries instead of the generic
 * verification-result entry.
 */
class DeveloperCatalogDocsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Telescope must stay fully off for this file: its storage
     * listener re-enables recording at every request, and its tables
     * are not migrated in the test database.
     */
    public function createApplication(): \Illuminate\Foundation\Application
    {
        $_ENV['TELESCOPE_ENABLED'] = 'false';
        $_SERVER['TELESCOPE_ENABLED'] = 'false';

        $app = require __DIR__ . '/../../bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        SystemSetting::clearLocalCache();
        Cache::flush();
    }

    public function test_core_endpoints_ship_with_examples(): void
    {
        $bySlug = app(DeveloperApiCatalog::class)->all()->keyBy('slug');

        $nin = json_decode((string) $bySlug['verifications.nin']->docs_request_example, true);
        $this->assertSame('nin', $nin['mode'] ?? null);
        $this->assertArrayHasKey('number', $nin ?? []);

        $cable = json_decode((string) $bySlug['vtu.cable']->docs_request_example, true);
        $this->assertArrayHasKey('validation_token', $cable ?? []);
        $this->assertArrayHasKey('request_id', $cable ?? []);

        $me = json_decode((string) $bySlug['auth.me']->docs_response_example, true);
        $this->assertArrayHasKey('data', $me ?? []);
    }

    public function test_previously_undocumented_endpoints_are_catalogued(): void
    {
        $slugs = app(DeveloperApiCatalog::class)->all()->pluck('slug')->all();

        foreach (['verifications.ipe', 'verifications.slip', 'verifications.report', 'vtu.catalog', 'vtu.validate_cable', 'vtu.validate_electricity'] as $slug) {
            $this->assertContains($slug, $slugs);
        }
    }

    public function test_download_and_validate_routes_match_their_own_entries(): void
    {
        $catalog = app(DeveloperApiCatalog::class);

        $slip = $catalog->match(Request::create('/api/v1/verifications/nin/slip/5/premium_slip', 'GET'));
        $this->assertSame('verifications.slip', $slip?->slug);

        $report = $catalog->match(Request::create('/api/v1/verifications/report/5', 'GET'));
        $this->assertSame('verifications.report', $report?->slug);

        $result = $catalog->match(Request::create('/api/v1/verifications/5', 'GET'));
        $this->assertSame('verifications.result', $result?->slug);

        $validate = $catalog->match(Request::create('/api/v1/vtu/cable/validate', 'POST'));
        $this->assertSame('vtu.validate_cable', $validate?->slug);
    }

    public function test_examples_fill_empty_rows_without_overwriting_admin_content(): void
    {
        DeveloperApiEndpoint::create([
            'slug' => 'verifications.nin',
            'group_name' => 'Identity',
            'name' => 'Verify NIN',
            'method' => 'POST',
            'path_pattern' => 'api/v1/verifications/nin',
            'sort_order' => 30,
            'is_enabled' => true,
            'docs_summary' => 'Admin written summary',
            'docs_request_example' => null,
            'docs_response_example' => null,
        ]);

        $catalog = app(DeveloperApiCatalog::class);
        $catalog->all();

        $row = DeveloperApiEndpoint::where('slug', 'verifications.nin')->first();
        $this->assertSame('Admin written summary', $row->docs_summary);
        $this->assertNotEmpty($row->docs_request_example);
        $this->assertNotEmpty($row->docs_response_example);

        $row->update(['docs_request_example' => '{"custom":1}']);
        $catalog->all();

        $this->assertSame('{"custom":1}', DeveloperApiEndpoint::where('slug', 'verifications.nin')->first()->docs_request_example);
    }
}
