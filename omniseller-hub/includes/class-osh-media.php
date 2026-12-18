<?php
/**
 * Product photo/video resolution and validation for channel messages.
 *
 * Telegram-compatible Bot APIs accept raster photos only (JPG/PNG/WebP) and
 * direct video files. A product image in another format (for example the SVG
 * placeholders used by some catalogs) must never be sent to sendPhoto; the
 * publisher falls back to a text message instead.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Media
{
    /** MIME map accepted by the messenger photo endpoint. */
    public const PHOTO_MIMES = [
        'jpg|jpeg|jpe' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
    ];

    /** MIME map accepted by the messenger video endpoint. */
    public const VIDEO_MIMES = [
        'mp4|m4v' => 'video/mp4',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
    ];

    /** URL path extensions accepted for a direct video link. */
    public const VIDEO_EXTENSIONS = ['mp4', 'm4v', 'mov', 'webm'];

    /** Explicit extension to MIME map; never guessed from array order. */
    public const VIDEO_EXT_MIMES = [
        'mp4' => 'video/mp4',
        'm4v' => 'video/mp4',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
    ];

    public const META_VIDEO_URL = '_osh_video_url';
    public const META_VIDEO_ID = '_osh_video_id';

    public const MAX_PHOTO_BYTES = 10485760; // 10 MB messenger photo URL upload limit.
    public const MAX_VIDEO_BYTES = 52428800; // 50 MB practical bot URL upload limit.

    public static function modeLabel(string $mode): string
    {
        return [
            'video' => __('ویدیو + کپشن', 'omniseller-hub'),
            'photo' => __('تصویر + کپشن', 'omniseller-hub'),
            'text' => __('فقط متن', 'omniseller-hub'),
        ][$mode] ?? __('فقط متن', 'omniseller-hub');
    }

    /** @return array{ok:bool, id:int, url:string, mime:string, error:string} */
    public static function photoAttachment(int $attachmentId): array
    {
        $fail = static fn (string $error): array => ['ok' => false, 'id' => $attachmentId, 'url' => '', 'mime' => '', 'error' => $error];
        if ($attachmentId < 1) {
            return $fail(__('عکس محصول ثبت نشده است.', 'omniseller-hub'));
        }
        $post = get_post($attachmentId);
        if (!$post || $post->post_type !== 'attachment' || $post->post_status === 'trash') {
            return $fail(__('فایل عکس در کتابخانه رسانه پیدا نشد.', 'omniseller-hub'));
        }
        $mime = (string) get_post_mime_type($attachmentId);
        if (str_contains(strtolower($mime), 'svg')) {
            return $fail(__('عکس محصول SVG است و تلگرام/بله آن را به‌عنوان عکس نمی‌پذیرند؛ عکس JPG، PNG یا WebP جایگزین کن.', 'omniseller-hub'));
        }
        if (!in_array($mime, array_values(self::PHOTO_MIMES), true)) {
            return $fail(__('فرمت عکس محصول پشتیبانی نمی‌شود؛ فقط JPG، PNG یا WebP قابل ارسال است.', 'omniseller-hub'));
        }
        $url = (string) wp_get_attachment_image_url($attachmentId, 'large');
        if ($url === '') {
            $url = (string) wp_get_attachment_url($attachmentId);
        }
        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        if ($url === '' || !in_array($scheme, ['http', 'https'], true)) {
            return $fail(__('نشانی عمومی عکس محصول معتبر نیست.', 'omniseller-hub'));
        }
        return ['ok' => true, 'id' => $attachmentId, 'url' => $url, 'mime' => $mime, 'error' => ''];
    }

    /**
     * Resolves the product featured image without assuming it is deliverable.
     *
     * @return array{ok:bool, id:int, url:string, mime:string, present:bool, error:string}
     */
    public static function photoFor($product): array
    {
        if (!$product instanceof WC_Product) {
            return ['ok' => false, 'id' => 0, 'url' => '', 'mime' => '', 'present' => false, 'error' => __('محصول موجود نیست.', 'omniseller-hub')];
        }
        $imageId = (int) $product->get_image_id();
        if ($imageId < 1) {
            return ['ok' => false, 'id' => 0, 'url' => '', 'mime' => '', 'present' => false, 'error' => ''];
        }
        $photo = self::photoAttachment($imageId);
        $photo['present'] = true;
        return $photo;
    }

    /** @return array{ok:bool, id:int, url:string, mime:string, error:string} */
    public static function videoAttachment(int $attachmentId): array
    {
        $fail = static fn (string $error): array => ['ok' => false, 'id' => $attachmentId, 'url' => '', 'mime' => '', 'error' => $error];
        if ($attachmentId < 1) {
            return $fail(__('ویدیو انتخاب نشده است.', 'omniseller-hub'));
        }
        $post = get_post($attachmentId);
        if (!$post || $post->post_type !== 'attachment' || $post->post_status === 'trash') {
            return $fail(__('فایل ویدیو در کتابخانه رسانه پیدا نشد.', 'omniseller-hub'));
        }
        $mime = (string) get_post_mime_type($attachmentId);
        if (!in_array($mime, array_values(self::VIDEO_MIMES), true)) {
            return $fail(__('فرمت ویدیو پشتیبانی نمی‌شود؛ فقط MP4، M4V، MOV یا WEBM قابل ارسال است.', 'omniseller-hub'));
        }
        $url = (string) wp_get_attachment_url($attachmentId);
        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        if ($url === '' || !in_array($scheme, ['http', 'https'], true)) {
            return $fail(__('نشانی عمومی ویدیو معتبر نیست.', 'omniseller-hub'));
        }
        return ['ok' => true, 'id' => $attachmentId, 'url' => $url, 'mime' => $mime, 'error' => ''];
    }

    /** Accepts only direct video file links, never a video page such as YouTube. */
    public static function validateVideoUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '') {
            return ['ok' => false, 'url' => '', 'error' => __('لینک ویدیو خالی است.', 'omniseller-hub')];
        }
        $clean = esc_url_raw($url, ['http', 'https']);
        $parts = $clean !== '' ? wp_parse_url($clean) : false;
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            return ['ok' => false, 'url' => '', 'error' => __('لینک ویدیو باید با http یا https شروع شود.', 'omniseller-hub')];
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'url' => '', 'error' => __('لینک ویدیو نباید نام کاربری یا رمز داشته باشد.', 'omniseller-hub')];
        }
        $path = (string) ($parts['path'] ?? '');
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
        if (!in_array($extension, self::VIDEO_EXTENSIONS, true)) {
            return ['ok' => false, 'url' => '', 'error' => __('لینک ویدیو باید مستقیم به فایل MP4، M4V، MOV یا WEBM ختم شود (نه صفحه یوتیوب/آپارات).', 'omniseller-hub')];
        }
        return ['ok' => true, 'url' => $clean, 'error' => ''];
    }

    public static function videoMimeForUrl(string $url): string
    {
        $extension = strtolower((string) pathinfo((string) wp_parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        return self::VIDEO_EXT_MIMES[$extension] ?? '';
    }

    /**
     * Video resolution: a stored attachment is authoritative, otherwise a
     * validated direct URL. Saving one clears the other, so both are never set.
     *
     * @return array{ok:bool, id:int, url:string, mime:string, present:bool, error:string}
     */
    public static function videoFor($product): array
    {
        if (!$product instanceof WC_Product) {
            return ['ok' => false, 'id' => 0, 'url' => '', 'mime' => '', 'present' => false, 'error' => __('محصول موجود نیست.', 'omniseller-hub')];
        }
        $productId = (int) $product->get_id();
        $attachmentId = (int) get_post_meta($productId, self::META_VIDEO_ID, true);
        if ($attachmentId > 0) {
            $attachment = self::videoAttachment($attachmentId);
            $attachment['present'] = true;
            return $attachment;
        }
        $url = trim((string) get_post_meta($productId, self::META_VIDEO_URL, true));
        if ($url === '') {
            return ['ok' => false, 'id' => 0, 'url' => '', 'mime' => '', 'present' => false, 'error' => ''];
        }
        $checked = self::validateVideoUrl($url);
        if (!$checked['ok']) {
            return ['ok' => false, 'id' => 0, 'url' => '', 'mime' => '', 'present' => true, 'error' => $checked['error']];
        }
        return ['ok' => true, 'id' => 0, 'url' => $checked['url'], 'mime' => self::videoMimeForUrl($checked['url']), 'present' => true, 'error' => ''];
    }

    /**
     * One source of truth for what a channel message will carry.
     *
     * Video wins when present; otherwise a supported raster photo; otherwise
     * plain text. An invalid media value never blocks the text fallback.
     *
     * @return array{mode:string, has_media:bool, caption_limit:int, photo:array, video:array, warnings:string[], identity:string}
     */
    public static function mediaFor($product): array
    {
        $photo = self::photoFor($product);
        $video = self::videoFor($product);
        $mode = 'text';
        if (!empty($video['ok'])) {
            $mode = 'video';
        } elseif (!empty($photo['ok'])) {
            $mode = 'photo';
        }
        $warnings = [];
        if (!empty($video['present']) && empty($video['ok'])) {
            $warnings[] = __('ویدیو قابل ارسال نیست: ', 'omniseller-hub') . (string) $video['error'];
        }
        if ($mode !== 'video' && !empty($photo['present']) && empty($photo['ok'])) {
            $warnings[] = __('عکس محصول قابل ارسال نیست: ', 'omniseller-hub') . (string) $photo['error'];
        }
        $identity = 'text';
        if ($mode === 'video') {
            $identity = 'video|' . (string) $video['url'];
        } elseif ($mode === 'photo') {
            $identity = 'photo|' . (int) $photo['id'] . '|' . (string) $photo['url'];
        }
        return [
            'mode' => $mode,
            'has_media' => $mode !== 'text',
            'caption_limit' => $mode === 'text' ? OSH_Templates::TEXT_LIMIT : OSH_Templates::CAPTION_LIMIT,
            'photo' => $photo,
            'video' => $video,
            'warnings' => $warnings,
            'identity' => $identity,
        ];
    }

    /** Stable identity of the local media currently selected for the message. */
    public static function identity($product): string
    {
        return self::mediaFor($product)['identity'];
    }

    /**
     * Validates an uploaded photo/video before handing it to the WordPress media library.
     *
     * @param array<string,mixed> $file One entry from $_FILES.
     * @return array{ok:bool, mime:string, ext:string, error:string}
     */
    public static function validateUpload(array $file, string $kind): array
    {
        $isPhoto = $kind === 'photo';
        $fail = static fn (string $error): array => ['ok' => false, 'mime' => '', 'ext' => '', 'error' => $error];
        foreach (['error', 'tmp_name', 'name', 'size', 'type'] as $field) {
            if (array_key_exists($field, $file) && !is_scalar($file[$field])) {
                return $fail(__('فایل انتخاب‌شده معتبر نیست.', 'omniseller-hub'));
            }
        }
        if (!isset($file['error'])) {
            return $fail(__('فایل انتخاب‌شده معتبر نیست.', 'omniseller-hub'));
        }
        $error = (int) $file['error'];
        if ($error === UPLOAD_ERR_NO_FILE) {
            return $fail(__('فایلی انتخاب نشد.', 'omniseller-hub'));
        }
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return $fail(__('حجم فایل از حد مجاز سرور بیشتر است.', 'omniseller-hub'));
        }
        if ($error === UPLOAD_ERR_PARTIAL) {
            return $fail(__('فایل به‌طور کامل بارگذاری نشد؛ دوباره تلاش کن.', 'omniseller-hub'));
        }
        if ($error !== UPLOAD_ERR_OK) {
            return $fail(__('بارگذاری فایل ناموفق بود.', 'omniseller-hub'));
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $name = wp_basename((string) ($file['name'] ?? ''));
        if ($tmp === '' || $name === '' || !is_file($tmp)) {
            return $fail(__('فایل موقت پیدا نشد.', 'omniseller-hub'));
        }
        $size = function_exists('wp_filesize') ? (int) wp_filesize($tmp) : self::fileSize($tmp);
        $limit = $isPhoto ? self::MAX_PHOTO_BYTES : self::MAX_VIDEO_BYTES;
        if ($size <= 0) {
            return $fail(__('فایل خالی است.', 'omniseller-hub'));
        }
        if ($size > $limit) {
            return $fail($isPhoto ? __('حجم عکس نباید بیشتر از ۱۰ مگابایت باشد.', 'omniseller-hub') : __('حجم ویدیو نباید بیشتر از ۵۰ مگابایت باشد.', 'omniseller-hub'));
        }
        if (!function_exists('wp_check_filetype_and_ext')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $mimes = $isPhoto ? self::PHOTO_MIMES : self::VIDEO_MIMES;
        $checked = wp_check_filetype_and_ext($tmp, $name, $mimes);
        $type = (string) ($checked['type'] ?? '');
        $ext = (string) ($checked['ext'] ?? '');
        if ($type === '' || $ext === '' || !in_array($type, array_values($mimes), true)) {
            return $fail($isPhoto
                ? __('فقط عکس JPG، PNG یا WebP پذیرفته می‌شود؛ SVG و سایر فرمت‌ها قابل ارسال نیستند.', 'omniseller-hub')
                : __('فقط ویدیوی MP4، M4V، MOV یا WEBM پذیرفته می‌شود.', 'omniseller-hub'));
        }
        if ($isPhoto) {
            $info = function_exists('wp_getimagesize') ? wp_getimagesize($tmp) : self::imageSize($tmp);
            $allowedTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG];
            if (defined('IMAGETYPE_WEBP')) {
                $allowedTypes[] = IMAGETYPE_WEBP;
            }
            if (!is_array($info) || !in_array((int) $info[2], $allowedTypes, true)) {
                return $fail(__('فایل انتخاب‌شده یک عکس واقعی JPG، PNG یا WebP نیست.', 'omniseller-hub'));
            }
        } elseif (!self::looksLikeVideo($tmp)) {
            return $fail(__('فایل انتخاب‌شده یک ویدیوی واقعی MP4، M4V، MOV یا WEBM نیست.', 'omniseller-hub'));
        }
        return ['ok' => true, 'mime' => $type, 'ext' => $ext, 'error' => ''];
    }

    /** File size without emitting a warning when the file disappeared after validation. */
    private static function fileSize(string $path): int
    {
        if (!is_file($path) || !is_readable($path)) {
            return 0;
        }
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $size = filesize($path);
        } finally {
            restore_error_handler();
        }
        return $size === false ? 0 : (int) $size;
    }

    /** Image metadata without emitting warnings for corrupt or renamed files. */
    private static function imageSize(string $path)
    {
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $info = getimagesize($path);
        } finally {
            restore_error_handler();
        }
        return is_array($info) ? $info : false;
    }

    /** Content sniffing so a renamed non-video file cannot pass extension checks. */
    public static function looksLikeVideo(string $path): bool
    {
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $handle = fopen($path, 'rb');
        } finally {
            restore_error_handler();
        }
        if (!$handle) {
            return false;
        }
        $head = (string) fread($handle, 16);
        fclose($handle);
        if (strlen($head) < 8) {
            return false;
        }
        // WebM/Matroska EBML header.
        if (strncmp($head, "\x1A\x45\xDF\xA3", 4) === 0) {
            return true;
        }
        // ISO base media (MP4/M4V/MOV): size + one of the known top-level atoms.
        $atom = substr($head, 4, 4);
        return in_array($atom, ['ftyp', 'moov', 'mdat', 'wide', 'free', 'skip'], true);
    }

    /**
     * Stores a validated upload through the WordPress media library.
     *
     * @return array{ok:bool, id?:int, error?:string}
     */
    public static function handleUpload(string $field, int $postId, string $kind): array
    {
        $files = $_FILES;
        if (empty($files[$field]) || !is_array($files[$field])) {
            return ['ok' => false, 'error' => __('فایلی انتخاب نشد.', 'omniseller-hub')];
        }
        $file = wp_unslash($files[$field]);
        $check = self::validateUpload($file, $kind);
        if (!$check['ok']) {
            return ['ok' => false, 'error' => $check['error']];
        }
        foreach (['file.php', 'media.php', 'image.php'] as $include) {
            if ($include === 'file.php' && !function_exists('wp_handle_upload')) {
                require_once ABSPATH . 'wp-admin/includes/' . $include;
            } elseif ($include === 'media.php' && !function_exists('media_handle_upload')) {
                require_once ABSPATH . 'wp-admin/includes/' . $include;
            } elseif ($include === 'image.php' && !function_exists('wp_generate_attachment_metadata')) {
                require_once ABSPATH . 'wp-admin/includes/' . $include;
            }
        }
        if (!function_exists('media_handle_upload')) {
            return ['ok' => false, 'error' => __('کتابخانه رسانه وردپرس در دسترس نیست.', 'omniseller-hub')];
        }
        $mimes = $kind === 'photo' ? self::PHOTO_MIMES : self::VIDEO_MIMES;
        $attachmentId = media_handle_upload($field, $postId, [], [
            'test_form' => false,
            'mimes' => $mimes,
            'action' => 'osh_product_media',
        ]);
        if (is_wp_error($attachmentId)) {
            return ['ok' => false, 'error' => __('ذخیره فایل در کتابخانه رسانه ناموفق بود: ', 'omniseller-hub') . sanitize_text_field(mb_substr($attachmentId->get_error_message(), 0, 160))];
        }
        return ['ok' => true, 'id' => (int) $attachmentId];
    }

    /** Identity of the media that is really on the remote message, per channel. */
    public static function remoteIdentityKey(string $channel): string
    {
        return '_osh_remote_media_' . sanitize_key($channel);
    }

    public static function remoteIdentity(int $productId, string $channel): string
    {
        return (string) get_post_meta($productId, self::remoteIdentityKey($channel), true);
    }

    public static function rememberRemoteIdentity(int $productId, string $channel, string $identity): void
    {
        update_post_meta($productId, self::remoteIdentityKey($channel), $identity);
    }

    public static function forgetRemoteIdentity(int $productId, string $channel): void
    {
        delete_post_meta($productId, self::remoteIdentityKey($channel));
    }
}
