<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Phase 10: release packaging, license, documentation, i18n template and release workflow. */
final class PackagingAndReleaseTest extends TestCase
{
    private function repoRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private function pluginRoot(): string
    {
        return $this->repoRoot() . '/omniseller-hub';
    }

    private function headerVersion(): string
    {
        $main = (string) file_get_contents($this->pluginRoot() . '/omniseller-hub.php');
        $this->assertSame(1, preg_match('/^\s*\*\s*Version:\s*(\S+)\s*$/m', $main, $match));
        return $match[1];
    }

    public function test_readme_is_a_current_professional_guide_not_a_wordpress_readme_copy(): void
    {
        $root = $this->repoRoot();
        $readme = (string) file_get_contents($root . '/README.md');
        $version = $this->headerVersion();

        $this->assertStringContainsString($version, $readme);
        $this->assertStringNotContainsString('Stable tag:', $readme);
        $this->assertStringNotContainsString('Contributors:', $readme);

        foreach ([
            '## معرفی',
            '## امکانات',
            '## پیش‌نیازها',
            '## نصب',
            '## پیکربندی',
            '## عیب‌یابی',
            '## سوالات متداول',
            '## مجوز',
            'GPL-2.0-or-later',
        ] as $section) {
            $this->assertStringContainsString($section, $readme, "README is missing: {$section}");
        }

        foreach ([
            'omniseller-hub/docs/USER-GUIDE.md',
            'omniseller-hub/docs/DEVELOPER.md',
            'omniseller-hub/docs/ARCHITECTURE.md',
            'omniseller-hub/docs/KNOWN_LIMITATIONS.md',
            'omniseller-hub/docs/TESTING.md',
            'omniseller-hub/docs/TEST_COVERAGE.md',
            'omniseller-hub/docs/UI-REVIEW.md',
            'omniseller-hub/docs/PERFORMANCE.md',
            'omniseller-hub/SECURITY.md',
            'omniseller-hub/docs/SECURITY_AUDIT.md',
            'omniseller-hub/readme.txt',
            'CHANGELOG.md',
            'LICENSE',
        ] as $relative) {
            $this->assertFileExists($root . '/' . $relative, "README links a missing file: {$relative}");
        }
    }

    public function test_gplv2_license_is_shipped_at_repo_root_and_in_runtime_plugin(): void
    {
        $rootLicense = $this->repoRoot() . '/LICENSE';
        $pluginLicense = $this->pluginRoot() . '/LICENSE';

        $this->assertFileExists($rootLicense);
        $this->assertFileExists($pluginLicense);
        $this->assertSame(
            hash_file('sha256', $rootLicense),
            hash_file('sha256', $pluginLicense),
            'Root and runtime LICENSE must be identical'
        );

        $license = (string) file_get_contents($rootLicense);
        $this->assertStringContainsString('GNU GENERAL PUBLIC LICENSE', $license);
        $this->assertStringContainsString('Version 2, June 1991', $license);
        $this->assertStringContainsString('either version 2 of the License, or', $license);
        $this->assertGreaterThan(17000, strlen($license));

        $readme = (string) file_get_contents($this->pluginRoot() . '/readme.txt');
        $this->assertStringContainsString('License: GPLv2 or later', $readme);
        $this->assertStringContainsString('License URI: https://www.gnu.org/licenses/gpl-2.0.html', $readme);

        $composer = json_decode((string) file_get_contents($this->repoRoot() . '/composer.json'), true);
        $this->assertSame('GPL-2.0-or-later', $composer['license'] ?? null);
    }

