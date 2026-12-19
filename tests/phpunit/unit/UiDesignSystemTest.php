<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Phase 9: design tokens, shared UI states, RTL, responsive, dark mode and accessibility hooks. */
final class UiDesignSystemTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3) . '/omniseller-hub';
    }

    public function test_design_tokens_and_dark_mode_variants_are_defined(): void
    {
        $css = (string) file_get_contents($this->root() . '/assets/admin.css');

        foreach ([
            '--osh-ink', '--osh-surface', '--osh-line', '--osh-accent', '--osh-bg',
            '--osh-space-1', '--osh-space-4', '--osh-space-8',
            '--osh-text-xs', '--osh-text-base', '--osh-text-xl',
            '--osh-radius', '--osh-radius-lg', '--osh-shadow-sm', '--osh-focus-width',
        ] as $token) {
            $this->assertStringContainsString($token . ':', $css, "missing design token {$token}");
        }
        $this->assertStringContainsString('@media (prefers-color-scheme: dark)', $css);
        $this->assertStringContainsString(':root[data-osh-theme="dark"]', $css);
        $this->assertStringContainsString('color-scheme: dark', $css);
    }

    public function test_shared_empty_loading_error_and_success_states_are_styled(): void
    {
        $css = (string) file_get_contents($this->root() . '/assets/admin.css');

        foreach (['.osh-empty', '.osh-skeleton', '.osh-spinner', '.osh-state', '.osh-state.is-error', '.osh-state.is-warning', '.osh-state.is-success', '.osh-notice.success', '.osh-notice.error', '.osh-progress', '.osh-picker-status'] as $selector) {
            $this->assertStringContainsString($selector, $css, "missing state selector {$selector}");
        }
        $this->assertStringContainsString('@keyframes osh-shimmer', $css);
        $this->assertStringContainsString('@keyframes osh-spin', $css);
    }

    public function test_rtl_responsive_and_accessibility_css_rules_exist(): void
    {
        $css = (string) file_get_contents($this->root() . '/assets/admin.css');

        $this->assertStringContainsString('@media (max-width: 1100px)', $css);
        $this->assertStringContainsString('@media (max-width: 960px)', $css);
        $this->assertStringContainsString('@media (max-width: 700px)', $css);
        $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $css);
        $this->assertStringContainsString('@media (forced-colors: active)', $css);
        $this->assertStringContainsString('inset-inline-start', $css);
        $this->assertStringContainsString('border-inline-start-width', $css);
        $this->assertStringContainsString(':focus-visible', $css);
        $this->assertStringContainsString('.osh-skip-link', $css);
        $this->assertStringContainsString('.osh-sr-only', $css);
        $this->assertStringContainsString('grid-template-columns: repeat(2, minmax(0, 1fr))', $css);
    }

    public function test_markup_has_no_inline_styles_handlers_or_embedded_scripts(): void
    {
        $php = (string) file_get_contents($this->root() . '/omniseller-hub.php');
        foreach (glob($this->root() . '/includes/*.php') ?: [] as $moduleFile) {
            $php .= "\n" . (string) file_get_contents($moduleFile);
        }

        $this->assertStringNotContainsString('style=', $php);
        $this->assertStringNotContainsString('onclick=', $php);
        $this->assertStringNotContainsString('onsubmit=', $php);
        $this->assertStringNotContainsString('onchange=', $php);
        $this->assertStringNotContainsString('<script', $php);
    }

    public function test_accessibility_hooks_and_shared_states_exist_in_markup(): void
    {
        $php = (string) file_get_contents($this->root() . '/omniseller-hub.php');
        foreach (glob($this->root() . '/includes/*.php') ?: [] as $moduleFile) {
            $php .= "\n" . (string) file_get_contents($moduleFile);
        }

        $this->assertStringContainsString('class="osh-skip-link" href="#osh-main-content"', $php);
        $this->assertStringContainsString('id="osh-main-content" class="osh-main" tabindex="-1"', $php);
        $this->assertStringContainsString('aria-current="page"', $php);
        $this->assertStringContainsString('data-osh-theme-toggle aria-pressed="false"', $php);
        $this->assertStringContainsString("aria-live=", $php);
        $this->assertStringContainsString("'alert' : 'status'", $php);
        $this->assertStringContainsString('data-osh-confirm=', $php);
        $this->assertStringContainsString('<progress class="osh-progress"', $php);
        $this->assertStringContainsString('class="osh-empty', $php);
        $this->assertGreaterThanOrEqual(20, substr_count($php, 'osh-empty-row'));
        $this->assertStringContainsString("esc_attr__('جست‌وجوی محصول', 'omniseller-hub')", $php);
        $this->assertStringContainsString('aria-label="<?php echo esc_attr__(\'نتیجه ارسال\', \'omniseller-hub\'); ?>"', $php);
        $this->assertStringContainsString("esc_attr__('شناسه پیام', 'omniseller-hub')", $php);
        $this->assertStringContainsString("esc_attr__('وضعیت سفارش', 'omniseller-hub')", $php);
        $this->assertStringContainsString('data-osh-guide-search', $php);
        $this->assertStringContainsString('adminBodyClass', $php);
    }

    public function test_admin_javascript_drives_theme_confirm_loading_picker_and_guide_states(): void
    {
        $js = (string) file_get_contents($this->root() . '/assets/admin.js');

        foreach ([
            'data-osh-theme-toggle', 'aria-pressed', 'localStorage.setItem(KEY', 'data-osh-confirm',
            'data-osh-submitting', 'aria-busy', 'osh-spinner', 'osh-picker-status', 'is-loading',
            "' is-' + kind", "setStatus('loading')", "setStatus('error'", "setStatus('success'",
            'osh-picker-skeleton', 'data-osh-guide-search', 'osh-empty', 'progress.tagName',
        ] as $marker) {
            $this->assertStringContainsString($marker, $js, "missing admin.js behavior marker {$marker}");
        }
    }
}
