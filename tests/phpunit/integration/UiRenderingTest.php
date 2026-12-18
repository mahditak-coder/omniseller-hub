<?php

declare(strict_types=1);

namespace OSH\Tests\Integration;

require_once __DIR__ . '/OshIntegrationTestCase.php';

use OSH_Plugin;

/** Phase 9: rendered admin shell exposes RTL, skip link, ARIA landmarks and state components without inline handlers. */
final class UiRenderingTest extends OshIntegrationTestCase
{
    public function test_guide_page_renders_accessible_shell_and_empty_state(): void
    {
        $oldGet = $_GET;
        $_GET = ['page' => 'osh-guide'];
        try {
            ob_start();
            OSH_Plugin::pageGuide();
            $html = (string) ob_get_clean();
        } finally {
            $_GET = $oldGet;
        }

        $this->assertStringContainsString('class="osh-skip-link" href="#osh-main-content"', $html);
        $this->assertStringContainsString('id="osh-main-content" class="osh-main" tabindex="-1"', $html);
        $this->assertStringContainsString('dir="rtl" lang="fa"', $html);
        $this->assertStringContainsString('data-osh-theme-toggle', $html);
        $this->assertStringContainsString('aria-pressed="false"', $html);
        $this->assertStringContainsString('data-osh-guide-search', $html);
        $this->assertStringContainsString('id="osh-empty" class="osh-empty"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertDoesNotMatchRegularExpression('/\son(click|submit|change)\s*=/i', $html);
        $this->assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
    }

    public function test_notice_is_announced_with_live_role_and_escaped(): void
    {
        $oldGet = $_GET;
        $_GET = [
            'page' => 'osh-guide',
            'osh_notice' => rawurlencode('<b>ذخیره شد</b>'),
            'osh_type' => 'success',
        ];
        try {
            ob_start();
            OSH_Plugin::pageGuide();
            $html = (string) ob_get_clean();
        } finally {
            $_GET = $oldGet;
        }

        $this->assertStringContainsString('class="osh-notice success" role="status" aria-live="polite"', $html);
        $this->assertStringContainsString('ذخیره شد', $html);
        $this->assertStringNotContainsString('<b>ذخیره شد</b>', $html);

        $_GET = [
            'page' => 'osh-guide',
            'osh_notice' => 'خطا',
            'osh_type' => 'error',
        ];
        try {
            ob_start();
            OSH_Plugin::pageGuide();
            $html = (string) ob_get_clean();
        } finally {
            $_GET = $oldGet;
        }

        $this->assertStringContainsString('class="osh-notice error" role="alert" aria-live="assertive"', $html);
    }
}
