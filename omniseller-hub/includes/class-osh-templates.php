<?php
/**
 * Editable, channel-aware publication templates.
 *
 * A template is plain text with a small allowlist of product variables. It is
 * rendered server-side from real WooCommerce data; no PHP, HTML, shortcode or
 * remote AI service is involved.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Templates
{
    public const TABLE = 'templates';
    public const CHANNELS = ['telegram', 'bale'];
    public const MAX_BODY = 4000;
    public const CAPTION_LIMIT = 1024;
    public const TEXT_LIMIT = 4096;

    /** Variables the renderer understands. Unknown tokens block publication. */
    public static function variables(): array
    {
        return [
            'title' => __('عنوان محصول', 'omniseller-hub'),
            'short_description' => __('توضیح کوتاه محصول', 'omniseller-hub'),
            'description' => __('توضیح کامل محصول', 'omniseller-hub'),
            'price' => __('قیمت نهایی انتشار (قیمت کمپین یا قیمت اختصاصی کانال؛ در نبود آن‌ها قیمت مؤثر سایت)', 'omniseller-hub'),
            'price_source' => __('منبع قیمت نهایی (کمپین، کانال یا قیمت مؤثر سایت)', 'omniseller-hub'),
            'regular_price' => __('قیمت پیش از تخفیف، فقط اگر تخفیف معتبر باشد', 'omniseller-hub'),
            'discount_percent' => __('درصد تخفیف معتبر', 'omniseller-hub'),
            'stock_status' => __('وضعیت موجودی', 'omniseller-hub'),
            'sku' => __('کد کالا (SKU)', 'omniseller-hub'),
            'categories' => __('دسته‌بندی‌ها', 'omniseller-hub'),
            'brand' => __('برند، در صورت ثبت‌شدن', 'omniseller-hub'),
            'attributes' => __('همه ویژگی‌های ثبت‌شده محصول', 'omniseller-hub'),
            'attribute:slug' => __('یک ویژگی مشخص؛ مثال: {attribute:pa_size}', 'omniseller-hub'),
            'link' => __('لینک مستقیم صفحه محصول همراه ردیابی منبع', 'omniseller-hub'),
            'shop_name' => __('نام فروشگاه', 'omniseller-hub'),
            'cta' => __('متن دعوت به خرید', 'omniseller-hub'),
            'hashtags' => __('هشتگ دسته‌بندی و برند', 'omniseller-hub'),
            'campaign_name' => __('نام کمپین فعال مرتبط', 'omniseller-hub'),
            'campaign_end' => __('تاریخ پایان کمپین فعال', 'omniseller-hub'),
        ];
    }

    /** Built-in templates. System templates can be edited and restored, never deleted. */
    public static function defaults(): array
    {
        return [
            'standard' => [
                'name' => __('معرفی استاندارد محصول', 'omniseller-hub'),
                'body' => __('✨ {title}

{short_description}

💳 قیمت: {price}
📦 وضعیت: {stock_status}
🏷 دسته: {categories}
🔖 کد: {sku}

{cta}
🔗 {link}

{hashtags}', 'omniseller-hub'),
            ],
            'new' => [
                'name' => __('معرفی محصول جدید', 'omniseller-hub'),
                'body' => __('🆕 تازه رسید: {title}

{short_description}

💳 قیمت: {price}
📦 وضعیت: {stock_status}
{attributes}

{cta}
🔗 {link}

{hashtags}', 'omniseller-hub'),
            ],
            'sale' => [
                'name' => __('معرفی محصول تخفیف‌دار یا کمپینی', 'omniseller-hub'),
                'body' => __('🔥 پیشنهاد ویژه: {title}

{short_description}

💳 قیمت با تخفیف: {price}
🏷 قیمت قبلی: {regular_price}
📉 تخفیف: {discount_percent}٪
📦 وضعیت: {stock_status}
🎯 کمپین: {campaign_name}
⏳ پایان: {campaign_end}

{cta}
🔗 {link}

{hashtags}', 'omniseller-hub'),
            ],
            'short' => [
                'name' => __('معرفی کوتاه و تبلیغاتی', 'omniseller-hub'),
                'body' => __("⚡ {title}\n💳 {price} · {stock_status}\n\n{cta}\n🔗 {link}", 'omniseller-hub'),
            ],
        ];
    }

    public static function table(): string
    {
        return OSH_Plugin::table(self::TABLE);
    }

    /** Creates missing system templates without overwriting edited ones. */
    public static function ensureDefaults(): void
    {
        global $wpdb;
        $table = self::table();
        $now = current_time('mysql');
        foreach (self::defaults() as $slug => $default) {
            $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE slug = %s AND channel_key = ''", $slug));
            if ($exists) {
                continue;
            }
            $wpdb->insert($table, [
                'slug' => $slug,
                'name' => $default['name'],
                'channel_key' => '',
                'body' => $default['body'],
                'is_system' => 1,
                'is_active' => 1,
                'options' => '',
                'created_at' => $now,
                'updated_at' => $now,
            ], ['%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s']);
        }
        foreach (self::CHANNELS as $channel) {
            $current = (int) get_option('osh_template_default_' . $channel, 0);
            if ($current > 0 && self::get($current)) {
                continue;
            }
            $standard = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE slug = %s AND channel_key = ''", 'standard'));
            if ($standard) {
                update_option('osh_template_default_' . $channel, (int) $standard->id, false);
            }
        }
    }

    /** @return object[] */
    public static function all(bool $activeOnly = false): array
    {
        global $wpdb;
        $where = $activeOnly ? ' WHERE is_active = 1' : '';
        return $wpdb->get_results('SELECT * FROM ' . self::table() . $where . ' ORDER BY is_system DESC, id ASC') ?: [];
    }

    public static function get(int $id): ?object
    {
        global $wpdb;
        if ($id < 1) {
            return null;
        }
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id)) ?: null;
    }

    public static function bySlug(string $slug, string $channel = ''): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . self::table() . " WHERE slug = %s AND (channel_key = %s OR channel_key = '') ORDER BY channel_key = %s DESC, id ASC LIMIT 1",
            $slug,
            $channel,
            $channel
        ));
        return $row ?: null;
    }

    /** Active templates that may be used for a channel (shared + channel-specific). */
    public static function forChannel(string $channel, bool $activeOnly = true): array
    {
        $rows = [];
        foreach (self::all($activeOnly) as $row) {
            if ($row->channel_key === '' || $row->channel_key === $channel) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    public static function defaultFor(string $channel): ?object
    {
        $id = (int) get_option('osh_template_default_' . $channel, 0);
        $template = $id > 0 ? self::get($id) : null;
        if ($template && (int) $template->is_active === 1 && ($template->channel_key === '' || $template->channel_key === $channel)) {
            return $template;
        }
        $fallback = self::bySlug('standard', $channel);
        return ($fallback && (int) $fallback->is_active === 1) ? $fallback : null;
    }

    /** Resolves the template for one product without changing channel defaults. */
    public static function forProduct(int $productId, string $channel, int $explicitId = 0): array
    {
        $warnings = [];
        if ($explicitId > 0) {
            $template = self::get($explicitId);
            if ($template && (int) $template->is_active === 1 && ($template->channel_key === '' || $template->channel_key === $channel)) {
                return [$template, $warnings];
            }
            $warnings[] = __('قالب انتخاب‌شده برای این کانال معتبر یا فعال نیست؛ قالب پیش‌فرض استفاده شد.', 'omniseller-hub');
        }
        $productTemplate = (int) get_post_meta($productId, '_osh_template_' . $channel, true);
        if ($productTemplate > 0) {
            $template = self::get($productTemplate);
            if ($template && (int) $template->is_active === 1 && ($template->channel_key === '' || $template->channel_key === $channel)) {
                return [$template, $warnings];
            }
            $warnings[] = __('قالب ذخیره‌شده این محصول معتبر نیست؛ قالب پیش‌فرض کانال استفاده شد.', 'omniseller-hub');
        }
        $template = self::defaultFor($channel);
        if (!$template) {
            $warnings[] = __('هیچ قالب فعالی برای این کانال پیدا نشد.', 'omniseller-hub');
        }
        return [$template, $warnings];
    }

    /** @return array{ok:bool, id?:int, error?:string} */
    public static function save(array $data): array
    {
        global $wpdb;
        $id = (int) ($data['id'] ?? 0);
        $name = sanitize_text_field(wp_unslash((string) ($data['name'] ?? '')));
        $channel = sanitize_key((string) ($data['channel_key'] ?? ''));
        $body = self::sanitizeBody((string) ($data['body'] ?? ''));
        $active = !empty($data['is_active']) ? 1 : 0;
        if ($name === '') {
            return ['ok' => false, 'error' => __('نام قالب الزامی است.', 'omniseller-hub')];
        }
        if ($body === '') {
            return ['ok' => false, 'error' => __('متن قالب خالی است.', 'omniseller-hub')];
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            return ['ok' => false, 'error' => __('متن قالب بیش از حد مجاز (', 'omniseller-hub') . self::MAX_BODY . __(' کاراکتر) است.', 'omniseller-hub')];
        }
        if ($channel !== '' && !in_array($channel, self::CHANNELS, true)) {
            return ['ok' => false, 'error' => __('کانال قالب نامعتبر است.', 'omniseller-hub')];
        }
        $now = current_time('mysql');
        if ($id > 0) {
            $existing = self::get($id);
            if (!$existing) {
                return ['ok' => false, 'error' => __('قالب پیدا نشد.', 'omniseller-hub')];
            }
            $updated = $wpdb->update(self::table(), [
                'name' => $name,
                'channel_key' => $channel,
                'body' => $body,
                'is_active' => $active,
                'updated_at' => $now,
            ], ['id' => $id], ['%s', '%s', '%s', '%d', '%s'], ['%d']);
            if ($updated === false) {
                return ['ok' => false, 'error' => __('ذخیره قالب ناموفق بود.', 'omniseller-hub')];
            }
            return ['ok' => true, 'id' => $id];
        }
        $slug = 'custom-' . strtolower(wp_generate_password(8, false));
        $inserted = $wpdb->insert(self::table(), [
            'slug' => $slug,
            'name' => $name,
            'channel_key' => $channel,
            'body' => $body,
            'is_system' => 0,
            'is_active' => $active,
            'options' => '',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s']);
        if (!$inserted) {
            return ['ok' => false, 'error' => __('ساخت قالب ناموفق بود.', 'omniseller-hub')];
        }
        return ['ok' => true, 'id' => (int) $wpdb->insert_id];
    }

    /** System templates are never deleted; custom templates may be removed. */
    public static function delete(int $id): array
    {
        global $wpdb;
        $template = self::get($id);
        if (!$template) {
            return ['ok' => false, 'error' => __('قالب پیدا نشد.', 'omniseller-hub')];
        }
        if ((int) $template->is_system === 1) {
            return ['ok' => false, 'error' => __('قالب پیش‌فرض سیستمی حذف نمی‌شود؛ می‌توانید آن را ویرایش یا به حالت اولیه بازگردانید.', 'omniseller-hub')];
        }
        $wpdb->delete(self::table(), ['id' => $id], ['%d']);
        foreach (self::CHANNELS as $channel) {
            if ((int) get_option('osh_template_default_' . $channel, 0) === $id) {
                $standard = self::bySlug('standard', $channel);
                update_option('osh_template_default_' . $channel, ($standard && (int) $standard->is_active === 1) ? (int) $standard->id : 0, false);
            }
        }
        return ['ok' => true];
    }

    public static function duplicate(int $id): array
    {
        $template = self::get($id);
        if (!$template) {
            return ['ok' => false, 'error' => __('قالب پیدا نشد.', 'omniseller-hub')];
        }
        return self::save([
            'name' => $template->name . __(' (کپی)', 'omniseller-hub'),
            'channel_key' => $template->channel_key,
            'body' => $template->body,
            'is_active' => 1,
        ]);
    }

    /** Resets every system template to the shipped body; custom templates are untouched. */
    public static function restoreDefaults(): int
    {
        global $wpdb;
        $restored = 0;
        $now = current_time('mysql');
        foreach (self::defaults() as $slug => $default) {
            $existing = $wpdb->get_row($wpdb->prepare("SELECT id FROM " . self::table() . " WHERE slug = %s AND channel_key = ''", $slug));
            if ($existing) {
                $wpdb->update(self::table(), ['name' => $default['name'], 'body' => $default['body'], 'is_active' => 1, 'updated_at' => $now], ['id' => (int) $existing->id], ['%s', '%s', '%d', '%s'], ['%d']);
            } else {
                $wpdb->insert(self::table(), ['slug' => $slug, 'name' => $default['name'], 'channel_key' => '', 'body' => $default['body'], 'is_system' => 1, 'is_active' => 1, 'options' => '', 'created_at' => $now, 'updated_at' => $now], ['%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s']);
            }
            $restored++;
        }
        self::ensureDefaults();
        return $restored;
    }

    public static function setDefault(int $id, string $channel): array
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            return ['ok' => false, 'error' => __('کانال نامعتبر است.', 'omniseller-hub')];
        }
        $template = self::get($id);
        if (!$template || (int) $template->is_active !== 1) {
            return ['ok' => false, 'error' => __('قالب پیدا نشد یا غیرفعال است.', 'omniseller-hub')];
        }
        if ($template->channel_key !== '' && $template->channel_key !== $channel) {
            return ['ok' => false, 'error' => __('این قالب برای کانال دیگری ساخته شده است.', 'omniseller-hub')];
        }
        update_option('osh_template_default_' . $channel, $id, false);
        return ['ok' => true];
    }

    /** Plain text only: strips tags, shortcodes and control characters. */
    public static function sanitizeBody(string $body): string
    {
        $body = strip_shortcodes($body);
        $body = wp_strip_all_tags($body);
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body) ?? '';
        return trim($body);
    }

    /**
     * Renders a template from real product data.
     *
     * @return array{ok:bool, text:string, warnings:string[], unknown:string[], omitted:string[], length:int, limit:int, mode:string}
     */
    public static function render(?object $template, $product, string $channel, array $options = []): array
    {
        $media = is_array($options['media'] ?? null) ? $options['media'] : null;
        $mode = (string) ($media['mode'] ?? (!empty($options['has_image']) ? 'photo' : 'text'));
        if (!in_array($mode, ['text', 'photo', 'video'], true)) {
            $mode = 'text';
        }
        $limit = (int) ($media['caption_limit'] ?? ($mode === 'text' ? self::TEXT_LIMIT : self::CAPTION_LIMIT));
        $empty = ['ok' => false, 'text' => '', 'warnings' => [], 'unknown' => [], 'omitted' => [], 'length' => 0, 'limit' => $limit, 'mode' => $mode, 'media' => $media];
        if (!$template || !$product instanceof WC_Product) {
            $empty['warnings'][] = __('قالب یا محصول برای ساخت پیام موجود نیست.', 'omniseller-hub');
            return $empty;
        }
        $omit = array_values(array_filter(array_map('strval', (array) ($options['omit'] ?? []))));
        $built = self::values($product, $channel, $omit);
        $unknown = self::unknownTokens((string) $template->body);
        $text = self::renderText((string) $template->body, $built['values'], $unknown);
        $warnings = array_merge(
            $built['warnings'],
            $media ? (array) ($media['warnings'] ?? []) : [],
            $unknown ? [__('متغیر ناشناخته: ', 'omniseller-hub') . implode(__('، ', 'omniseller-hub'), array_map(static fn ($token) => '{' . $token . '}', $unknown))] : []
        );
        return [
            'ok' => $text !== '' && !$unknown,
            'text' => $text,
            'warnings' => $warnings,
            'unknown' => $unknown,
            'omitted' => $omit,
            'length' => mb_strlen($text),
            'limit' => $limit,
            'mode' => $mode,
            'media' => $media,
            'link' => (string) ($built['values']['link'] ?? ''),
            'price_source' => (string) ($built['values']['price_source'] ?? ''),
        ];
    }

    /**
     * Renders and, if needed, removes optional sections in a fixed order so the
     * result fits the real API limit. It never cuts a sentence silently.
     *
     * @return array{ok:bool, text:string, warnings:string[], unknown:string[], omitted:string[], length:int, limit:int, mode:string, error?:string}
     */
    public static function renderFitted(?object $template, $product, string $channel, array $options = []): array
    {
        $media = is_array($options['media'] ?? null) ? $options['media'] : null;
        $mode = (string) ($media['mode'] ?? (!empty($options['has_image']) ? 'photo' : 'text'));
        $renderOptions = ['has_image' => $mode !== 'text'];
        if ($media) {
            $renderOptions['media'] = $media;
        }
        $attempts = [
            [],
            ['description'],
            ['description', 'attributes'],
            ['description', 'attributes', 'short_description'],
            ['description', 'attributes', 'short_description', 'hashtags'],
            ['description', 'attributes', 'short_description', 'hashtags', 'campaign_name', 'campaign_end'],
        ];
        $last = null;
        foreach ($attempts as $omit) {
            $result = self::render($template, $product, $channel, $renderOptions + ['omit' => $omit]);
            $last = $result;
            if (!empty($result['unknown'])) {
                $result['ok'] = false;
                $result['error'] = __('متغیرهای ناشناخته در قالب: ', 'omniseller-hub') . implode(__('، ', 'omniseller-hub'), array_map(static fn ($token) => '{' . $token . '}', $result['unknown']));
                return $result;
            }
            if ((string) $result['text'] === '') {
                $result['ok'] = false;
                $result['error'] = __('قالب پس از حذف داده‌های خالی، متنی برای انتشار ندارد.', 'omniseller-hub');
                return $result;
            }
            if ($result['ok'] && $result['length'] <= $result['limit']) {
                return $result;
            }
        }
        $result = $last ?: self::render($template, $product, $channel, $renderOptions);
        $result['ok'] = false;
        $result['error'] = __('متن پیام از محدودیت ', 'omniseller-hub') . $result['limit'] . __(' کاراکتری این کانال بیشتر است؛ قالب را کوتاه‌تر کنید.', 'omniseller-hub');
        return $result;
    }

    /** Convenience wrapper used by the connector and legacy callers. */
    public static function renderForProduct($product, string $channel, int $templateId = 0, string $override = '', bool $useStoredCaption = true): array
    {
        if (!$product instanceof WC_Product) {
            return ['ok' => false, 'text' => '', 'warnings' => [__('محصول موجود نیست.', 'omniseller-hub')], 'unknown' => [], 'omitted' => [], 'length' => 0, 'limit' => self::CAPTION_LIMIT, 'mode' => 'text', 'media' => null, 'error' => __('محصول موجود نیست.', 'omniseller-hub')];
        }
        $media = OSH_Media::mediaFor($product);
        $mode = (string) $media['mode'];
        $limit = (int) $media['caption_limit'];
        if ($override === '' && $useStoredCaption) {
            $stored = (string) get_post_meta((int) $product->get_id(), '_osh_caption_' . $channel, true);
            if ($stored !== '') {
                $override = $stored;
            }
        }
        if ($override !== '') {
            $text = self::cleanLines(self::sanitizeBody($override));
            $hasLink = (bool) preg_match('#https?://#iu', $text);
            $ok = $text !== '' && $hasLink && mb_strlen($text) <= $limit;
            $error = '';
            if (!$ok) {
                $error = $text === ''
                    ? __('متن دستی خالی است.', 'omniseller-hub')
                    : (!$hasLink ? __('متن دستی لینک محصول ندارد؛ انتشار متوقف شد.', 'omniseller-hub') : __('متن دستی از محدودیت ', 'omniseller-hub') . $limit . __(' کاراکتر بیشتر است.', 'omniseller-hub'));
            }
            return [
                'ok' => $ok,
                'text' => $text,
                'warnings' => array_merge($media['warnings'], $ok ? [] : [$error]),
                'unknown' => [],
                'omitted' => [],
                'length' => mb_strlen($text),
                'limit' => $limit,
                'mode' => $mode,
                'media' => $media,
                'link' => self::linkFor($product, $channel),
                'price_source' => '',
                'error' => $error,
            ];
        }
        [$template, $warnings] = self::forProduct((int) $product->get_id(), $channel, $templateId);
        $result = self::renderFitted($template, $product, $channel, ['media' => $media]);
        $result['warnings'] = array_merge($warnings, $result['warnings']);
        return $result;
    }

    /** @return array{values:array<string,string>, warnings:string[]} */
    private static function values($product, string $channel, array $omit): array
    {
        $warnings = [];
        $parent = $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : $product;
        $parent = $parent instanceof WC_Product ? $parent : $product;
        $priceInfo = OSH_Admin_Products::effectivePriceInfo($product, $channel);
        $price = !empty($priceInfo['ok']) ? (float) $priceInfo['min'] : null;
        if ($price === null) {
            $reason = (string) ($priceInfo['reason'] ?? '');
            $warnings[] = $reason !== '' ? $reason : __('قیمت معتبری برای انتشار این محصول تنظیم نشده است.', 'omniseller-hub');
        }
        $regularValue = $priceInfo['regular'] ?? null;
        $regular = $regularValue !== null ? (float) $regularValue : null;
        $discount = ($regular !== null && $price !== null && $regular > 0 && $price > 0 && $price < $regular)
            ? (string) (int) round((($regular - $price) / $regular) * 100)
            : '';
        $priceText = !empty($priceInfo['ok']) ? (string) $priceInfo['formatted'] : '';
        $short = self::plain((string) $product->get_short_description());
        if ($short === '') {
            $short = self::plain((string) $product->get_description());
        }
        $categories = self::termNames((int) $parent->get_id(), 'product_cat', 3);
        $brand = self::brand($parent);
        $attributes = self::attributeLines($product);
        $campaign = self::campaignFor((int) $parent->get_id(), $channel);
        $hashtags = self::hashtags($categories, $brand);
        $format = static fn ($value) => html_entity_decode(wp_strip_all_tags(wc_price((float) $value)), ENT_QUOTES, 'UTF-8');
        $values = [
            'title' => trim((string) $product->get_name()),
            'short_description' => $short,
            'description' => self::plain((string) $product->get_description()),
            'price' => $priceText,
            'price_source' => !empty($priceInfo['ok']) ? (string) $priceInfo['label'] : '',
            'regular_price' => $regular === null ? '' : $format($regular),
            'discount_percent' => $discount,
            'stock_status' => $product->is_in_stock() ? __('موجود', 'omniseller-hub') : __('ناموجود', 'omniseller-hub'),
            'sku' => trim((string) $product->get_sku()),
            'categories' => implode(__('، ', 'omniseller-hub'), $categories),
            'brand' => $brand,
            'attributes' => implode("\n", $attributes),
            'link' => OSH_Tracking::link($parent, $channel, ['campaign' => $campaign ? (int) $campaign->id : 0]),
            'shop_name' => (string) get_bloginfo('name'),
            'cta' => (string) get_option('osh_template_cta', __('برای مشاهده جزئیات و ثبت سفارش، وارد سایت شوید:', 'omniseller-hub')),
            'hashtags' => $hashtags,
            'campaign_name' => $campaign ? (string) $campaign->name : '',
            'campaign_end' => $campaign ? OSH_Utils::jdate((string) $campaign->end_at, false) : '',
        ];
        // Dynamic {attribute:slug} tokens.
        foreach (self::attributeMap($product) as $slug => $value) {
            $values['attribute:' . $slug] = $value;
        }
        foreach ($omit as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = '';
            }
        }
        return ['values' => $values, 'warnings' => $warnings];
    }

    /** Real product permalink with channel attribution, used for links and buttons. */
    public static function linkFor($product, string $channel): string
    {
        if (!$product instanceof WC_Product) {
            return '';
        }
        $parent = $product->get_parent_id() ? wc_get_product($product->get_parent_id()) : $product;
        $parent = $parent instanceof WC_Product ? $parent : $product;
        $campaign = self::campaignFor((int) $parent->get_id(), $channel);
        return OSH_Tracking::link($parent, $channel, ['campaign' => $campaign ? (int) $campaign->id : 0]);
    }

    private static function attributeMap($product): array
    {
        $map = [];
        $attributes = $product->get_attributes();
        if (!$attributes && $product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());
            $attributes = $parent ? $parent->get_attributes() : [];
        }
        foreach ((array) $attributes as $attribute) {
            if (!is_object($attribute) || !method_exists($attribute, 'get_name')) {
                continue;
            }
            $name = (string) $attribute->get_name();
            $values = self::attributeValues($product, $attribute);
            if ($values) {
                $map[$name] = implode(__('، ', 'omniseller-hub'), $values);
            }
        }
        foreach ($product->get_attributes() as $name => $value) {
            if (is_string($value) && $value !== '') {
                $map[(string) $name] = $value;
            }
        }
        return $map;
    }

    private static function attributeLines($product): array
    {
        $lines = [];
        $attributes = $product->get_attributes();
        if (!$attributes && $product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());
            $attributes = $parent ? $parent->get_attributes() : [];
        }
        foreach ((array) $attributes as $attribute) {
            if (!is_object($attribute) || !method_exists($attribute, 'get_name')) {
                continue;
            }
            if (method_exists($attribute, 'get_visible') && !$attribute->get_visible()) {
                continue;
            }
            $values = self::attributeValues($product, $attribute);
            if (!$values) {
                continue;
            }
            $label = wc_attribute_label((string) $attribute->get_name(), $product);
            $lines[] = '• ' . $label . ': ' . implode(__('، ', 'omniseller-hub'), $values);
            if (count($lines) >= 6) {
                break;
            }
        }
        return $lines;
    }

    private static function attributeValues($product, $attribute): array
    {
        $name = (string) $attribute->get_name();
        if (method_exists($attribute, 'is_taxonomy') && $attribute->is_taxonomy()) {
            $terms = wc_get_product_terms((int) ($product->get_parent_id() ?: $product->get_id()), $name, ['fields' => 'names']);
            return array_values(array_filter(array_map('strval', (array) $terms)));
        }
        return array_values(array_filter(array_map('strval', (array) $attribute->get_options())));
    }

    private static function brand($product): string
    {
        foreach (['product_brand', 'pa_brand'] as $taxonomy) {
            if (taxonomy_exists($taxonomy)) {
                $names = wp_get_post_terms((int) $product->get_id(), $taxonomy, ['fields' => 'names']);
                if (!is_wp_error($names) && $names) {
                    return (string) $names[0];
                }
            }
        }
        $meta = (string) $product->get_meta('_brand');
        return trim($meta);
    }

    private static function termNames(int $productId, string $taxonomy, int $limit): array
    {
        $names = wp_get_post_terms($productId, $taxonomy, ['fields' => 'names']);
        if (is_wp_error($names) || !$names) {
            return [];
        }
        return array_slice(array_map('strval', $names), 0, max(1, $limit));
    }

    private static function hashtags(array $categories, string $brand): string
    {
        $tags = [];
        foreach (array_merge($categories, $brand !== '' ? [$brand] : []) as $name) {
            $tag = preg_replace('/[^\p{L}\p{N}_]+/u', '_', trim($name)) ?? '';
            $tag = trim($tag, '_');
            if ($tag !== '') {
                $tags[] = '#' . $tag;
            }
        }
        return implode(' ', array_slice(array_unique($tags), 0, 5));
    }

    /** Latest running campaign that really covers this product and channel. */
    private static function campaignFor(int $productId, string $channel): ?object
    {
        global $wpdb;
        $now = current_time('mysql');
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table('campaigns') . " WHERE status IN ('ACTIVE','running') AND start_at <= %s AND end_at >= %s AND channels LIKE %s ORDER BY id DESC",
            $now,
            $now,
            '%' . $wpdb->esc_like($channel) . '%'
        ));
        foreach ((array) $rows as $row) {
            $channels = array_map('trim', explode(',', (string) $row->channels));
            if (!in_array($channel, $channels, true)) {
                continue;
            }
            $direct = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . OSH_Plugin::table('campaign_products') . ' WHERE campaign_id = %d AND (product_id = %d OR product_id = %d)', (int) $row->id, $productId, (int) (wp_get_post_parent_id($productId) ?: $productId)));
            if ($direct > 0) {
                return $row;
            }
            $categoryIds = OSH_Campaigns::categoryIds($row);
            if (!$categoryIds) {
                return $row;
            }
            $terms = wp_get_post_terms($productId, 'product_cat', ['fields' => 'ids']);
            if (!is_wp_error($terms) && (bool) array_intersect($categoryIds, array_map('intval', $terms))) {
                return $row;
            }
        }
        return null;
    }

    private static function plain(string $html): string
    {
        $text = wp_strip_all_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }

    /** @return string[] */
    private static function unknownTokens(string $body): array
    {
        $known = array_keys(self::variables());
        $known = array_map(static fn ($key) => str_starts_with($key, 'attribute:') ? 'attribute:' : $key, $known);
        preg_match_all('/\{([^{}\s]+)\}/u', $body, $matches);
        $unknown = [];
        foreach ((array) ($matches[1] ?? []) as $token) {
            $token = (string) $token;
            $base = str_starts_with($token, 'attribute:') ? 'attribute:' : $token;
            if (!in_array($base, $known, true)) {
                $unknown[] = $token;
            }
        }
        return array_values(array_unique($unknown));
    }

    private static function substitute(string $body, array $values, array $unknown): string
    {
        return preg_replace_callback('/\{([^{}\s]+)\}/u', static function ($match) use ($values, $unknown) {
            $token = (string) $match[1];
            if (in_array($token, $unknown, true)) {
                return '';
            }
            return array_key_exists($token, $values) ? (string) $values[$token] : '';
        }, $body) ?? '';
    }

    /**
     * Substitutes token-by-token per line and drops a line when its only
     * meaningful content was an empty variable ("برند: {brand}").
     */
    private static function renderText(string $body, array $values, array $unknown): string
    {
        $out = [];
        foreach (explode("\n", $body) as $line) {
            $tokens = [];
            preg_match_all('/\{([^{}\s]+)\}/u', $line, $matches);
            foreach ((array) ($matches[1] ?? []) as $token) {
                $token = (string) $token;
                $tokens[$token] = in_array($token, $unknown, true) ? '' : (string) ($values[$token] ?? '');
            }
            $rendered = self::substitute($line, $values, $unknown);
            if ($tokens && !array_filter($tokens, static fn ($value) => trim((string) $value) !== '')) {
                $literal = preg_replace('/\{[^{}\s]+\}/u', '', $line) ?? '';
                $literal = preg_replace('/[\s\p{P}\p{S}]+/u', '', $literal) ?? '';
                if ($literal === '') {
                    continue;
                }
            }
            // A label whose only value is empty must disappear, not leave "برند:".
            if (preg_match('/^\s*[^{}\n]*:\s*\{[^{}\s]+\}\s*$/u', $line, $labelMatch)) {
                $token = trim(substr($labelMatch[0], strpos($labelMatch[0], '{') + 1), "{} \t");
                if (trim((string) ($tokens[$token] ?? '')) === '') {
                    continue;
                }
            }
            $rendered = rtrim($rendered);
            $rendered = preg_replace('/\s*[·|\x{060C},]+$/u', '', $rendered) ?? $rendered;
            $out[] = $rendered;
        }
        $text = implode("\n", $out);
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? '';
        return trim($text);
    }

    /** Drops lines whose only meaningful content was an empty variable. */
    private static function cleanLines(string $text): string
    {
        $lines = explode("\n", $text);
        $out = [];
        foreach ($lines as $line) {
            $line = rtrim($line);
            if (preg_match('/^\s*[^{}\n]*:\s*\{[^{}\s]+\}\s*$/u', $line)) {
                $value = preg_replace('/^\s*[^{}\n]*:\s*/u', '', $line);
                if (trim((string) $value) === '') {
                    continue;
                }
            }
            if (preg_match('/^\s*[^{}\n]*\{[^{}\s]+\}[^{}\n]*$/u', $line)) {
                $literal = preg_replace('/\{[^{}\s]+\}/u', '', $line);
                $literal = preg_replace('/[\s\p{P}\p{S}]+/u', '', (string) $literal);
                if ($literal === '') {
                    continue;
                }
            }
            $out[] = $line;
        }
        $text = implode("\n", $out);
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? '';
        return trim($text);
    }
}
