<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Product completion: every persisted audit action has a readable label. */
final class AuditMetadataTest extends TestCase
{
    public function test_every_static_audit_action_has_a_label_and_sensitive_scrubbing_is_wired(): void
    {
        $root = dirname(__DIR__, 3) . '/omniseller-hub';
        $main = (string) file_get_contents($root . '/omniseller-hub.php');
        $sources = $main;
        foreach (glob($root . '/includes/*.php') ?: [] as $file) {
            $sources .= "\n" . (string) file_get_contents($file);
        }
        preg_match_all("/audit\\('([a-z0-9_]+)'/", $sources, $matches);
        $actions = array_values(array_unique($matches[1] ?? []));
        $this->assertGreaterThan(50, count($actions));
        foreach ($actions as $action) {
            $this->assertStringContainsString("'{$action}' =>", $main, 'Missing auditLabel for ' . $action);
        }

        foreach (['channel_published', 'channel_publish_failed', 'channel_synced', 'channel_sync_failed', 'channel_message_deleted', 'channel_message_delete_failed', 'channel_state_changed', 'channel_unpublish_queued', 'job_cancelled', 'jobs_marked_unknown', 'telegram_saved', 'bale_saved', 'telegram_test', 'bale_test', 'telegram_publish_queued', 'bale_publish_queued'] as $action) {
            $this->assertStringContainsString("'{$action}' =>", $main, 'Missing channel audit label for ' . $action);
        }

        $this->assertStringContainsString('function sanitizeAuditDetails(', $main);
        $this->assertStringContainsString("'[REDACTED]'", $main);
        $this->assertStringContainsString('[REDACTED]', $main);
        $this->assertStringContainsString('function auditChannelOutcome(', (string) file_get_contents($root . '/includes/class-osh-queue.php'));
        $this->assertStringContainsString("audit('channel_state_changed'", (string) file_get_contents($root . '/includes/class-osh-channel-state.php'));
        $this->assertStringContainsString('رویدادهای اخیر (Audit)', (string) file_get_contents($root . '/includes/class-osh-admin-reports.php'));
    }
}
