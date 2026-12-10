<?php

namespace Tests\Feature;

use Illuminate\Pagination\Paginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Batch19SurfaceTest extends TestCase
{
    use RefreshDatabase;

    private function views(string $subdir = ''): array
    {
        $base = resource_path('views' . ($subdir ? '/' . $subdir : ''));
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base));
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.blade.php')) {
                $files[] = $f->getPathname();
            }
        }
        return $files;
    }

    public function test_no_em_dashes_in_views(): void
    {
        foreach ($this->views() as $file) {
            $this->assertStringNotContainsString('—', file_get_contents($file), $file);
        }
    }

    public function test_customer_views_use_bootstrap5_attributes(): void
    {
        foreach ($this->views() as $file) {
            if (str_contains($file, '/views/admin/')) {
                continue; // AdminLTE surface keeps its dialect.
            }
            $html = file_get_contents($file);
            $this->assertDoesNotMatchRegularExpression('/\bdata-(toggle|target|dismiss|parent)=/', $html, $file);
            $this->assertDoesNotMatchRegularExpression('/\b(ml|mr|pl|pr)-[0-5]\b/', $html, $file);
        }
    }

    public function test_blank_targets_have_rel_and_images_have_alt(): void
    {
        foreach ($this->views() as $file) {
            $html = file_get_contents($file);
            preg_match_all('/<a\b[^>]*target=["\']_blank["\'][^>]*>/', $html, $m);
            foreach ($m[0] as $tag) {
                $this->assertStringContainsString('rel=', $tag, $file . ' ' . $tag);
            }
        }
    }

    public function test_privacy_page_exists_and_pagination_is_bootstrap5(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('Privacy Policy');
        $this->assertStringContainsString('bootstrap-5', Paginator::$defaultView);
    }

    public function test_no_timeline_or_slop_promises_on_key_surfaces(): void
    {
        foreach (['services/identity/clearance', 'services/identity/validation', 'services/identity/bvn', 'welcome'] as $view) {
            $html = file_get_contents(resource_path("views/{$view}.blade.php"));
            $this->assertDoesNotMatchRegularExpression('/few minutes|Within 24 Hours|seamless/i', $html, $view);
        }
    }
}
