<?php
/**
 * Bale: registration, encrypted settings, connection proof, publish/edit,
 * per-channel pricing, sync queueing and complete Torob removal.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$J = OSH_Plugin::table('jobs');
$CS = OSH_Plugin::table('channel_product_state');
$CP = OSH_Plugin::table('channel_prices');
$R = OSH_Plugin::table('price_rules');
$AR = OSH_Plugin::table('rules');
$C = OSH_Plugin::table('campaigns');
$jobIds = [];
$productIds = [];
$bale = OSH_Plugin::channel('bale');
$oldSettings = $bale ? (json_decode((string) $bale->settings, true) ?: []) : [];
$oldStatus = $bale->status ?? 'inactive';
$oldVerified = get_option(OSH_Bale_Connector::VERIFIED_OPTION, null);
$telegram = OSH_Plugin::channel('telegram');
$oldTelegramSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldTelegramStatus = $telegram->status ?? 'inactive';
$torobRuleId = 0;
$torobAutomationId = 0;
$torobCampaignId = 0;

$baleHttp = static function (array $overrides = []) {
    return function ($pre, $args, $url) use ($overrides) {
        if (is_array($pre) || is_wp_error($pre)) {
            return $pre;
        }
        $url = (string) $url;
        if (strpos($url, 'https://tapi.bale.ai/') !== 0) {
            return $pre;
        }
        $method = basename((string) parse_url($url, PHP_URL_PATH));
        if (isset($overrides[$method])) {
            $override = $overrides[$method];
            return is_callable($override) ? $override($args, $url) : $override;
        }
        $body = match ($method) {
            'getMe' => ['ok' => true, 'result' => ['id' => 777001, 'username' => 'osh_bale_bot']],
            'getChat' => ['ok' => true, 'result' => ['type' => 'channel', 'title' => 'کانال بله آزمایشی']],
            'getChatMember' => ['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true]],
            'sendMessage' => ['ok' => true, 'result' => ['message_id' => 8801]],
            'sendPhoto' => ['ok' => true, 'result' => ['message_id' => 8802]],
            'editMessageText', 'editMessageCaption' => ['ok' => true, 'result' => ['message_id' => 8801]],
            default => ['ok' => false, 'description' => 'unexpected ' . $method],
        };
        return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode($body), 'headers' => [], 'cookies' => []];
    };
};

try {
    // 1. Registry is Telegram/Bale only; Torob is gone.
    $connector = OSH_Connector_Registry::get('bale');
    osh_check('bale connector is registered', $connector !== null);
    osh_check('bale is labelled in Persian', $connector && $connector->label() === 'بله', $connector ? $connector->label() : null);
    osh_check('torob connector is removed from the registry', OSH_Connector_Registry::get('torob') === null);
    osh_check('bale declares publish, sync, remove, announcement, inline button and test capabilities', $connector && $connector->capabilities() === ['push_product', 'sync_product', 'unpublish_product', 'push_announcement', 'inline_link_button', 'test'], $connector ? $connector->capabilities() : null);

    // 2. Saving through the real admin-post handler encrypts the token.
    $save = osh_post([OSH_Plugin::class, 'saveBale'], [
        'osh_nonce' => wp_create_nonce('osh_save_bale'),
        'token' => '998877:BALETOKEN',
        'chat_id' => '@osh_bale_channel',
    ]);
    $saved = OSH_Plugin::channel('bale');
    $savedSettings = $saved ? (json_decode((string) $saved->settings, true) ?: []) : [];
    osh_check('save handler stores Bale settings and redirects to channels', $save['page'] === 'osh-channels' && $save['type'] === 'success' && str_contains($save['notice'], 'بله'), $save);
    osh_check('Bale token is encrypted at rest, never plaintext', isset($savedSettings['token']) && str_starts_with((string) $savedSettings['token'], 'enc:') && !str_contains((string) $savedSettings['token'], 'BALETOKEN'), $savedSettings);
    osh_check('Bale token decrypts for the connector only', OSH_Plugin::channelToken('bale') === '998877:BALETOKEN' && OSH_Plugin::channelToken('telegram') !== '998877:BALETOKEN');
    $configuredStatus = $connector->status();
    osh_check('saved Bale channel reports configured but not yet verified', !empty($configuredStatus['configured']) && empty($configuredStatus['verified']), $configuredStatus);

    // 3. A real verification test proves token + chat + posting rights.
    $testFilter = $baleHttp();
    add_filter('pre_http_request', $testFilter, 10, 3);
    $testResult = $connector->test();
    remove_filter('pre_http_request', $testFilter, 10);
    $verifiedOption = get_option(OSH_Bale_Connector::VERIFIED_OPTION, []);
    $verifiedStatus = $connector->status();
    osh_check('Bale connection test succeeds through tapi.bale.ai', !empty($testResult['ok']) && str_contains((string) ($testResult['detail'] ?? ''), 'کانال بله آزمایشی'), $testResult);
    osh_check('Bale verification stores a credential fingerprint without token/chat leaks', !empty($verifiedOption['fingerprint']) && !empty($verifiedOption['verified_at']) && !str_contains(wp_json_encode($verifiedOption), 'BALETOKEN') && !str_contains(wp_json_encode($verifiedOption), '@osh_bale_channel'), $verifiedOption);
    osh_check('verified Bale channel reports full connection proof', !empty($verifiedStatus['verified']) && str_contains((string) $verifiedStatus['detail'], 'اتصال تأییدشده'), $verifiedStatus);

    // 4. Changing the destination invalidates the previous proof.
    OSH_Plugin::updateChannel('bale', ['token' => $savedSettings['token'], 'chat_id' => '@osh_bale_other'], 'active');
    osh_check('changing the Bale destination invalidates verification', empty($connector->status()['verified']), $connector->status());
    OSH_Plugin::updateChannel('bale', ['token' => $savedSettings['token'], 'chat_id' => '@osh_bale_channel'], 'active');

    // 5. If an API deployment lacks getChatMember, verification stays honest.
    $noMember = $baleHttp([
        'getChatMember' => ['response' => ['code' => 404, 'message' => 'Not Found'], 'body' => wp_json_encode(['ok' => false, 'error_code' => 404, 'description' => 'Not Found']), 'headers' => [], 'cookies' => []],
    ]);
    add_filter('pre_http_request', $noMember, 10, 3);
    $fallback = $connector->test();
    remove_filter('pre_http_request', $noMember, 10);
    $fallbackStatus = $connector->status();
    $fallbackOption = get_option(OSH_Bale_Connector::VERIFIED_OPTION, []);
    osh_check('missing getChatMember still verifies token and destination', !empty($fallback['ok']) && str_contains((string) ($fallback['detail'] ?? ''), 'getChatMember'), $fallback);
    osh_check('fallback verification explicitly says posting rights are unproven', !empty($fallbackStatus['verified']) && empty($fallbackOption['access_verified']) && str_contains((string) $fallbackStatus['detail'], 'مجوز ارسال'), [$fallbackStatus, $fallbackOption]);

    // 6. Publish goes to the Bale host with Bale's own price, never Telegram's.
    $product = osh_make_product(['name' => 'OSHR Bale Product ' . wp_generate_password(5, false), 'stock' => 8, 'regular_price' => 200000]);
    $pid = $product->get_id();
    $productIds[] = $pid;
    $wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => 999000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $telegramPriceText = html_entity_decode(wp_strip_all_tags(wc_price(999000)), ENT_QUOTES, 'UTF-8');
    // Without a Bale price the default follows the site effective price, never Telegram's price.
    $sitePriceText = html_entity_decode(wp_strip_all_tags(wc_price(200000)), ENT_QUOTES, 'UTF-8');
    $siteInfo = OSH_Admin_Products::effectivePriceInfo($product, 'bale');
    $siteRender = OSH_Templates::renderForProduct($product, 'bale');
    osh_check('Bale publish without a Bale price follows the site effective price', !empty($siteInfo['ok']) && $siteInfo['source'] === 'site' && !empty($siteRender['ok']) && str_contains((string) $siteRender['text'], $sitePriceText) && !str_contains((string) $siteRender['text'], $telegramPriceText), [$siteInfo, $siteRender['text'] ?? null]);
    $wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'bale', 'price' => 123000, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
    $balePriceText = html_entity_decode(wp_strip_all_tags(wc_price(123000)), ENT_QUOTES, 'UTF-8');
    $captured = [];
    $publishFilter = $baleHttp([
        'sendMessage' => function ($args, $url) use (&$captured) {
            $captured[] = ['url' => $url, 'body' => $args['body'] ?? []];
            return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 4401]]), 'headers' => [], 'cookies' => []];
        },
    ]);
    add_filter('pre_http_request', $publishFilter, 10, 3);
    $publishJob = OSH_Plugin::enqueue('bale', 'publish_product', ['product_id' => $pid], 'publish:bale:' . $pid);
    $jobIds[] = $publishJob;
    OSH_Plugin::processJob($publishJob);
    remove_filter('pre_http_request', $publishFilter, 10);
    $state = OSH_Channel_State::get($pid, 0, 'bale');
    $telegramState = OSH_Channel_State::get($pid, 0, 'telegram');
    osh_check('Bale publish calls the Bale endpoint', $captured && str_starts_with((string) $captured[0]['url'], 'https://tapi.bale.ai/bot998877:BALETOKEN/sendMessage'), $captured);
    osh_check('Bale publish stores Bale channel state only', $state && $state->remote_id === '4401' && !$telegramState, [$state, $telegramState]);
    osh_check('Bale caption uses the Bale channel price, never the Telegram one', str_contains((string) ($captured[0]['body']['text'] ?? ''), $balePriceText) && !str_contains((string) ($captured[0]['body']['text'] ?? ''), $telegramPriceText), $captured[0]['body']['text'] ?? null);

    // 7. Editing a published Bale post uses editMessageText and keeps the id.
    $syncJob = OSH_Plugin::enqueue('bale', 'sync_product', ['product_id' => $pid], 'sync:bale:' . $pid);
    $jobIds[] = $syncJob;
    $editCalls = [];
    $editFilter = $baleHttp([
        'editMessageText' => function ($args, $url) use (&$editCalls) {
            $editCalls[] = ['url' => $url, 'body' => $args['body'] ?? []];
            return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 4401]]), 'headers' => [], 'cookies' => []];
        },
    ]);
    add_filter('pre_http_request', $editFilter, 10, 3);
    OSH_Plugin::processJob($syncJob);
    remove_filter('pre_http_request', $editFilter, 10);
    $state = OSH_Channel_State::get($pid, 0, 'bale');
    osh_check('Bale sync edits the existing message on the Bale host', $editCalls && str_contains((string) $editCalls[0]['url'], '/editMessageText') && $state && $state->remote_id === '4401', [$editCalls, $state]);
    osh_check('Bale edit sends the stored Bale message id and fresh caption', (string) ($editCalls[0]['body']['message_id'] ?? '') === '4401' && str_contains((string) ($editCalls[0]['body']['text'] ?? ''), $balePriceText), $editCalls[0]['body'] ?? null);

    // 8. Product saves queue a Bale sync for a published Bale product.
    $wpdb->query($wpdb->prepare("DELETE FROM {$J} WHERE dedupe_key = %s AND status IN ('pending','running')", 'sync:bale:' . $pid));
    OSH_Plugin::queueChannelSync($pid);
    $queued = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$J} WHERE dedupe_key = %s AND status = 'pending'", 'sync:bale:' . $pid));
    osh_check('a saved product queues a deduplicated Bale sync', $queued === 1, $queued);

    // 9. Retired channel configuration is purged; Bale data is untouched.
    update_option('osh_torob_feed_enabled', 'yes', false);
    update_option('osh_feed_key', 'legacy-torob-key', false);
    $wpdb->replace(OSH_Plugin::table('channels'), ['channel_key' => 'torob', 'label' => 'فید ترب', 'status' => 'inactive', 'settings' => null, 'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')]);
    $wpdb->insert($R, ['channel_key' => 'torob', 'category_id' => 0, 'product_id' => 0, 'priority' => 10, 'mode' => 'percent', 'amount' => 5, 'round_to' => 1000, 'active' => 1, 'created_at' => current_time('mysql')]);
    $torobRuleId = (int) $wpdb->insert_id;
    $wpdb->insert($AR, ['name' => 'Legacy Torob rule', 'channel_key' => 'torob', 'category_id' => 0, 'operator' => 'lte', 'threshold' => 0, 'action' => 'notify', 'active' => 1, 'created_at' => current_time('mysql')]);
    $torobAutomationId = (int) $wpdb->insert_id;
    $wpdb->insert($C, ['name' => 'Legacy Torob campaign ' . wp_generate_password(5, false), 'description' => '', 'start_at' => current_time('mysql'), 'end_at' => wp_date('Y-m-d H:i:s', time() + 3600), 'type' => 'percent', 'amount' => 5, 'round_to' => 1000, 'channels' => 'telegram,torob', 'category_id' => 0, 'show_label' => 1, 'show_strikethrough' => 0, 'status' => 'draft', 'created_at' => current_time('mysql'), 'updated_at' => current_time('mysql')]);
    $torobCampaignId = (int) $wpdb->insert_id;
    OSH_Plugin::purgeRetiredChannelData();
    $campaignChannels = (string) $wpdb->get_var($wpdb->prepare("SELECT channels FROM {$C} WHERE id = %d", $torobCampaignId));
    osh_check('retired channel configuration is purged', OSH_Plugin::channel('torob') === null);
    osh_check('retired pricing and automation rules are purged', (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$R} WHERE id = %d", $torobRuleId)) === 0 && (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$AR} WHERE id = %d", $torobAutomationId)) === 0);
    osh_check('retired channel is removed from campaign lists only', $campaignChannels === 'telegram', $campaignChannels);
    osh_check('retired feed options are deleted', get_option('osh_torob_feed_enabled') === false && get_option('osh_feed_key') === false);
    osh_check('Bale channel and price survive the purge', OSH_Plugin::channel('bale') !== null && OSH_Plugin::channelPrice($pid, 'bale') !== null);
    $torobCampaignId = 0; // already cleaned by purge

    // 10. The channels page renders both messengers and no Torob.
    $_GET['page'] = 'osh-channels';
    ob_start();
    OSH_Plugin::pageChannels();
    $html = (string) ob_get_clean();
    osh_check('channels page renders Telegram and Bale connection panels', str_contains($html, 'اتصال تلگرام') && str_contains($html, 'اتصال بله'), mb_substr($html, 0, 200));
    osh_check('channels page contains no Torob label or field', !str_contains($html, 'ترب') && !str_contains($html, 'torob'), '');
    osh_check('channels page has no PHP warnings', !str_contains($html, 'Warning:') && !str_contains($html, 'Fatal error') && !str_contains($html, 'Notice:'), mb_substr($html, 0, 300));
    unset($_GET['page']);
} finally {
    remove_all_filters('pre_http_request');
    OSH_Plugin::updateChannel('bale', $oldSettings, $oldStatus);
    OSH_Plugin::updateChannel('telegram', $oldTelegramSettings, $oldTelegramStatus);
    if ($oldVerified === null) {
        delete_option(OSH_Bale_Connector::VERIFIED_OPTION);
    } else {
        update_option(OSH_Bale_Connector::VERIFIED_OPTION, $oldVerified, false);
    }
    foreach ($jobIds as $jobId) {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete($J, ['id' => $jobId]);
    }
    foreach ($productIds as $productId) {
        $wpdb->delete($CS, ['product_id' => $productId]);
        $wpdb->delete($CP, ['product_id' => $productId]);
        $p = wc_get_product($productId);
        if ($p) {
            $p->delete(true);
        }
    }
    if ($torobRuleId) {
        $wpdb->delete($R, ['id' => $torobRuleId]);
    }
    if ($torobAutomationId) {
        $wpdb->delete($AR, ['id' => $torobAutomationId]);
    }
    if ($torobCampaignId) {
        $wpdb->delete($C, ['id' => $torobCampaignId]);
    }
}
osh_summary();
