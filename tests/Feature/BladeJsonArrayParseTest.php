<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * Regression: @json([...]) with nested function calls inside the array
 * literal truncates in Blade's argument parser and compiles to invalid
 * PHP, 500ing the page at runtime while view:cache still passes.
 * Card data must be precomputed in @php and passed as @json($var).
 */
class BladeJsonArrayParseTest extends TestCase
{
    public function test_no_blade_uses_json_with_array_literal(): void
    {
        $offenders = [];
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(resource_path('views'))
        );
        foreach ($it as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            if (preg_match('/@json\(\s*\[/', $contents)) {
                $offenders[] = str_replace(resource_path('views') . '/', '', $file->getPathname());
            }
        }

        $this->assertSame([], $offenders, '@json([...]) array literals break Blade parsing; precompute a variable instead.');
    }

    public function test_clearance_and_validation_blades_compile_to_parseable_php(): void
    {
        foreach (['services/identity/clearance', 'services/identity/validation'] as $view) {
            $path = resource_path('views/' . $view . '.blade.php');
            $code = Blade::compileString(file_get_contents($path));

            // TOKEN_PARSE makes token_get_all throw ParseError on invalid PHP.
            try {
                token_get_all($code, TOKEN_PARSE);
                $this->addToAssertionCount(1);
            } catch (\ParseError $e) {
                $this->fail("Compiled {$view} blade does not parse: " . $e->getMessage());
            }
        }
    }
}
