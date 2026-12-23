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
        $source = (string) file_get_contents(OSH_DIR . 'includes/class-osh-admin-products.php');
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

    public function test_notice_sanitizes_and_escapes_query_input_and_ignores_arrays(): void
    {
        $oldGet = $_GET;
        try {
            $_GET = [
                'osh_notice' => rawurlencode('<b>پیام تست</b>'),
                'osh_type' => 'error',
            ];
            ob_start();
            OSH_Plugin::notice();
            $html = (string) ob_get_clean();
            $this->assertStringContainsString('osh-notice error', $html);
            $this->assertStringContainsString('پیام تست', $html);
            $this->assertStringNotContainsString('<b>', $html);

            $_GET = [
                'osh_notice' => ['nested'],
                'osh_type' => ['error'],
            ];
            ob_start();
            OSH_Plugin::notice();
            $this->assertSame('', (string) ob_get_clean());

            $_GET = [
                'osh_notice' => 'ok',
                'osh_type' => 'error" onclick="alert(1)',
            ];
            ob_start();
            OSH_Plugin::notice();
            $html = (string) ob_get_clean();
            $this->assertStringContainsString('osh-notice success', $html);
            $this->assertStringNotContainsString('onclick', $html);
        } finally {
            $_GET = $oldGet;
        }
    }

    public function test_report_filters_and_manual_order_reject_array_shaped_fields(): void
    {
        $filters = OSH_Plugin::reportFilters([
            'from' => ['2026-01-01'],
            'to' => new \stdClass(),
            'channel' => ['telegram'],
        ]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $filters[0]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $filters[1]);
        $this->assertSame('', $filters[2]);

        $manual = \OSH_Orders::createManual([
            'product_id' => [123],
            'variation_id' => [0],
            'qty' => [1],
            'source' => ['phone'],
        ]);
        $this->assertFalse((bool) $manual['ok']);
        $this->assertArrayNotHasKey('order_id', $manual);
    }

    public function test_upload_handler_and_media_handler_reject_array_shaped_requests(): void
    {
        $oldFiles = $_FILES;
        try {
            $_FILES = [
                'photo_upload' => [
                    'name' => ['evil.png'],
                    'type' => 'image/png',
                    'tmp_name' => '/tmp/evil.png',
                    'error' => 0,
                    'size' => 10,
                ],
            ];
            $upload = \OSH_Media::handleUpload('photo_upload', 0, 'photo');
            $this->assertFalse((bool) $upload['ok']);
            $this->assertNotSame('', (string) ($upload['error'] ?? ''));
        } finally {
            $_FILES = $oldFiles;
        }

        $nonce = wp_create_nonce('osh_save_product_media');
        $result = $this->post([OSH_Plugin::class, 'saveProductMedia'], [
            'osh_nonce' => $nonce,
            'product_id' => ['1'],
            'video_url' => ['https://example.test/v.mp4'],
        ]);
        $this->assertSame('error', $result['type']);
        $this->assertStringContainsString('محصول پیدا نشد', $result['notice']);
    }

    public function test_no_unauthenticated_ajax_rest_or_webhook_surface_exists(): void
    {
        $source = (string) file_get_contents(OSH_DIR . 'omniseller-hub.php');
        foreach (glob(OSH_DIR . 'includes/*.php') ?: [] as $file) {
            $source .= (string) file_get_contents($file);
        }
        $this->assertStringNotContainsString('wp_ajax_nopriv_', $source);
        $this->assertStringNotContainsString('register_rest_route', $source);
        $this->assertStringNotContainsString('rest_api_init', $source);
    }

    public function test_new_publication_and_announcement_admin_post_handlers_require_capability_and_nonce(): void
    {
        $handlers = [
            [\OSH_Publication::class, 'previewHandler', 'osh_publication_preview'],
            [\OSH_Publication::class, 'startHandler', 'osh_publication_start'],
            [\OSH_Publication::class, 'autoHandler', 'osh_publication_auto'],
            [\OSH_Publication::class, 'taskHandler', 'osh_publication_task'],
            [\OSH_Campaign_Announcements::class, 'previewHandler', 'osh_announcement_preview'],
            [\OSH_Campaign_Announcements::class, 'publishHandler', 'osh_announcement_publish'],
            [\OSH_Campaign_Announcements::class, 'retryHandler', 'osh_announcement_retry'],
            [\OSH_Campaign_Announcements::class, 'policyHandler', 'osh_announcement_policy'],
        ];
        foreach ($handlers as [$class, $method, $nonce]) {
            $reflection = new \ReflectionMethod($class, $method);
            $lines = file($reflection->getFileName()) ?: [];
            $source = implode('', array_slice($lines, $reflection->getStartLine() - 1, $reflection->getEndLine() - $reflection->getStartLine() + 1));
            $this->assertStringContainsString("guard('osh_nonce'", $source, $class . '::' . $method);
            $this->assertStringContainsString("'" . $nonce . "'", $source, $class . '::' . $method);
        }
        $suffix = wp_generate_password(6, false);
        $subscriberId = (int) wp_insert_user([
            'user_login' => 'osh_phpunit_sub2_' . $suffix,
            'user_pass' => wp_generate_password(16),
            'user_email' => 'phpunit_sub2_' . $suffix . '@example.test',
            'role' => 'subscriber',
        ]);
        $oldAutoTg = get_option('osh_auto_publish_new_telegram', '__missing__');
        $oldAutoBale = get_option('osh_auto_publish_new_bale', '__missing__');
        delete_transient('osh_pub_preview_' . get_current_user_id());
        try {
            [$deniedSub, $statusSub] = $this->invokeGuarded([\OSH_Publication::class, 'autoHandler'], ['osh_nonce' => wp_create_nonce('osh_publication_auto')], $subscriberId);
            $this->assertTrue($deniedSub);
            $this->assertSame('wp_die:403', $statusSub);
            [$deniedPreview] = $this->invokeGuarded([\OSH_Publication::class, 'previewHandler'], ['osh_nonce' => 'forged'], 1);
            $this->assertTrue($deniedPreview);
            [$deniedAnnounce] = $this->invokeGuarded([\OSH_Campaign_Announcements::class, 'publishHandler'], ['osh_nonce' => 'forged'], 1);
            $this->assertTrue($deniedAnnounce);
            [$deniedAnnouncePreview] = $this->invokeGuarded([\OSH_Campaign_Announcements::class, 'previewHandler'], ['osh_nonce' => 'forged'], 1);
            $this->assertTrue($deniedAnnouncePreview);

            [, , $staleRedirect] = $this->invokeGuarded([\OSH_Publication::class, 'startHandler'], [
                'osh_nonce' => wp_create_nonce('osh_publication_start'),
                'preview_token' => 'stale-token',
                'pairs' => ['1:telegram'],
            ], 1);
            $this->assertStringContainsString('page=osh-publication', (string) $staleRedirect);
            $this->assertStringContainsString('osh_type=error', (string) $staleRedirect);
            $this->assertStringContainsString(rawurlencode('پیش‌نمایش منقضی'), (string) $staleRedirect);

            [, , $autoRedirect] = $this->invokeGuarded([\OSH_Publication::class, 'autoHandler'], [
                'osh_nonce' => wp_create_nonce('osh_publication_auto'),
            ], 1);
            $this->assertStringContainsString('page=osh-publication', (string) $autoRedirect);
            $this->assertSame('no', get_option('osh_auto_publish_new_telegram'));
            $this->assertSame('no', get_option('osh_auto_publish_new_bale'));
        } finally {
            delete_transient('osh_pub_preview_' . get_current_user_id());
            if ($oldAutoTg === '__missing__') {
                delete_option('osh_auto_publish_new_telegram');
            } else {
                update_option('osh_auto_publish_new_telegram', $oldAutoTg, false);
            }
            if ($oldAutoBale === '__missing__') {
                delete_option('osh_auto_publish_new_bale');
            } else {
                update_option('osh_auto_publish_new_bale', $oldAutoBale, false);
            }
            if ($subscriberId > 0) {
                wp_delete_user($subscriberId);
            }
            wp_set_current_user(1);
        }
    }
}
