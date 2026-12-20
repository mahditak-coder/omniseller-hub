<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Product completion: full gettext wrapping and complete English catalog. */
final class I18nTest extends TestCase
{
    private function pluginRoot(): string
    {
        return dirname(__DIR__, 3) . '/omniseller-hub';
    }

    /** @return string[] */
    private function potMessages(string $path): array
    {
        $messages = [];
        $current = null;
        $inMsgid = false;
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_starts_with($line, 'msgid "')) {
                if ($current !== null) {
                    $messages[] = $current;
                }
                $current = json_decode(substr($line, 6), true);
                $inMsgid = true;
            } elseif (str_starts_with($line, 'msgstr ')) {
                $inMsgid = false;
            } elseif ($inMsgid && str_starts_with($line, '"')) {
                $current .= json_decode(substr($line, 0, -1), true);
            }
        }
        if ($current !== null) {
            $messages[] = $current;
        }
        return array_values(array_filter($messages, static fn (string $id): bool => $id !== ''));
    }

    /** @return array<string, string> */
    private function poMessages(string $path): array
    {
        $messages = [];
        $current = null;
        $inMsgid = false;
        $msgid = '';
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (str_starts_with($line, 'msgid "')) {
                if ($current !== null && $current !== '' && array_key_exists($current, $messages) === false) {
                    $messages[$current] = '';
                }
                $msgid = json_decode(substr($line, 6), true);
                $current = $msgid;
                $inMsgid = true;
            } elseif (str_starts_with($line, 'msgstr "')) {
                $msgstr = json_decode(substr($line, 7), true);
                if ($current !== null && $current !== '') {
                    $messages[$current] = $msgstr;
                }
                $inMsgid = false;
            } elseif (str_starts_with($line, '"')) {
                $part = json_decode(substr($line, 0, -1), true);
                if ($inMsgid && $current !== null) {
                    $msgid .= $part;
                    $current = $msgid;
                } elseif ($current !== null && isset($messages[$current])) {
                    $messages[$current] .= $part;
                }
            }
        }
        return $messages;
    }

    public function test_english_po_and_mo_cover_every_pot_string_without_persian(): void
    {
        $root = $this->pluginRoot();
        $pot = $this->potMessages($root . '/languages/omniseller-hub.pot');
        $po = $this->poMessages($root . '/languages/omniseller-hub-en_US.po');
        $moPath = $root . '/languages/omniseller-hub-en_US.mo';

        $this->assertGreaterThan(500, count($pot), 'expected a substantial translatable UI catalog');
        $this->assertFileExists($moPath);
        $this->assertGreaterThan(1000, filesize($moPath));

        foreach ($pot as $msgid) {
            $this->assertArrayHasKey($msgid, $po, 'missing English translation for: ' . mb_substr($msgid, 0, 60));
            $this->assertNotSame('', trim($po[$msgid]), 'empty English translation for: ' . mb_substr($msgid, 0, 60));
            $this->assertDoesNotMatchRegularExpression('/[\x{0600}-\x{06FF}]/u', $po[$msgid], 'Persian text left in English translation for: ' . mb_substr($msgid, 0, 60));
        }

        $mo = $this->parseMo($moPath);
        $this->assertSame(0x950412de, $mo['magic']);
        $this->assertArrayHasKey('', $mo['entries'], 'MO header entry must be present');
        $header = $mo['entries'][''];
        $this->assertStringContainsString("Language: en_US\n", $header);
        $this->assertStringContainsString('Content-Type: text/plain; charset=UTF-8', $header);
        $this->assertStringContainsString('Project-Id-Version: OmniSeller Hub ', $header);
        unset($mo['entries']['']);

        $this->assertSame(count($pot), count($mo['entries']), 'MO must contain one entry per POT string');
        foreach ($po as $msgid => $translation) {
            $this->assertArrayHasKey($msgid, $mo['entries'], 'MO missing entry for: ' . mb_substr($msgid, 0, 60));
            $this->assertSame($translation, $mo['entries'][$msgid], 'MO translation differs from PO for: ' . mb_substr($msgid, 0, 60));
        }
    }

    /**
     * Parse a GNU gettext MO file independently and enforce length-excluding-NUL framing.
     *
     * @return array{magic: int, entries: array<string, string>}
     */
    private function parseMo(string $path): array
    {
        $data = (string) file_get_contents($path);
        $this->assertGreaterThanOrEqual(28, strlen($data), 'MO header table is truncated');
        $meta = unpack('Vmagic/Vrevision/Vcount/Vorig/Vtrans/VhashSize/VhashOffset', substr($data, 0, 28));
        $this->assertIsArray($meta);
        $this->assertSame(0, $meta['revision'], 'unsupported MO revision');
        $count = $meta['count'];
        $this->assertGreaterThan(1000, $count);
        $this->assertSame(0, $meta['hashSize'], 'unexpected MO hash table');
        $this->assertSame(28, $meta['orig'], 'MO original table offset is invalid');
        $this->assertSame(28 + (8 * $count), $meta['trans'], 'MO translation table offset is invalid');
        $this->assertGreaterThanOrEqual($meta['trans'] + (8 * $count), $meta['hashOffset'], 'MO hash offset overlaps string data');

        $readTable = function (int $tableOffset) use ($data, $count): array {
            $strings = [];
            for ($i = 0; $i < $count; $i++) {
                $pair = unpack('Vlength/Voffset', substr($data, $tableOffset + ($i * 8), 8));
                $this->assertIsArray($pair);
                $length = $pair['length'];
                $offset = $pair['offset'];
                $this->assertLessThanOrEqual(strlen($data) - 1, $offset, 'MO string offset out of range');
                $this->assertLessThanOrEqual(strlen($data), $offset + $length + 1, 'MO string length out of range');
                $value = substr($data, $offset, $length);
                $this->assertStringNotContainsString("\0", $value, 'MO string length must exclude the trailing NUL');
                $this->assertSame("\0", substr($data, $offset + $length, 1), 'MO strings must be NUL-terminated');
                $strings[] = $value;
            }
            return $strings;
        };

        $originals = $readTable($meta['orig']);
        $translations = $readTable($meta['trans']);
        $entries = [];
        foreach ($originals as $i => $msgid) {
            $this->assertArrayNotHasKey($msgid, $entries, 'duplicate MO msgid: ' . mb_substr($msgid, 0, 60));
            $entries[$msgid] = $translations[$i];
        }
        return ['magic' => $meta['magic'], 'entries' => $entries];
    }

    public function test_all_runtime_persian_strings_are_wrapped_with_gettext(): void
    {
        $root = $this->pluginRoot();
        $files = array_merge(
            [$root . '/omniseller-hub.php', $root . '/uninstall.php'],
            glob($root . '/includes/*.php') ?: []
        );
        $skipTokens = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];
        $functions = ['__', '_e', 'esc_html__', 'esc_attr__', 'esc_html_e', 'esc_attr_e'];
        $unwrapped = [];

        foreach ($files as $file) {
            $tokens = token_get_all((string) file_get_contents($file));
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];
                if (!is_array($token)) {
                    continue;
                }
                $isText = in_array($token[0], [T_INLINE_HTML, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true);
                if (!$isText || !preg_match('/[\x{0600}-\x{06FF}]/u', $token[1])) {
                    continue;
                }
                $inside = false;
                if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $k = $i - 1;
                    while ($k >= 0 && is_array($tokens[$k]) && in_array($tokens[$k][0], $skipTokens, true)) {
                        $k--;
                    }
                    if ($k >= 0 && $tokens[$k] === '(') {
                        $k--;
                        while ($k >= 0 && is_array($tokens[$k]) && in_array($tokens[$k][0], $skipTokens, true)) {
                            $k--;
                        }
                        if ($k >= 0 && is_array($tokens[$k]) && $tokens[$k][0] === T_STRING && in_array($tokens[$k][1], $functions, true)) {
                            $inside = true;
                        }
                    }
                }
                if (!$inside) {
                    $unwrapped[] = basename($file) . ':' . $token[2] . ' ' . mb_substr(str_replace("\n", ' ', $token[1]), 0, 60);
                }
            }
        }

        $this->assertSame([], $unwrapped, 'Persian UI strings must go through gettext with the plugin domain');
    }

    public function test_admin_javascript_uses_localized_strings_and_independent_locale_is_wired(): void
    {
        $root = $this->pluginRoot();
        $js = (string) file_get_contents($root . '/assets/admin.js');
        $main = (string) file_get_contents($root . '/omniseller-hub.php');
        foreach (glob($root . '/includes/*.php') ?: [] as $moduleFile) {
            $main .= "\n" . (string) file_get_contents($moduleFile);
        }

        $this->assertDoesNotMatchRegularExpression('/[\x{0600}-\x{06FF}]/u', $js, 'admin.js must not hardcode Persian UI strings');
        $this->assertStringContainsString('OSH_L10N', $js);
        $this->assertStringContainsString("get_option('osh_locale', 'fa_IR')", $main);
        $this->assertStringContainsString('function loadTranslations', $main);
        $this->assertStringContainsString('function isPluginRtl', $main);
        $this->assertStringContainsString("'languages/omniseller-hub-' . \$locale . '.mo'", $main);
        $this->assertStringContainsString("wp_localize_script('osh-admin-js', 'OSH_L10N'", $main);
        $this->assertStringContainsString('osh_plugin_locale', $main);
        $this->assertStringContainsString("dir=\"' . (OSH_Plugin::isPluginRtl() ? 'rtl' : 'ltr')", $main);
    }
}