    public function test_changelog_readme_and_header_versions_stay_in_sync(): void
    {
        $version = $this->headerVersion();
        $readme = (string) file_get_contents($this->pluginRoot() . '/readme.txt');
        $changelog = (string) file_get_contents($this->repoRoot() . '/CHANGELOG.md');

        $this->assertSame(1, preg_match('/^Stable tag:\s*(\S+)\s*$/m', $readme, $stable));
        $this->assertSame($version, $stable[1]);

        $this->assertSame(1, preg_match('/== Changelog ==\s*\n\s*= ([^=]+?) =/', $readme, $readmeChangelog));
        $this->assertSame($version, $readmeChangelog[1]);

        $this->assertSame(1, preg_match('/== Upgrade Notice ==\s*\n\s*= ([^=]+?) =/', $readme, $upgrade));
        $this->assertSame($version, $upgrade[1]);

        $this->assertSame(1, preg_match('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $changelogVersion));
        $this->assertSame($version, $changelogVersion[1]);
        $this->assertStringContainsString('## [' . $version . ']', $changelog);
        $this->assertStringContainsString('= ' . $version . ' =', $readme);

        $upgrades = (string) file_get_contents($this->pluginRoot() . '/includes/class-osh-upgrades.php');
        $this->assertSame(1, preg_match("/public const VERSION = '([^']+)'/", $upgrades, $schema));
        $this->assertTrue(version_compare($schema[1], $version, '<='));
    }

    public function test_i18n_textdomain_and_pot_template_are_wired(): void
    {
        $root = $this->pluginRoot();
        $main = (string) file_get_contents($root . '/omniseller-hub.php');
        foreach (glob($root . '/includes/*.php') ?: [] as $moduleFile) {
            $main .= "\n" . (string) file_get_contents($moduleFile);
        }
        $potFile = $root . '/languages/omniseller-hub.pot';

        $this->assertStringContainsString('Text Domain: omniseller-hub', $main);
        $this->assertStringContainsString('Domain Path: /languages', $main);
        $this->assertStringContainsString(
            "load_plugin_textdomain('omniseller-hub', false, dirname(plugin_basename(OSH_FILE)) . '/languages');",
            $main
        );
        $this->assertStringContainsString("esc_html__('پرش به محتوای اصلی', 'omniseller-hub')", $main);
        $this->assertStringContainsString("__('خانه', 'omniseller-hub')", $main);

        $this->assertFileExists($potFile);
        $pot = (string) file_get_contents($potFile);
        $version = $this->headerVersion();

        $this->assertStringContainsString('"Project-Id-Version: OmniSeller Hub ' . $version . '\\n"', $pot);
        $this->assertStringContainsString('"X-Domain: omniseller-hub\\n"', $pot);
        $this->assertStringContainsString('msgid "خانه"', $pot);
        $this->assertStringContainsString('msgid "اتوماسیون"', $pot);
        $this->assertStringContainsString('msgid "پرش به محتوای اصلی"', $pot);
        $this->assertStringContainsString('msgid "راهنمای افزونه"', $pot);
        $this->assertGreaterThanOrEqual(40, substr_count($pot, "\nmsgid \""));
    }

    public function test_pot_template_is_up_to_date(): void
    {
        $script = $this->repoRoot() . '/bin/build-pot.php';
        $this->assertFileExists($script);

        if (!function_exists('exec')) {
            $this->markTestSkipped('exec() is disabled; run `php bin/build-pot.php --check` directly.');
        }

        $output = [];
        $exitCode = 1;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --check 2>&1', $output, $exitCode);

        $this->assertSame(0, $exitCode, "POT template is stale:\n" . implode("\n", $output));
        $this->assertStringContainsString('POT file is up to date', implode("\n", $output));
    }

    public function test_build_script_requires_license_pot_and_blocks_dev_artifacts(): void
    {
        $build = (string) file_get_contents($this->repoRoot() . '/bin/build-plugin.sh');

        $this->assertStringContainsString('php omniseller-hub/tests/test-release.php', $build);
        $this->assertStringContainsString('php bin/build-pot.php --check', $build);
        $this->assertStringContainsString('required = ["omniseller-hub.php", "uninstall.php", "readme.txt", "LICENSE"]', $build);
        $this->assertStringContainsString('optional_dirs = ["languages"]', $build);
        $this->assertStringContainsString('name.endswith(".md")', $build);
        $this->assertStringContainsString('/node_modules/', $build);
        $this->assertStringContainsString('"omniseller-hub/LICENSE"', $build);
        $this->assertStringContainsString('"omniseller-hub/languages/omniseller-hub.pot"', $build);
        $this->assertStringContainsString('archive.testzip()', $build);
        $this->assertStringContainsString('sha256', $build);
    }

    public function test_release_workflow_validates_version_checks_package_and_publishes_assets(): void
    {
        $workflowFile = $this->repoRoot() . '/.github/workflows/release.yml';
        $this->assertFileExists($workflowFile);
        $workflow = (string) file_get_contents($workflowFile);

        foreach ([
            'tags:',
            "'v*'",
            'workflow_dispatch:',
            'composer check',
            'sha256sum -c',
            'unzip -t',
            'omniseller-hub/languages/omniseller-hub.pot',
            'omniseller-hub/LICENSE',
            'forbidden_parts',
            'gh release create',
            'contents: write',
            'github.token',
            'GH_TOKEN',
        ] as $needle) {
            $this->assertStringContainsString($needle, $workflow, "release workflow is missing: {$needle}");
        }

        $this->assertStringContainsString('does not match plugin header', $workflow);
        $this->assertStringNotContainsString('Deploy', $workflow);
        $this->assertStringNotContainsString('rsync', $workflow);
    }

    public function test_user_and_developer_guides_cover_required_topics(): void
    {
        $userGuide = (string) file_get_contents($this->pluginRoot() . '/docs/USER-GUIDE.md');
        foreach ([
            'پیش‌نیازها',
            'نصب و فعال‌سازی',
            'اتصال تلگرام و بله',
            'قالب‌های پیام و رسانه',
            'قیمت‌گذاری، موجودی و کمپین',
            'انتشار، همگام‌سازی و رفتار ناموجود',
            'گزارش‌ها و CSV',
            'حذف ایمن و پشتیبان‌گیری',
            'عیب‌یابی',
            'سوالات متداول',
        ] as $topic) {
            $this->assertStringContainsString($topic, $userGuide, "USER-GUIDE is missing: {$topic}");
        }
        $this->assertStringContainsString('NOT TESTED', $userGuide);

        $developerGuide = (string) file_get_contents($this->pluginRoot() . '/docs/DEVELOPER.md');
        foreach ([
            'ساختار مخزن',
            'دستورات رایج',
            'composer check',
            'PHPStan',
            'پایگاه داده و ارتقا',
            'تست‌ها',
            'i18n و فایل POT',
            'ساخت بسته Runtime',
            'نسخه‌گذاری و انتشار',
            'چک‌لیست پیش از انتشار',
            'NOT TESTED',
        ] as $topic) {
            $this->assertStringContainsString($topic, $developerGuide, "DEVELOPER is missing: {$topic}");
        }
    }

    public function test_runtime_package_has_no_development_only_files_inside_selected_directories(): void
    {
        $plugin = $this->pluginRoot();
        foreach (['assets', 'includes', 'languages'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($plugin . '/' . $dir, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                $name = $file->getFilename();
                $this->assertStringStartsNotWith('.', $name, "Hidden runtime file: {$file->getPathname()}");
                $this->assertStringEndsNotWith('.zip', $name);
                $this->assertStringEndsNotWith('.sha256', $name);
                $this->assertStringEndsNotWith('.lock', $name);
            }
        }
        $this->assertFileExists($plugin . '/languages/omniseller-hub.pot');
        $this->assertFileExists($plugin . '/LICENSE');
        $this->assertFileDoesNotExist($plugin . '/tests.php');
    }
}
