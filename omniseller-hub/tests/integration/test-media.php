<?php
/**
 * Product media: SVG/text fallback, raster photo, video, caption-edit sync,
 * media-change safety, media handler validation/audit and fingerprint drift.
 */
require_once __DIR__ . '/bootstrap.php';
osh_require_woocommerce();
wp_set_current_user(1);

global $wpdb;
$CP = OSH_Plugin::table('channel_prices');
$J = OSH_Plugin::table('jobs');
$CS = OSH_Plugin::table('channel_product_state');
$AUDIT = OSH_Plugin::table('audit');
$jobIds = [];
$productIds = [];
$attachmentIds = [];
$telegram = OSH_Plugin::channel('telegram');
$oldSettings = $telegram ? (json_decode((string) $telegram->settings, true) ?: []) : [];
$oldStatus = $telegram->status ?? 'inactive';

$makePublishable = static function (array $args = []) use (&$productIds): WC_Product {
    $product = osh_make_product(['stock' => 5]);
    $product->set_short_description($args['short'] ?? 'توضیح کوتاه محصول تست.');
    $product->set_description($args['description'] ?? 'توضیح کامل محصول تست.');
    $product->set_status('publish');
    if (!empty($args['image_id'])) {
        $product->set_image_id((int) $args['image_id']);
    }
    $product->save();
    $productIds[] = $product->get_id();
    return wc_get_product($product->get_id());
};
$priceFor = static function (int $pid, float $price = 90000) use ($wpdb, $CP): void {
    $wpdb->replace($CP, ['product_id' => $pid, 'variation_id' => 0, 'channel_key' => 'telegram', 'price' => $price, 'rule_id' => 0, 'owner_type' => 'manual', 'owner_id' => 0, 'updated_at' => current_time('mysql')]);
};
$attachment = static function (string $filename, string $content, string $mime) use (&$attachmentIds): int {
    $upload = wp_upload_bits($filename, null, $content);
    $file = (string) ($upload['file'] ?? '');
    $id = wp_insert_attachment(['post_mime_type' => $mime, 'post_title' => $filename, 'post_status' => 'inherit'], $file);
    if ($id && str_starts_with($mime, 'image/') && $mime !== 'image/svg+xml') {
        require_once ABSPATH . 'wp-admin/includes/image.php';
        wp_update_attachment_metadata((int) $id, wp_generate_attachment_metadata((int) $id, $file));
    }
    $attachmentIds[] = (int) $id;
    return (int) $id;
};
$capture = static function (int $code, array $body) use (&$requests): callable {
    return static function ($preempt, $args, $url) use (&$requests, $code, $body) {
        $requests[] = ['url' => (string) $url, 'body' => $args['body'] ?? []];
        return ['response' => ['code' => $code, 'message' => $code === 200 ? 'OK' : 'Error'], 'body' => wp_json_encode($body), 'headers' => [], 'cookies' => []];
    };
};
$requests = [];
$lastRequest = static function () use (&$requests): array {
    return $requests ? $requests[count($requests) - 1] : ['url' => '', 'body' => []];
};

