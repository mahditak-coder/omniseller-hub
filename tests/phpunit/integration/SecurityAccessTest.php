<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Plugin;
use OSH_Pricing;

/** P0 security invariants: capabilities, nonces and guarded admin-post handlers. */
final class SecurityAccessTest extends OshIntegrationTestCase
{
    public function test_capability_and_nonce_guard_blocks_unauthorized_and_forged_requests(): void
    {
        $suffix = wp_generate_password(6, false);
        $subscriberId = (int) wp_insert_user([
            'user_login' => 'osh_phpunit_sub_' . $suffix,
            'user_pass' => wp_generate_password(16),
            'user_email' => 'phpunit_sub_' . $suffix . '@example.test',
            'role' => 'subscriber',
        ]);
        $this->assertGreaterThan(0, $subscriberId);

        try {
            wp_set_current_user($subscriberId);
            $this->assertFalse(current_user_can(OSH_Plugin::CAP), 'subscriber must not manage the plugin');
            wp_set_current_user(1);
            $this->assertTrue(current_user_can(OSH_Plugin::CAP), 'administrator must manage the plugin');

            $adminNonce = wp_create_nonce('osh_guard_test');
            [$deniedSub, $statusSub] = $this->invokeGuarded(
                static function () use ($adminNonce): void {
                    OSH_Plugin::guard('osh_nonce', 'osh_guard_test');
                },
                ['osh_nonce' => $adminNonce],
                $subscriberId
            );
            $this->assertTrue($deniedSub);
            $this->assertSame('wp_die:403', $statusSub);

            [$deniedForged, $statusForged] = $this->invokeGuarded(
                static function (): void {
                    OSH_Plugin::guard('osh_nonce', 'osh_guard_test');
                },
                ['osh_nonce' => 'forged-nonce'],
                1
            );
            $this->assertTrue($deniedForged);
            $this->assertSame('wp_die:403', $statusForged);

            $accepted = false;
            $this->invokeGuarded(
                static function () use (&$accepted): void {
                    OSH_Plugin::guard('osh_nonce', 'osh_guard_test');
                    $accepted = true;
                },
                ['osh_nonce' => wp_create_nonce('osh_guard_test')],
                1
            );
            $this->assertTrue($accepted, 'administrator with a valid nonce must pass guard()');
        } finally {
            wp_set_current_user(1);
            if ($subscriberId > 0) {
                wp_delete_user($subscriberId);
            }
        }
    }

    public function test_every_registered_admin_post_handler_delegates_to_guard(): void
    {
        $source = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');
        preg_match_all("/add_action\\('admin_post_(osh_[a-z0-9_]+)', \\[self::class, '([a-zA-Z0-9_]+)'\\]\\)/", $source, $matches, PREG_SET_ORDER);
        $this->assertGreaterThanOrEqual(30, count($matches));

        $unguarded = [];
        foreach ($matches as $match) {
            $body = $this->methodBody($source, $match[2]);
            if ($body !== null && !str_contains($body, 'guard(')) {
                if (preg_match('/self::([a-zA-Z0-9_]+)\(/', $body, $delegate)) {
                    $body = $this->methodBody($source, $delegate[1]);
                }
            }
            if ($body === null || !str_contains($body, 'guard(')) {
                $unguarded[] = $match[1] . ' -> ' . $match[2];
            }
        }
        $this->assertSame([], $unguarded);
    }

    public function test_ajax_status_handler_checks_nonce_and_capability(): void
    {
        $source = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');
        $ajax = $this->methodBody($source, 'ajaxBatchStatus') ?? '';
        $this->assertStringContainsString('check_ajax_referer', $ajax);
        $this->assertStringContainsString('current_user_can', $ajax);
    }

    public function test_input_sanitization_and_legacy_secret_rejection(): void
    {
        $this->assertFalse(OSH_Pricing::validatePrices(100_000, 120_000)['ok']);
        $this->assertTrue(OSH_Pricing::validatePrices(100_000, 90_000)['ok']);

        $filters = OSH_Plugin::reportFilters([
            'from' => 'not-a-date',
            'to' => '<script>',
            'channel' => '<script>alert(1)</script>',
        ]);
        $this->assertMatchesRegularExpression('/^[a-z0-9_-]*$/', $filters[2]);
        $this->assertLessThanOrEqual($filters[1], $filters[0]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $filters[0]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $filters[1]);

        $this->assertSame('', OSH_Plugin::decrypt('plain:' . base64_encode('old-token')));
    }
}
