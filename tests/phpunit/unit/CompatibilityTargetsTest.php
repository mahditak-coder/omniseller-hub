<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Phase 7: declared PHP/WordPress/WooCommerce targets and static PHP 8.0 guard. */
final class CompatibilityTargetsTest extends TestCase
{
    public function test_declared_minimum_targets_match_plugin_and_readme_metadata(): void
    {
        $root = dirname(__DIR__, 3);
        $plugin = (string) file_get_contents($root . '/omniseller-hub/omniseller-hub.php');
        $readme = (string) file_get_contents($root . '/omniseller-hub/readme.txt');

        $this->assertMatchesRegularExpression('/^\s*\*\s*Requires PHP:\s*8\.0\s*$/m', $plugin);
        $this->assertMatchesRegularExpression('/^\s*\*\s*Requires at least:\s*6\.0\s*$/m', $plugin);
        $this->assertMatchesRegularExpression('/^\s*\*\s*WC requires at least:\s*8\.0\s*$/m', $plugin);
        $this->assertStringContainsString('Requires PHP: 8.0', $readme);
        $this->assertStringContainsString('Requires at least: 6.0', $readme);
        $this->assertStringContainsString('WC requires at least: 8.0', $readme);
    }

    public function test_static_analysis_enforces_php_80_syntax_target(): void
    {
        $root = dirname(__DIR__, 3);
        $config = (string) file_get_contents($root . '/phpstan.neon.dist');

        $this->assertMatchesRegularExpression('/^\s*phpVersion:\s*80000\s*$/m', $config);
    }

    public function test_media_validation_has_no_silenced_file_system_calls(): void
    {
        $media = (string) file_get_contents(dirname(__DIR__, 3) . '/omniseller-hub/includes/class-osh-media.php');

        $this->assertStringNotContainsString('@filesize(', $media);
        $this->assertStringNotContainsString('@getimagesize(', $media);
        $this->assertStringNotContainsString('@fopen(', $media);
    }
}