try {
    $settings = $oldSettings;
    $settings['token'] = OSH_Plugin::encrypt('123456:TESTTOKEN');
    $settings['chat_id'] = '999';
    OSH_Plugin::updateChannel('telegram', $settings, 'active');

    $png1x1 = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nQAAAABJRU5ErkJggg==');
    $svgId = $attachment('osh-placeholder.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"></svg>', 'image/svg+xml');
    $pngId = $attachment('osh-photo-one.png', $png1x1, 'image/png');
    $png2Id = $attachment('osh-photo-two.png', $png1x1, 'image/png');

    // 1. SVG featured image never goes to sendPhoto; text fallback is used.
    $svgProduct = $makePublishable(['image_id' => $svgId]);
    $svgPid = $svgProduct->get_id();
    $priceFor($svgPid);
    $media = OSH_Media::mediaFor(wc_get_product($svgPid));
    osh_check('SVG product resolves to text mode with a warning', $media['mode'] === 'text' && !empty($media['warnings']) && str_contains(implode(' ', $media['warnings']), 'SVG'), $media);
    $ready = OSH_Plugin::readiness($svgPid, 'telegram');
    $mediaChecks = array_values(array_filter($ready, static fn ($check) => $check['key'] === 'media_warning' || $check['key'] === 'image'));
    osh_check('readiness explains the SVG fallback as a warning', count($mediaChecks) >= 2 && str_contains(implode(' ', array_column($mediaChecks, 'label')), 'پیام متنی'), $ready);
    $reqBefore = count($requests);
    add_filter('pre_http_request', $capture(200, ['ok' => true, 'result' => ['message_id' => 501]]), 10, 3);
    $job = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $svgPid], 'publish:telegram:' . $svgPid);
    $jobIds[] = $job;
    OSH_Plugin::processJob($job);
    remove_all_filters('pre_http_request');
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $job));
    $state = OSH_Channel_State::get($svgPid, 0, 'telegram');
    $used = $lastRequest();
    osh_check('SVG publish succeeds as a text message without sendPhoto', $row && $row->status === 'done' && count($requests) === $reqBefore + 1 && str_ends_with($used['url'], '/sendMessage') && !str_ends_with($used['url'], '/sendPhoto'), [$row, $used]);
    osh_check('SVG publish records remote_kind text', $state && $state->remote_kind === 'text' && !OSH_Channel_State::drifted($state), $state);

    // 2. Raster photo goes to sendPhoto and caption edits use editMessageCaption.
    $photoProduct = $makePublishable(['image_id' => $pngId]);
    $photoPid = $photoProduct->get_id();
    $priceFor($photoPid);
    $photoMedia = OSH_Media::mediaFor(wc_get_product($photoPid));
    osh_check('raster photo resolves to photo mode', $photoMedia['mode'] === 'photo' && OSH_Media::photoAttachment($pngId)['ok'], $photoMedia);
    $requests = [];
    $fake200 = $capture(200, ['ok' => true, 'result' => ['message_id' => 601]]);
    add_filter('pre_http_request', $fake200, 10, 3);
    $photoJob = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $photoPid], 'publish:telegram:' . $photoPid);
    $jobIds[] = $photoJob;
    OSH_Plugin::processJob($photoJob);
    $used = $lastRequest();
    $state = OSH_Channel_State::get($photoPid, 0, 'telegram');
    osh_check('photo publish calls sendPhoto with the real image URL and caption', str_ends_with($used['url'], '/sendPhoto') && str_contains((string) ($used['body']['photo'] ?? ''), 'osh-photo-one') && !empty($used['body']['caption']), $used);
    osh_check('photo publish records remote_kind photo', $state && $state->remote_kind === 'photo' && $state->remote_id === '601', $state);
    osh_check('remote media identity is remembered after publish', OSH_Media::remoteIdentity($photoPid, 'telegram') === $photoMedia['identity']);
    // Sync a changed channel price: the photo caption must be edited, never reposted.
    $priceFor($photoPid, 88000);
    $requests = [];
    $syncJob = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => $photoPid], 'sync:telegram:' . $photoPid);
    $jobIds[] = $syncJob;
    OSH_Plugin::processJob($syncJob);
    $used = $lastRequest();
    $syncRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $syncJob));
    $state = OSH_Channel_State::get($photoPid, 0, 'telegram');
    osh_check('photo sync calls editMessageCaption and succeeds', $syncRow && $syncRow->status === 'done' && str_ends_with($used['url'], '/editMessageCaption') && !empty($used['body']['caption']) && (string) $used['body']['message_id'] === '601', [$syncRow, $used]);
    osh_check('successful caption edit clears drift and keeps remote media', $state && !OSH_Channel_State::drifted($state) && $state->remote_kind === 'photo' && OSH_Media::remoteIdentity($photoPid, 'telegram') === $photoMedia['identity'], $state);
    remove_all_filters('pre_http_request');

    // 3. Video wins over photo, uses sendVideo, and edits with editMessageCaption.
    $videoProduct = $makePublishable(['image_id' => $pngId]);
    $videoPid = $videoProduct->get_id();
    $priceFor($videoPid);
    update_post_meta($videoPid, OSH_Media::META_VIDEO_URL, 'https://cdn.example.com/demo.mp4');
    $videoMedia = OSH_Media::mediaFor(wc_get_product($videoPid));
    osh_check('valid video URL resolves to video mode and beats photo', $videoMedia['mode'] === 'video' && ($videoMedia['video']['mime'] ?? '') === 'video/mp4', $videoMedia);
    osh_check('video extension to MIME mapping is explicit', OSH_Media::videoMimeForUrl('https://cdn.example.com/a.mov') === 'video/quicktime' && OSH_Media::videoMimeForUrl('https://cdn.example.com/a.m4v') === 'video/mp4');
    $requests = [];
    $fake200Video = $capture(200, ['ok' => true, 'result' => ['message_id' => 701]]);
    add_filter('pre_http_request', $fake200Video, 10, 3);
    $videoJob = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $videoPid], 'publish:telegram:' . $videoPid);
    $jobIds[] = $videoJob;
    OSH_Plugin::processJob($videoJob);
    $used = $lastRequest();
    $state = OSH_Channel_State::get($videoPid, 0, 'telegram');
    osh_check('video publish calls sendVideo with the direct URL and caption', str_ends_with($used['url'], '/sendVideo') && ($used['body']['video'] ?? '') === 'https://cdn.example.com/demo.mp4' && !empty($used['body']['caption']), $used);
    osh_check('video publish stores remote_kind video', $state && $state->remote_kind === 'video', $state);
    $requests = [];
    $priceFor($videoPid, 87000);
    $videoSync = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => $videoPid], 'sync:telegram:' . $videoPid);
    $jobIds[] = $videoSync;
    OSH_Plugin::processJob($videoSync);
    $used = $lastRequest();
    osh_check('video sync edits the caption instead of reposting', str_ends_with($used['url'], '/editMessageCaption') && !empty($used['body']['caption']), $used);
    remove_all_filters('pre_http_request');

    // 4. Invalid video link (a page, not a file) falls back to text.
    $badVideoProduct = $makePublishable();
    $badVideoPid = $badVideoProduct->get_id();
    $priceFor($badVideoPid);
    update_post_meta($badVideoPid, OSH_Media::META_VIDEO_URL, 'https://www.youtube.com/watch?v=abc123');
    $badMedia = OSH_Media::mediaFor(wc_get_product($badVideoPid));
    osh_check('a video page link is rejected and falls back to text with warning', $badMedia['mode'] === 'text' && !empty($badMedia['warnings']), $badMedia);
    $requests = [];
    $fake200Bad = $capture(200, ['ok' => true, 'result' => ['message_id' => 801]]);
    add_filter('pre_http_request', $fake200Bad, 10, 3);
    $badJob = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $badVideoPid], 'publish:telegram:' . $badVideoPid);
    $jobIds[] = $badJob;
    OSH_Plugin::processJob($badJob);
    $used = $lastRequest();
    osh_check('invalid video publishes as plain text message', str_ends_with($used['url'], '/sendMessage') && str_contains((string) ($used['body']['text'] ?? ''), 'http'), $used);
    remove_all_filters('pre_http_request');

    // 5. Changing the photo after publish must not be hidden by a caption edit.
    $requests = [];
    $fake200NoCall = $capture(200, ['ok' => true, 'result' => ['message_id' => 999]]);
    add_filter('pre_http_request', $fake200NoCall, 10, 3);
    $changed = wc_get_product($photoPid);
    $changed->set_image_id($png2Id);
    $changed->save();
    // Clear any queued auto-sync for this product, then enqueue one explicitly.
    $wpdb->query($wpdb->prepare("UPDATE {$J} SET status = 'cancelled', active_dedupe_key = NULL WHERE dedupe_key = %s AND status = 'pending'", 'sync:telegram:' . $photoPid));
    $stateBefore = OSH_Channel_State::get($photoPid, 0, 'telegram');
    osh_check('changing the photo makes the published state drift', $stateBefore && OSH_Channel_State::drifted($stateBefore));
    $mediaChangeJob = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => $photoPid], 'sync:telegram:' . $photoPid);
    $jobIds[] = $mediaChangeJob;
    OSH_Plugin::processJob($mediaChangeJob);
    $mediaRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $mediaChangeJob));
    $stateAfter = OSH_Channel_State::get($photoPid, 0, 'telegram');
    osh_check('photo change blocks caption sync and makes no network call', $mediaRow && $mediaRow->status === 'failed' && count($requests) === 0 && str_contains((string) $mediaRow->error, 'عکس یا ویدیو'), [$mediaRow, count($requests)]);
    osh_check('blocked sync keeps published state and original remote media', $stateAfter && $stateAfter->state === 'published' && $stateAfter->remote_id === '601' && $stateAfter->remote_kind === 'photo' && OSH_Media::remoteIdentity($photoPid, 'telegram') === $photoMedia['identity'] && OSH_Channel_State::drifted($stateAfter), $stateAfter);
    remove_all_filters('pre_http_request');

    // 6. Switching a published text post to a photo also asks for explicit remove/re-publish.
    $requests = [];
    $switchProduct = $makePublishable();
    $switchPid = $switchProduct->get_id();
    $priceFor($switchPid);
    add_filter('pre_http_request', $capture(200, ['ok' => true, 'result' => ['message_id' => 611]]), 10, 3);
    $switchPublish = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $switchPid], 'publish:telegram:' . $switchPid);
    $jobIds[] = $switchPublish;
    OSH_Plugin::processJob($switchPublish);
    remove_all_filters('pre_http_request');
    $switchNow = wc_get_product($switchPid);
    $switchNow->set_image_id($pngId);
    $switchNow->save();
    $wpdb->query($wpdb->prepare("UPDATE {$J} SET status = 'cancelled', active_dedupe_key = NULL WHERE dedupe_key = %s AND status = 'pending'", 'sync:telegram:' . $switchPid));
    $switchSync = OSH_Plugin::enqueue('telegram', 'sync_product', ['product_id' => $switchPid], 'sync:telegram:' . $switchPid);
    $jobIds[] = $switchSync;
    OSH_Plugin::processJob($switchSync);
    $switchRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $switchSync));
    $switchState = OSH_Channel_State::get($switchPid, 0, 'telegram');
    osh_check('adding a photo to a published text post requires explicit republish', $switchRow && $switchRow->status === 'failed' && str_contains((string) $switchRow->error, 'رسانه پیام منتشرشده') && $switchState && $switchState->state === 'published' && OSH_Channel_State::drifted($switchState), [$switchRow, $switchState]);

    // 7. HTTP 200 with ok:false is a failure, never a false success.
    $okFalseProduct = $makePublishable();
    $okFalsePid = $okFalseProduct->get_id();
    $priceFor($okFalsePid);
    add_filter('pre_http_request', $capture(200, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']), 10, 3);
    $okFalseJob = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $okFalsePid], 'publish:telegram:' . $okFalsePid);
    $jobIds[] = $okFalseJob;
    OSH_Plugin::processJob($okFalseJob);
    remove_all_filters('pre_http_request');
    $okFalseRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $okFalseJob));
    $okFalseState = OSH_Channel_State::get($okFalsePid, 0, 'telegram');
    osh_check('HTTP 200 with ok:false fails the job and state', $okFalseRow && $okFalseRow->status === 'failed' && $okFalseState && $okFalseState->state === 'failed' && str_contains((string) $okFalseRow->error, 'HTTP 200'), [$okFalseRow, $okFalseState]);

    // 8. A definitive 400 media rejection safely falls back to a text send.
    $fallbackProduct = $makePublishable(['image_id' => $pngId]);
    $fallbackPid = $fallbackProduct->get_id();
    $priceFor($fallbackPid);
    $requests = [];
    $fallbackMock = static function ($preempt, $args, $url) use (&$requests) {
        $requests[] = ['url' => (string) $url, 'body' => $args['body'] ?? []];
        if (str_ends_with((string) $url, '/sendPhoto')) {
            return ['response' => ['code' => 400, 'message' => 'Bad Request'], 'body' => wp_json_encode(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: wrong type of the web page content']), 'headers' => [], 'cookies' => []];
        }
        return ['response' => ['code' => 200, 'message' => 'OK'], 'body' => wp_json_encode(['ok' => true, 'result' => ['message_id' => 901]]), 'headers' => [], 'cookies' => []];
    };
    add_filter('pre_http_request', $fallbackMock, 10, 3);
    $fallbackJob = OSH_Plugin::enqueue('telegram', 'publish_product', ['product_id' => $fallbackPid], 'publish:telegram:' . $fallbackPid);
    $jobIds[] = $fallbackJob;
    OSH_Plugin::processJob($fallbackJob);
    remove_all_filters('pre_http_request');
    $fallbackRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$J} WHERE id = %d", $fallbackJob));
    $fallbackState = OSH_Channel_State::get($fallbackPid, 0, 'telegram');
    osh_check('definitive 400 media rejection falls back to sendMessage', $fallbackRow && $fallbackRow->status === 'done' && count($requests) === 2 && str_ends_with($requests[0]['url'], '/sendPhoto') && str_ends_with($requests[1]['url'], '/sendMessage'), [$fallbackRow, $requests]);
    osh_check('fallback records remote_kind text and remote identity text', $fallbackState && $fallbackState->remote_kind === 'text' && OSH_Media::remoteIdentity($fallbackPid, 'telegram') === 'text', $fallbackState);

    // 9. Upload validation rejects disguised SVG/HTML/text and accepts real files.
    $tmpDir = wp_upload_dir()['basedir'] . '/osh-test-media';
    wp_mkdir_p($tmpDir);
    $write = static function (string $name, string $content) use ($tmpDir): string {
        $path = $tmpDir . '/' . $name;
        file_put_contents($path, $content);
        return $path;
    };
    $disguisedSvg = $write('evil.jpg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    $check = OSH_Media::validateUpload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $disguisedSvg, 'name' => 'evil.jpg', 'size' => filesize($disguisedSvg)], 'photo');
    osh_check('a renamed SVG is rejected as a photo', empty($check['ok']), $check);
    $htmlPhoto = $write('evil2.png', '<html><body>not an image</body></html>');
    $check = OSH_Media::validateUpload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $htmlPhoto, 'name' => 'evil2.png', 'size' => filesize($htmlPhoto)], 'photo');
    osh_check('an HTML file renamed to PNG is rejected', empty($check['ok']), $check);
    $realPng = $write('real.png', $png1x1);
    $check = OSH_Media::validateUpload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $realPng, 'name' => 'real.png', 'size' => filesize($realPng)], 'photo');
    osh_check('a real PNG upload is accepted', !empty($check['ok']) && $check['mime'] === 'image/png', $check);
    $fakeVideo = $write('fake.mp4', 'this is not a video at all');
    $check = OSH_Media::validateUpload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $fakeVideo, 'name' => 'fake.mp4', 'size' => filesize($fakeVideo)], 'video');
    osh_check('a renamed text file is rejected as a video', empty($check['ok']), $check);
    $realMp4 = $write('real.mp4', "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat("\x00", 64));
    $check = OSH_Media::validateUpload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $realMp4, 'name' => 'real.mp4', 'size' => filesize($realMp4)], 'video');
    osh_check('a real MP4 header is accepted as video', !empty($check['ok']) && $check['mime'] === 'video/mp4', $check);
    $realWebm = $write('real.webm', "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04" . str_repeat("\x00", 64));
    $check = OSH_Media::validateUpload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $realWebm, 'name' => 'real.webm', 'size' => filesize($realWebm)], 'video');
    osh_check('a real WebM EBML header is accepted as video', !empty($check['ok']) && $check['mime'] === 'video/webm', $check);
    $emptyPhoto = $write('empty.png', '');
    $check = OSH_Media::validateUpload(['error' => UPLOAD_ERR_OK, 'tmp_name' => $emptyPhoto, 'name' => 'empty.png', 'size' => 0], 'photo');
    osh_check('an empty upload is rejected', empty($check['ok']), $check);
    foreach (glob($tmpDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($tmpDir);

    // 10. Media handler: validation, audit and remove/URL semantics.
    $nonce = wp_create_nonce('osh_save_product_media');
    $handlerProduct = $makePublishable(['image_id' => $svgId]);
    $handlerPid = $handlerProduct->get_id();
    $priceFor($handlerPid);
    $badUrl = osh_post([OSH_Plugin::class, 'saveProductMedia'], [
        'osh_nonce' => $nonce,
        'product_id' => $handlerPid,
        'photo_id' => $svgId,
        'video_url' => 'https://youtu.be/not-a-file',
        'video_id' => 0,
    ]);
    $badAudit = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$AUDIT} WHERE action = 'product_media_rejected' AND object_id = %d", $handlerPid));
    osh_check('media handler rejects an invalid video page link with a Persian error', ($badUrl['type'] ?? '') === 'error' && str_contains((string) ($badUrl['notice'] ?? ''), 'لینک ویدیو') && $badAudit >= 1 && get_post_meta($handlerPid, OSH_Media::META_VIDEO_URL, true) === '', [$badUrl, $badAudit]);
    $atomicBad = osh_post([OSH_Plugin::class, 'saveProductMedia'], [
        'osh_nonce' => $nonce,
        'product_id' => $handlerPid,
        'photo_id' => $svgId,
        'video_url' => 'https://youtu.be/not-a-file',
        'video_id' => 0,
        'remove_photo' => '1',
    ]);
    osh_check('a rejected video does not apply the photo removal of the same request', ($atomicBad['type'] ?? '') === 'error' && (int) wc_get_product($handlerPid)->get_image_id() === $svgId, [$atomicBad, (int) wc_get_product($handlerPid)->get_image_id()]);
    $validSave = osh_post([OSH_Plugin::class, 'saveProductMedia'], [
        'osh_nonce' => $nonce,
        'product_id' => $handlerPid,
        'photo_id' => $pngId,
        'video_url' => 'https://cdn.example.com/handler.mov',
        'video_id' => 0,
    ]);
    $handlerMedia = OSH_Media::mediaFor(wc_get_product($handlerPid));
    $savedAudit = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$AUDIT} WHERE action = 'product_media_saved' AND object_id = %d", $handlerPid));
    osh_check('media handler saves a valid photo and direct video URL', ($validSave['type'] ?? '') === 'success' && (int) wc_get_product($handlerPid)->get_image_id() === $pngId && $handlerMedia['mode'] === 'video' && ($handlerMedia['video']['url'] ?? '') === 'https://cdn.example.com/handler.mov' && $savedAudit >= 1, [$validSave, $handlerMedia]);
    $removeSave = osh_post([OSH_Plugin::class, 'saveProductMedia'], [
        'osh_nonce' => $nonce,
        'product_id' => $handlerPid,
        'photo_id' => $pngId,
        'video_url' => 'https://cdn.example.com/handler.mov',
        'video_id' => 0,
        'remove_photo' => '1',
        'remove_video' => '1',
    ]);
    $afterRemove = wc_get_product($handlerPid);
    $afterMedia = OSH_Media::mediaFor($afterRemove);
    osh_check('media handler removes both photo and video on explicit choice', ($removeSave['type'] ?? '') === 'success' && (int) $afterRemove->get_image_id() === 0 && get_post_meta($handlerPid, OSH_Media::META_VIDEO_URL, true) === '' && get_post_meta($handlerPid, OSH_Media::META_VIDEO_ID, true) === '' && $afterMedia['mode'] === 'text', [$removeSave, $afterMedia]);
    $svgReject = osh_post([OSH_Plugin::class, 'saveProductMedia'], [
        'osh_nonce' => $nonce,
        'product_id' => $handlerPid,
        'photo_id' => $svgId,
        'video_url' => '',
        'video_id' => 0,
    ]);
    osh_check('media handler refuses an SVG attachment as product photo', ($svgReject['type'] ?? '') === 'error' && (int) wc_get_product($handlerPid)->get_image_id() === 0, $svgReject);

    // 11. Fingerprint includes media identity so changing video detects drift.
    $fpProduct = $makePublishable();
    $fpPid = $fpProduct->get_id();
    $beforeFp = OSH_Channel_State::fingerprint(wc_get_product($fpPid), 'telegram');
    update_post_meta($fpPid, OSH_Media::META_VIDEO_URL, 'https://cdn.example.com/one.mp4');
    $midFp = OSH_Channel_State::fingerprint(wc_get_product($fpPid), 'telegram');
    update_post_meta($fpPid, OSH_Media::META_VIDEO_URL, 'https://cdn.example.com/two.mp4');
    $afterFp = OSH_Channel_State::fingerprint(wc_get_product($fpPid), 'telegram');
    osh_check('fingerprint changes when photo/video media changes', $beforeFp !== $midFp && $midFp !== $afterFp, [$beforeFp, $midFp, $afterFp]);

    // 12. Channel state accepts video as a remote kind and rejects unknown kinds.
    OSH_Channel_State::record($fpPid, 0, 'telegram', 'published', ['remote_id' => '55', 'remote_kind' => 'video']);
    $videoState = OSH_Channel_State::get($fpPid, 0, 'telegram');
    OSH_Channel_State::record($fpPid, 0, 'telegram', 'published', ['remote_id' => '55', 'remote_kind' => 'bogus']);
    $bogusState = OSH_Channel_State::get($fpPid, 0, 'telegram');
    osh_check('channel state stores video and rejects unknown remote kinds', $videoState && $videoState->remote_kind === 'video' && $bogusState && $bogusState->remote_kind === '', [$videoState, $bogusState]);
} finally {
    remove_all_filters('pre_http_request');
    OSH_Plugin::updateChannel('telegram', $oldSettings, $oldStatus);
    foreach (array_unique(array_filter($jobIds)) as $jobId) {
        if (function_exists('as_unschedule_action')) {
            as_unschedule_action('osh_process_job', [$jobId], 'omniseller-hub');
        }
        wp_clear_scheduled_hook('osh_process_job', [$jobId]);
        $wpdb->delete($J, ['id' => $jobId]);
    }
    foreach (array_unique(array_filter($productIds)) as $pid) {
        $wpdb->delete($CS, ['product_id' => $pid]);
        $wpdb->delete($CP, ['product_id' => $pid]);
        $wpdb->delete($J, ['dedupe_key' => 'sync:telegram:' . $pid]);
        $p = wc_get_product($pid);
        if ($p) {
            $p->delete(true);
        }
    }
    foreach (array_unique(array_filter($attachmentIds)) as $attachmentId) {
        wp_delete_attachment($attachmentId, true);
    }
}
osh_summary();
