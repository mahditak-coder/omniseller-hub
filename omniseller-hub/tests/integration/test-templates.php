<?php
/**
 * Publication templates: real product data, safe rendering, length fitting,
 * CRUD/defaults/restore and per-product overrides.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$T = OSH_Plugin::table('templates');
$CP = OSH_Plugin::table('channel_prices');
$J = OSH_Plugin::table('jobs');
$createdTemplates = [];
$createdProducts = [];
$oldCta = get_option('osh_template_cta', null);
$oldTelegramDefault = (int) get_option('osh_template_default_telegram', 0);
$oldBaleDefault = (int) get_option('osh_template_default_bale', 0);

$makeProduct = static function (array $args = []) use (&$createdProducts): WC_Product {
    $product = new WC_Product_Simple();
    $product->set_name($args['name'] ?? 'OSH Template ' . wp_generate_password(6, false));
    $product->set_regular_price((string) ($args['regular_price'] ?? 250000));
    $product->set_sale_price((string) ($args['sale_price'] ?? ''));
    $product->set_short_description($args['short'] ?? 'توضیح کوتاه واقعی محصول.');
    $product->set_description($args['description'] ?? 'توضیح کامل واقعی محصول.');
    $product->set_sku($args['sku'] ?? '');
    $product->set_manage_stock(true);
    $product->set_stock_quantity((int) ($args['stock'] ?? 7));
    $product->set_status($args['status'] ?? 'publish');
    if (!empty($args['attributes'])) {
        $product->set_attributes($args['attributes']);
    }
    $product->save();
    $createdProducts[] = $product->get_id();
    OSH_Inventory::reconcileItem($product->get_id());
    return wc_get_product($product->get_id());
};

try {
    // 1. Shipped defaults: four editable system templates, independent defaults.
    $defaults = OSH_Templates::defaults();
    osh_check('four suggested templates are shipped', count($defaults) === 4 && isset($defaults['standard'], $defaults['new'], $defaults['sale'], $defaults['short']), array_keys($defaults));
    osh_check('template table exists after migration', $wpdb->get_var("SHOW TABLES LIKE '{$T}'") === $T);
    $system = [];
    foreach (OSH_Templates::all() as $row) {
        if ((int) $row->is_system === 1) {
            $system[$row->slug] = $row;
        }
    }
    osh_check('all four system templates are active', count($system) === 4 && count(array_filter($system, static fn ($row) => (int) $row->is_active === 1)) === 4);
    osh_check('each channel has an independent default', $oldTelegramDefault === (int) get_option('osh_template_default_telegram') && $oldBaleDefault === (int) get_option('osh_template_default_bale') && OSH_Templates::defaultFor('telegram') && OSH_Templates::defaultFor('bale'));

    // 2. Real product data renders; empty data removes its line.
    $product = $makeProduct([
        'name' => 'هدفون بی‌سیم تست',
        'regular_price' => 300000,
        'short' => 'صدای شفاف با باتری ده‌ساعته.',
        'sku' => 'OSH-SKU-4477',
        'stock' => 4,
    ]);
    $pid = $product->get_id();
    $wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 240000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $priceText = html_entity_decode(wp_strip_all_tags(wc_price(240000)), ENT_QUOTES, 'UTF-8');
    $standard = $system['standard'];
    $rendered = OSH_Templates::render($standard, $product, 'telegram', ['has_image' => false]);
    osh_check('renderer is valid for a real product', !empty($rendered['ok']) && !$rendered['unknown'], $rendered);
    osh_check('title, price, stock, sku and cta come from real data', str_contains($rendered['text'], 'هدفون بی‌سیم تست') && str_contains($rendered['text'], $priceText) && str_contains($rendered['text'], 'موجود') && str_contains($rendered['text'], 'OSH-SKU-4477'), $rendered['text']);
    osh_check('product link is the exact product URL with source tracking', str_contains(urldecode($rendered['text']), urldecode(get_permalink($pid))) && str_contains($rendered['text'], 'utm_source=telegram') && str_contains($rendered['text'], 'osh_product=' . $pid), $rendered['text']);
    osh_check('rendered text never contains unresolved tokens or NULL', !str_contains($rendered['text'], '{') && !str_contains($rendered['text'], 'NULL') && !str_contains($rendered['text'], 'null'), $rendered['text']);

    $bare = $makeProduct(['name' => 'محصول بدون داده تکمیلی', 'sku' => '', 'short' => '', 'description' => '']);
    wp_delete_object_term_relationships($bare->get_id(), 'product_cat');
    $bareRender = OSH_Templates::render($standard, $bare, 'telegram', ['has_image' => false]);
    osh_check('empty SKU, category and description lines are removed', !str_contains($bareRender['text'], '🔖') && !str_contains($bareRender['text'], 'کد:') && !str_contains($bareRender['text'], 'دسته:') && !str_contains($bareRender['text'], '{}'), $bareRender['text']);

    $noPrice = $makeProduct(['name' => 'محصول بدون قیمت کانال']);
    $noPriceRender = OSH_Templates::render($standard, $noPrice, 'telegram', ['has_image' => false]);
    $noPriceText = html_entity_decode(wp_strip_all_tags(wc_price((float) $noPrice->get_price())), ENT_QUOTES, 'UTF-8');
    osh_check('missing channel price follows the site effective price with its source', str_contains($noPriceRender['text'], 'قیمت:') && str_contains($noPriceRender['text'], $noPriceText) && ($noPriceRender['price_source'] ?? '') === OSH_Pricing::sourceLabel('site'), $noPriceRender);
    $noPrice->set_regular_price('');
    $noPrice->save();
    $noPriceRender = OSH_Templates::render($standard, wc_get_product($noPrice->get_id()), 'telegram', ['has_image' => false]);
    osh_check('a product without any valid price removes the price line and warns', !str_contains($noPriceRender['text'], 'قیمت:') && in_array('قیمت مؤثر سایت تنظیم نشده است', $noPriceRender['warnings'], true), $noPriceRender);

    // 3. Attributes are read from real WooCommerce attributes.
    $attribute = new WC_Product_Attribute();
    $attribute->set_name('جنس');
    $attribute->set_options(['چرم', 'پارچه']);
    $attribute->set_visible(true);
    $attribute->set_position(0);
    $withAttr = $makeProduct(['name' => 'محصول دارای ویژگی', 'attributes' => [$attribute]]);
    $attrTemplate = (object) ['id' => 0, 'name' => 'attr', 'body' => "{title}\n{attributes}\n{attribute:جنس}", 'channel_key' => ''];
    $attrRender = OSH_Templates::render($attrTemplate, $withAttr, 'telegram', ['has_image' => false]);
    osh_check('attributes render from real product attributes', str_contains($attrRender['text'], 'جنس') && str_contains($attrRender['text'], 'چرم') && str_contains($attrRender['text'], 'پارچه'), $attrRender['text']);

    // 4. Unknown variables block the message instead of publishing garbage.
    $unknown = OSH_Templates::render((object) ['id' => 0, 'name' => 'bad', 'body' => "{title}\n{does_not_exist}", 'channel_key' => ''], $product, 'telegram', ['has_image' => false]);
    osh_check('unknown variable blocks rendering', empty($unknown['ok']) && in_array('does_not_exist', $unknown['unknown'], true), $unknown);
    $unknownFitted = OSH_Templates::renderFitted((object) ['id' => 0, 'name' => 'bad', 'body' => "{title}\n{does_not_exist}", 'channel_key' => ''], $product, 'telegram', ['has_image' => false]);
    osh_check('unknown variable reports an explicit variable error, not a false length error', empty($unknownFitted['ok']) && str_contains((string) ($unknownFitted['error'] ?? ''), 'متغیرهای ناشناخته') && !str_contains((string) ($unknownFitted['error'] ?? ''), 'محدودیت'), $unknownFitted);
    $blocked = OSH_Plugin::canPublish($pid, 'telegram');
    osh_check('a valid product is publish-ready with the default template', !empty($blocked['ok']), $blocked);

    // 5. Sanitization: no HTML, script, shortcode or control characters survive.
    $dirty = OSH_Templates::sanitizeBody("<script>alert('x')</script>\n[gallery]\n{title}\n<b>پررنگ</b>");
    osh_check('template body is reduced to plain text', !str_contains($dirty, '<') && !str_contains($dirty, '[gallery]') && str_contains($dirty, '{title}'), $dirty);

    // 6. Caption and text limits differ and long copy drops optional blocks.
    $long = $makeProduct(['name' => 'محصول توضیح بلند', 'short' => str_repeat('توضیح کوتاه ', 120)]);
    $fitted = OSH_Templates::renderFitted($standard, $long, 'telegram', ['has_image' => true]);
    osh_check('photo caption is fitted to the real 1024 caption limit', !empty($fitted['ok']) && $fitted['length'] <= 1024 && $fitted['mode'] === 'photo', $fitted);
    osh_check('optional section is removed explicitly, not cut silently', in_array('short_description', $fitted['omitted'], true), $fitted['omitted']);
    $textMode = OSH_Templates::renderFitted((object) ['id' => 0, 'name' => 'long', 'body' => "{title}\n\n{short_description}", 'channel_key' => ''], $long, 'telegram', ['has_image' => false]);
    osh_check('text-only message uses the larger 4096 limit', !empty($textMode['ok']) && $textMode['limit'] === 4096 && $textMode['mode'] === 'text', $textMode);
    $tooLong = OSH_Templates::renderFitted((object) ['id' => 0, 'name' => 'huge', 'body' => str_repeat('متن ', 900) . '{title}', 'channel_key' => ''], $product, 'telegram', ['has_image' => true]);
    osh_check('an unfittable template fails with a clear error, never truncates', empty($tooLong['ok']) && $tooLong['length'] > 1024 && str_contains((string) ($tooLong['error'] ?? ''), '1024'), $tooLong);

    // 7. Custom template lifecycle: create, duplicate, default, delete.
    $custom = OSH_Templates::save(['name' => 'قالب فروشگاه من', 'channel_key' => '', 'body' => "🛍 {title}\n{price}\n{link}", 'is_active' => 1]);
    osh_check('a custom template can be created', !empty($custom['ok']) && (int) ($custom['id'] ?? 0) > 0, $custom);
    $customId = (int) ($custom['id'] ?? 0);
    $createdTemplates[] = $customId;
    $copy = OSH_Templates::duplicate($customId);
    $copyId = (int) ($copy['id'] ?? 0);
    if ($copyId) {
        $createdTemplates[] = $copyId;
    }
    osh_check('a template can be copied without touching the original', !empty($copy['ok']) && $copyId > 0 && $copyId !== $customId && str_contains((string) (OSH_Templates::get($copyId)->name ?? ''), 'کپی'), $copy);
    osh_check('system templates cannot be deleted', empty(OSH_Templates::delete((int) $standard->id)['ok']));
    osh_check('a custom template can be deleted', !empty(OSH_Templates::delete($copyId)['ok']) && OSH_Templates::get($copyId) === null);
    array_pop($createdTemplates);

    $setDefault = OSH_Templates::setDefault($customId, 'bale');
    osh_check('per-channel default can point at a custom template', !empty($setDefault['ok']) && (int) OSH_Templates::defaultFor('bale')->id === $customId && (int) get_option('osh_template_default_telegram') === $oldTelegramDefault, $setDefault);
    $baleOnly = OSH_Templates::save(['name' => 'فقط بله', 'channel_key' => 'bale', 'body' => '{title}', 'is_active' => 1]);
    $baleOnlyId = (int) ($baleOnly['id'] ?? 0);
    if ($baleOnlyId) {
        $createdTemplates[] = $baleOnlyId;
    }
    osh_check('a Bale-only template cannot become the Telegram default', $baleOnlyId > 0 && empty(OSH_Templates::setDefault($baleOnlyId, 'telegram')['ok']), $baleOnly);

    // 8. Per-product template/caption overrides never change channel defaults.
    $overrideTemplate = OSH_Templates::save(['name' => 'قالب یک محصول', 'channel_key' => '', 'body' => "{title}\n{link}\nمتن اختصاصی", 'is_active' => 1]);
    $overrideId = (int) ($overrideTemplate['id'] ?? 0);
    $createdTemplates[] = $overrideId;
    update_post_meta($pid, '_osh_template_telegram', $overrideId);
    $perProduct = OSH_Templates::renderForProduct($product, 'telegram');
    osh_check('one product can use a different template', !empty($perProduct['ok']) && str_contains($perProduct['text'], 'متن اختصاصی'), $perProduct);
    osh_check('per-product choice leaves the channel default unchanged', (int) get_option('osh_template_default_telegram') === $oldTelegramDefault, get_option('osh_template_default_telegram'));
    delete_post_meta($pid, '_osh_template_telegram');

    update_post_meta($pid, '_osh_caption_telegram', 'متن دستی همین محصول ' . get_permalink($pid));
    $manual = OSH_Templates::renderForProduct($product, 'telegram');
    osh_check('saved per-product caption is used without editing the template', !empty($manual['ok']) && str_contains($manual['text'], 'متن دستی همین محصول'), $manual);
    $manualSync = OSH_Templates::renderForProduct($product, 'telegram', 0, '', false);
    osh_check('automatic sync re-renders the template instead of reusing a frozen manual caption', !empty($manualSync['ok']) && !str_contains($manualSync['text'], 'متن دستی همین محصول') && str_contains($manualSync['text'], $priceText), $manualSync);
    osh_check('manual caption does not modify the template body', !str_contains((string) OSH_Templates::get($customId)->body, 'متن دستی همین محصول'));
    delete_post_meta($pid, '_osh_caption_telegram');
    osh_check('a manual caption without a link is rejected', empty(OSH_Templates::renderForProduct($product, 'telegram', 0, 'بدون لینک')['ok']));

    // 9. Preview runs the real renderer, reports length and sends nothing.
    $jobsBefore = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$J}");
    $preview = osh_post([OSH_Plugin::class, 'saveTemplateHandler'], [
        'osh_nonce' => wp_create_nonce('osh_save_template'),
        'id' => 0,
        'name' => 'قالب پیش‌نمایش',
        'channel_key' => '',
        'body' => "{title}\n{price}\n{link}",
        'is_active' => '1',
        'product_id' => $pid,
        'preview_channel' => 'telegram',
        'phase' => 'preview',
    ]);
    $stored = get_transient('osh_template_preview_' . get_current_user_id());
    osh_check('preview stores real rendered text and limits', is_array($stored) && str_contains((string) ($stored['text'] ?? ''), 'هدفون بی‌سیم تست') && (int) ($stored['limit'] ?? 0) === 4096, $stored);
    osh_check('preview reports readiness without creating a job', (int) $wpdb->get_var("SELECT COUNT(*) FROM {$J}") === $jobsBefore && str_contains((string) ($preview['notice'] ?? ''), 'پیش‌نمایش'), $preview);
    delete_transient('osh_template_preview_' . get_current_user_id());
    if (!empty($preview['url'])) {
        parse_str((string) parse_url($preview['url'], PHP_URL_QUERY), $previewQuery);
        if (!empty($previewQuery['edit'])) {
            $createdTemplates[] = (int) $previewQuery['edit'];
        }
    }

    // 10. Restore defaults fixes system templates and keeps custom ones.
    $wpdb->update($T, ['body' => 'خراب‌شده'], ['id' => (int) $standard->id], ['%s'], ['%d']);
    $restored = OSH_Templates::restoreDefaults();
    osh_check('restore rewrites every system template from the shipped source', $restored === 4 && str_contains((string) OSH_Templates::get((int) $standard->id)->body, '{title}'));
    osh_check('restore never deletes custom templates', OSH_Templates::get($customId) !== null && (int) OSH_Templates::get($customId)->is_system === 0);

    // 11. Out-of-stock products are still rendered honestly and readiness shows it.
    $out = $makeProduct(['name' => 'محصول ناموجود', 'stock' => 0]);
    $out->set_stock_status('outofstock');
    $out->save();
    $outRender = OSH_Templates::render($standard, wc_get_product($out->get_id()), 'telegram', ['has_image' => false]);
    osh_check('out-of-stock renders as unavailable, not as in stock', str_contains($outRender['text'], 'ناموجود') && !str_contains($outRender['text'], '📦 موجود'), $outRender['text']);
} finally {
    foreach (array_unique($createdTemplates) as $templateId) {
        if ($templateId > 0) {
            $row = OSH_Templates::get($templateId);
            if ($row && (int) $row->is_system === 0) {
                OSH_Templates::delete($templateId);
            }
        }
    }
    foreach ($createdProducts as $productId) {
        $product = wc_get_product($productId);
        if ($product) {
            $product->delete(true);
        }
    }
    update_option('osh_template_default_telegram', $oldTelegramDefault, false);
    update_option('osh_template_default_bale', $oldBaleDefault, false);
    if ($oldCta === null) {
        delete_option('osh_template_cta');
    } else {
        update_option('osh_template_cta', $oldCta, false);
    }
}

osh_summary();
