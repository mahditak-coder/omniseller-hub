<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Product completion: coordinator/module architecture and connector contract preservation. */
final class ArchitectureRefactorTest extends TestCase
{
    private function pluginRoot(): string
    {
        return dirname(__DIR__, 3) . '/omniseller-hub';
    }

    public function test_runtime_responsibilities_are_split_into_focused_modules(): void
    {
        $root = $this->pluginRoot();
        $modules = [
            'includes/class-osh-admin-ui.php' => 'OSH_Admin_UI',
            'includes/class-osh-admin-products.php' => 'OSH_Admin_Products',
            'includes/class-osh-admin-campaigns.php' => 'OSH_Admin_Campaigns',
            'includes/class-osh-admin-reports.php' => 'OSH_Admin_Reports',
            'includes/class-osh-admin-channels.php' => 'OSH_Admin_Channels',
            'includes/class-osh-admin-operations.php' => 'OSH_Admin_Operations',
            'includes/class-osh-queue.php' => 'OSH_Queue',
        ];
        $main = (string) file_get_contents($root . '/omniseller-hub.php');
        foreach ($modules as $file => $class) {
            $path = $root . '/' . $file;
            $this->assertFileExists($path);
            $source = (string) file_get_contents($path);
            $this->assertStringContainsString('final class ' . $class, $source);
            $this->assertStringContainsString("includes/" . basename($file), $main);
        }
        $this->assertLessThan(2200, count(file($root . '/omniseller-hub.php')), 'Main plugin file must stay a lightweight coordinator');
    }

    public function test_coordinator_keeps_lifecycle_guard_schema_and_public_entrypoints(): void
    {
        $main = (string) file_get_contents($this->pluginRoot() . '/omniseller-hub.php');
        foreach ([
            'function init(): void',
            'function loadTranslations(): void',
            'function installBase(): void',
            'function deactivate(): void',
            'function guard(string $nonce, string $action): void',
            'function audit(string $action',
            'public static function pageReports(): void',
            'public static function processJob(int $id): void',
            'public static function saveCampaign(): void',
            'public static function publishTelegram(): void',
        ] as $marker) {
            $this->assertStringContainsString($marker, $main, 'coordinator entrypoint missing: ' . $marker);
        }
        $this->assertStringContainsString("register_activation_hook(OSH_FILE, [OSH_Plugin::class, 'activate'])", $main);
        $this->assertStringContainsString("register_deactivation_hook(OSH_FILE, [OSH_Plugin::class, 'deactivate'])", $main);
        $this->assertStringContainsString('KEY campaign_lookup (object_type, action, object_id)', $main);
        $this->assertStringContainsString("'1.14.0' => 'canonicalCampaignStatuses'", (string) file_get_contents($this->pluginRoot() . '/includes/class-osh-upgrades.php'));
    }

    public function test_connector_contract_and_registry_remain_intact(): void
    {
        $source = (string) file_get_contents($this->pluginRoot() . '/includes/class-osh-connectors.php');
        foreach ([
            'interface OSH_Connector_Contract',
            'abstract class OSH_Connector_Base implements OSH_Connector_Contract',
            'abstract class OSH_Messaging_Connector extends OSH_Connector_Base',
            'final class OSH_Telegram_Connector extends OSH_Messaging_Connector',
            'final class OSH_Bale_Connector extends OSH_Messaging_Connector',
            'final class OSH_Connector_Registry',
            'public function capabilities(): array',
            'public function deliver(string $action, array $payload): array',
            'public function test(): array',
        ] as $marker) {
            $this->assertStringContainsString($marker, $source, 'connector contract changed: ' . $marker);
        }
    }
}
