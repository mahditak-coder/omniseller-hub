<?php

declare(strict_types=1);

namespace OSH\Tests\Unit;

use OSH_Media;
use OSH_Templates;
use PHPUnit\Framework\TestCase;

final class TemplatesAndMediaTest extends TestCase
{
    public function testSystemTemplatesUseOnlyDeclaredVariables(): void
    {
        $variables = OSH_Templates::variables();
        foreach (['title', 'short_description', 'price', 'stock_status', 'link', 'cta', 'hashtags'] as $required) {
            $this->assertArrayHasKey($required, $variables);
        }
        $defaults = OSH_Templates::defaults();
        $this->assertSame(['standard', 'new', 'sale', 'short'], array_keys($defaults));
        foreach ($defaults as $slug => $default) {
            $this->assertNotSame('', $default['name'], $slug);
            $this->assertNotSame('', $default['body'], $slug);
            $this->assertStringContainsString('{title}', $default['body'], $slug);
            $this->assertStringContainsString('{link}', $default['body'], $slug);
            preg_match_all('/\{([a-z_]+)\}/', $default['body'], $matches);
            foreach ($matches[1] as $token) {
                $this->assertArrayHasKey($token, $variables, "Unknown token {$token} in {$slug}");
            }
        }
    }

    public function testMediaModeLabelsAndFormats(): void
    {
        $this->assertSame('ویدیو + کپشن', OSH_Media::modeLabel('video'));
        $this->assertSame('تصویر + کپشن', OSH_Media::modeLabel('photo'));
        $this->assertSame('فقط متن', OSH_Media::modeLabel('text'));
        $this->assertSame('فقط متن', OSH_Media::modeLabel('unknown'));
        $this->assertSame(['jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'], OSH_Media::PHOTO_MIMES);
        $this->assertSame(['mp4', 'm4v', 'mov', 'webm'], OSH_Media::VIDEO_EXTENSIONS);
        $this->assertSame('image/webp', array_values(OSH_Media::PHOTO_MIMES)[2]);
    }

    public function testVideoHeaderSniffing(): void
    {
        $cases = [
            ['webm', "\x1A\x45\xDF\xA3" . str_repeat("\0", 12), true],
            ['mp4', "\x00\x00\x00\x18ftypmp42" . str_repeat("\0", 4), true],
            ['text', 'not a video file at all', false],
            ['short', "\x1A\x45\xDF\xA3", false],
        ];
        foreach ($cases as [$label, $bytes, $expected]) {
            $path = tempnam(sys_get_temp_dir(), 'osh_video_');
            $this->assertNotFalse($path);
            try {
                file_put_contents($path, $bytes);
                $this->assertSame($expected, OSH_Media::looksLikeVideo($path), $label);
            } finally {
                @unlink($path);
            }
        }
        $this->assertFalse(OSH_Media::looksLikeVideo('/nonexistent/osh-video-file'));
    }

    public function testUploadValidationRejectsArrayShapedFileMetadata(): void
    {
        $base = [
            'error' => UPLOAD_ERR_OK,
            'tmp_name' => '/tmp/osh-upload.png',
            'name' => 'osh-upload.png',
            'size' => 10,
            'type' => 'image/png',
        ];
        $cases = [
            'error' => ['error' => ['x']],
            'tmp_name' => ['tmp_name' => ['/tmp/osh-upload.png']],
            'name' => ['name' => ['osh-upload.png']],
            'size' => ['size' => ['10']],
            'type' => ['type' => ['image/png']],
        ];
        foreach ($cases as $label => $override) {
            $result = OSH_Media::validateUpload(array_merge($base, $override), 'photo');
            $this->assertFalse($result['ok'], 'array-shaped ' . $label . ' must be rejected');
            $this->assertNotSame('', $result['error']);
        }
    }
}
