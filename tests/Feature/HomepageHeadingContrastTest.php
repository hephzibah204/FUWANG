<?php

namespace Tests\Feature;

use Tests\TestCase;

class HomepageHeadingContrastTest extends TestCase
{
    public function test_light_theme_homepage_headings_are_navy_on_light_background(): void
    {
        $css = file_get_contents(public_path('assets/nexus/css/home-sales.css'));

        $this->assertStringContainsString('html[data-theme="light"] .home-sales', $css);
        $this->assertStringContainsString('--hm-bg: #F2FBFA', $css);
        foreach (['hm-hero-title', 'hm-section-h2', 'hm-col-title', 'hm-cta-title'] as $heading) {
            $this->assertMatchesRegularExpression(
                '/html\[data-theme="light"\] \.home-sales \.' . $heading . '[^{]*\{[^}]*color: #0D1B34/s',
                $css,
                "Light-theme {$heading} must be navy, not white on light"
            );
        }
    }
}
