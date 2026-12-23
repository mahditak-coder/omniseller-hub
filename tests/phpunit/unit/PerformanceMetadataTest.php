<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Phase 8: asset payload, lazy media attributes and schema-index metadata. */
final class PerformanceMetadataTest extends TestCase
{
    private function pluginRoot(): string
    {
        return dirname(__DIR__, 3) . '/omniseller-hub';
    }

    public function test_only_used_vazirmatn_weights_are_declared_and_shipped(): void
    {
        $root = $this->pluginRoot();
        $css = (string) file_get_contents($root . '/assets/admin.css');
        preg_match_all('/@font-face\s*\{[^}]*\}/', $css, $faces);

        $this->assertCount(3, $faces[0]);
        $this->assertStringNotContainsString('Vazirmatn-Medium', $css);
        $this->assertStringNotContainsString('font-weight: 500', $css);
        foreach (['400' => 'Regular', '600' => 'SemiBold', '700' => 'Bold'] as $weight => $name) {
            $this->assertContains('font-weight: ' . $weight, array_map(
                static fn (string $face): string => preg_match('/font-weight:\s*\d+/', $face, $match) ? $match[0] : '',
                $faces[0]
            ));
            $file = $root . '/assets/fonts/Vazirmatn-' . $name . '.woff2';
            $this->assertFileExists($file);
            $this->assertGreaterThan(0, filesize($file));
        }
        $this->assertFileDoesNotExist($root . '/assets/fonts/Vazirmatn-Medium.woff2');
    }

    public function test_admin_preview_images_are_lazy_loaded(): void
    {
        $main = (string) file_get_contents($this->pluginRoot() . '/omniseller-hub.php');
        foreach (glob($this->pluginRoot() . '/includes/*.php') ?: [] as $moduleFile) {
            $main .= "\n" . (string) file_get_contents($moduleFile);
        }

        $this->assertGreaterThanOrEqual(4, substr_count($main, 'loading="lazy" decoding="async"'));
        $this->assertStringNotContainsString('<img class="osh-preview-img" src="<?php echo esc_url($preview[\'image\']); ?>" alt="">', $main);
    }

    public function test_schema_declares_phase8_performance_indexes(): void
    {
        $main = (string) file_get_contents($this->pluginRoot() . '/omniseller-hub.php');
        $upgrades = (string) file_get_contents($this->pluginRoot() . '/includes/class-osh-upgrades.php');

        $this->assertStringContainsString('KEY campaign_lookup (object_type, action, object_id)', $main);
        $this->assertStringContainsString('KEY campaign_lookup (rule_id, batch_id, status)', $main);
        $this->assertStringContainsString('KEY created_at (created_at)', $main);
        $this->assertStringContainsString("'1.14.0' => 'canonicalCampaignStatuses'", $upgrades);
        $this->assertStringContainsString("'1.15.0' => 'campaignAnnouncements'", $upgrades);
        $this->assertStringContainsString("'1.16.0' => 'announcementLinks'", $upgrades);
        $this->assertStringContainsString("public const SCHEMA_VERSION = '1.16.0'", $upgrades);
        $this->assertStringContainsString("public const VERSION = '1.16.0'", $upgrades);
        $this->assertStringContainsString('function rollbackSchema', $upgrades);
    }
}
