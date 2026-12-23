<?php
/**
 * Channel connector contract and the built-in registry.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

interface OSH_Connector_Contract
{
    public function key(): string;

    public function label(): string;

    /** @return string[] e.g. push_product, push_price, push_stock, pull_orders, feed, test */
    public function capabilities(): array;

    /** Real configuration and proof, never inferred from a stored secret. @return array{configured:bool, verified:bool, detail:string} */
    public function status(): array;

    /** Performs a real connectivity check when the channel supports one. @return array{ok:bool, error?:string, detail?:string} */
    public function test(): array;

    /** Executes a queued channel action. @return array{ok:bool, error?:string, retryable?:bool, retry_after?:int, external_id?:string} */
    public function deliver(string $action, array $payload): array;
}

abstract class OSH_Connector_Base implements OSH_Connector_Contract
{
    public function capabilities(): array
    {
        return [];
    }

    public function status(): array
    {
        return ['configured' => false, 'verified' => false, 'detail' => __('کانال تنظیم نشده است', 'omniseller-hub')];
    }

    public function test(): array
    {
        return ['ok' => false, 'error' => __('تست اتصال برای این کانال پیاده‌سازی نشده است.', 'omniseller-hub')];
    }

    public function deliver(string $action, array $payload): array
    {
        return ['ok' => false, 'error' => __('اقدام پشتیبانی نمی‌شود: ', 'omniseller-hub') . $action, 'retryable' => false];
    }
}

final class OSH_WooCommerce_Connector extends OSH_Connector_Base
{
    public function key(): string
    {
        return 'woocommerce';
    }

    public function label(): string
    {
        return __('ووکامرس (بومی)', 'omniseller-hub');
    }

    public function capabilities(): array
    {
        return ['catalog', 'test'];
    }

    public function status(): array
    {
        $ok = OSH_Plugin::wooActive();
        return ['configured' => $ok, 'verified' => $ok, 'detail' => $ok ? __('فعال؛ منبع موجودی اصلی', 'omniseller-hub') : __('ووکامرس غیرفعال است', 'omniseller-hub')];
    }

    public function test(): array
    {
        return $this->status()['verified']
            ? ['ok' => true, 'detail' => __('ووکامرس فعال است.', 'omniseller-hub')]
            : ['ok' => false, 'error' => __('ووکامرس فعال نیست.', 'omniseller-hub')];
    }
}

/**
 * Shared publish/edit transport for Telegram-compatible messenger APIs.
 *
 * Telegram and Bale use the same method names and response envelope but a
 * different API host, so all transport and verification logic lives here and
 * each connector only supplies its host, label and storage keys.
 */
abstract class OSH_Messaging_Connector extends OSH_Connector_Base
{
    /** API host without a trailing slash, e.g. https://api.telegram.org */
    abstract protected function apiBase(): string;

    public function capabilities(): array
    {
        return ['push_product', 'sync_product', 'unpublish_product', 'push_announcement', 'inline_link_button', 'test'];
    }

    protected function settings(): array
    {
        $channel = OSH_Plugin::channel($this->key());
        return $channel ? (json_decode((string) $channel->settings, true) ?: []) : [];
    }

    protected function verifiedOption(): string
    {
        return 'osh_' . $this->key() . '_verification';
    }

    protected function credentials(): array
    {
        return [OSH_Plugin::channelToken($this->key()), (string) ($this->settings()['chat_id'] ?? '')];
    }

    protected function credentialFingerprint(string $token, string $chat): string
    {
        return hash('sha256', $this->key() . '|' . $token . '|' . $chat);
    }

    protected function redactToken(string $text, string $token): string
    {
        if ($token === '') {
            return $text;
        }
        return str_replace([$token, rawurlencode($token)], '[REDACTED]', $text);
    }

    /** Clears stored verification for the current credentials before a new test run. */
    protected function clearVerification(string $fingerprint): void
    {
        $stored = get_option($this->verifiedOption(), []);
        if (is_array($stored) && isset($stored['fingerprint']) && hash_equals((string) $stored['fingerprint'], $fingerprint)) {
            delete_option($this->verifiedOption());
        }
    }

    public function status(): array
    {
        [$token, $chat] = $this->credentials();
        $configured = $token !== '' && $chat !== '';
        $verified = false;
        $accessVerified = true;
        $verifiedAt = 0;
        if ($configured) {
            $stored = get_option($this->verifiedOption(), []);
            if (is_array($stored) && isset($stored['fingerprint']) && isset($stored['verified_at'])) {
                $fingerprint = $this->credentialFingerprint($token, $chat);
                if (hash_equals((string) $stored['fingerprint'], $fingerprint)) {
                    $verified = true;
                    $accessVerified = !array_key_exists('access_verified', $stored) || !empty($stored['access_verified']);
                    $verifiedAt = (int) $stored['verified_at'];
                }
            }
        }
        $detail = !$configured
            ? __('تنظیم‌نشده (توکن یا مقصد نیست)', 'omniseller-hub')
            : ($verified
                ? ($accessVerified
                    ? __('اتصال تأییدشده با آزمایش اتصال در ', 'omniseller-hub') . OSH_Utils::jdate(wp_date('Y-m-d H:i:s', $verifiedAt))
                    : __('توکن و مقصد تأییدشده در ', 'omniseller-hub') . OSH_Utils::jdate(wp_date('Y-m-d H:i:s', $verifiedAt)) . __('؛ مجوز ارسال کانال هنوز تأیید نشده', 'omniseller-hub'))
                : __('تنظیم‌شده؛ تأیید اتصال (توکن و دسترسی کانال) برای این تنظیمات ثبت نشده یا معتبر نیست', 'omniseller-hub'));
        return ['configured' => $configured, 'verified' => $verified, 'detail' => $detail];
    }

    /**
     * Verifies the token, the destination chat and, when the messenger exposes
     * it, that this bot actually has posting rights there. Token validity alone
     * is not a successful test.
     */
    public function test(): array
    {
        [$token, $chat] = $this->credentials();
        $chat = trim($chat);
        if ($token !== '' && $chat !== '') {
            $this->clearVerification($this->credentialFingerprint($token, $chat));
        }
        if ($token === '') {
            return ['ok' => false, 'error' => __('توکن ', 'omniseller-hub') . $this->label() . __(' موجود نیست.', 'omniseller-hub')];
        }
        $bot = $this->apiGet('getMe');
        if (empty($bot['ok'])) {
            return ['ok' => false, 'error' => __('توکن ', 'omniseller-hub') . $this->label() . __(' معتبر نیست: ', 'omniseller-hub') . $bot['error']];
        }
        $botId = (int) ($bot['result']['id'] ?? 0);
        $botUsername = (string) ($bot['result']['username'] ?? '');
        if ($botId <= 0) {
            return ['ok' => false, 'error' => __('پاسخ getMe شناسه ربات معتبر نداشت.', 'omniseller-hub')];
        }
        if ($chat === '') {
            return ['ok' => false, 'error' => __('توکن معتبر است، اما شناسه کانال/گروه مقصد تنظیم نشده است؛ دسترسی کانال تأیید نشد.', 'omniseller-hub')];
        }
        $chatInfo = $this->apiGet('getChat', ['chat_id' => $chat]);
        if (empty($chatInfo['ok'])) {
            return ['ok' => false, 'error' => __('دسترسی به کانال/گروه مقصد تأیید نشد: ', 'omniseller-hub') . $chatInfo['error']];
        }
        $chatType = (string) ($chatInfo['result']['type'] ?? '');
        $chatTitle = (string) ($chatInfo['result']['title'] ?? $chatInfo['result']['username'] ?? __('کانال/گروه مقصد', 'omniseller-hub'));
        if (!in_array($chatType, ['channel', 'supergroup', 'group'], true)) {
            return ['ok' => false, 'error' => __('مقصد انتخاب‌شده کانال یا گروه نیست (نوع: ', 'omniseller-hub') . ($chatType ?: __('نامشخص', 'omniseller-hub')) . ').'];
        }
        $memberInfo = $this->apiGet('getChatMember', ['chat_id' => $chat, 'user_id' => $botId]);
        $accessVerified = false;
        if (empty($memberInfo['ok'])) {
            if (!$this->memberCheckUnsupported($memberInfo)) {
                return ['ok' => false, 'error' => __('دسترسی ربات به کانال/گروه «', 'omniseller-hub') . $chatTitle . __('» تأیید نشد: ', 'omniseller-hub') . $memberInfo['error']];
            }
            // Bale documents channel/group management APIs, but a deployment may
            // not expose getChatMember. Token and destination are still proven;
            // posting rights become proven by the first real send instead.
        } else {
            $member = $memberInfo['result'];
            $status = (string) ($member['status'] ?? '');
            $canPost = !array_key_exists('can_post_messages', $member) || !empty($member['can_post_messages']);
            $canSend = !array_key_exists('can_send_messages', $member) || !empty($member['can_send_messages']);
            if ($chatType === 'channel') {
                $allowed = in_array($status, ['creator', 'administrator'], true) && $canPost;
            } else {
                $allowed = in_array($status, ['creator', 'administrator', 'member'], true)
                    || ($status === 'restricted' && $canSend);
            }
            if (!$allowed) {
                $reason = $status === '' ? __('وضعیت ربات نامشخص است', 'omniseller-hub') : __('وضعیت ربات: ', 'omniseller-hub') . $status;
                if ($chatType === 'channel' && in_array($status, ['creator', 'administrator'], true) && !$canPost) {
                    $reason .= __('؛ can_post_messages=false', 'omniseller-hub');
                } elseif ($chatType === 'channel') {
                    $reason .= __('؛ ربات باید مدیر کانال با اجازه ارسال باشد', 'omniseller-hub');
                } elseif ($status === 'restricted' && !$canSend) {
                    $reason .= __('؛ ارسال پیام برای ربات محدود شده است', 'omniseller-hub');
                }
                return ['ok' => false, 'error' => __('ربات به انتشار در «', 'omniseller-hub') . $chatTitle . __('» دسترسی ندارد (', 'omniseller-hub') . $reason . ').'];
            }
            $accessVerified = true;
        }
        update_option($this->verifiedOption(), [
            'fingerprint' => $this->credentialFingerprint($token, $chat),
            'verified_at' => time(),
            'access_verified' => $accessVerified,
        ], false);
        return [
            'ok' => true,
            'detail' => $accessVerified
                ? sprintf(
                    __('اتصال %s تأیید شد: توکن ربات%s معتبر است و ربات دسترسی انتشار در «%s» را دارد.', 'omniseller-hub'),
                    $this->label(),
                    $botUsername !== '' ? ' @' . $botUsername : '',
                    $chatTitle
                )
                : sprintf(
                    __('توکن %s معتبر است و مقصد «%s» شناسایی شد؛ این API بررسی مجوز ارسال (getChatMember) را ارائه نکرد، بنابراین مجوز انتشار فقط با نخستین ارسال واقعی مشخص می‌شود.', 'omniseller-hub'),
                    $this->label(),
                    $chatTitle
                ),
        ];
    }

    /**
     * True only when the API rejected getChatMember as an unknown method rather
     * than as a denial. Telegram/Bale denials such as "user not found",
     * "member not found" or "chat not found" must never be mistaken for a
     * missing method, otherwise a bot without posting rights would verify.
     */
    protected function memberCheckUnsupported(array $response): bool
    {
        $error = trim((string) ($response['error'] ?? ''));
        if ($error === '') {
            return false;
        }
        if (preg_match('/unknown method|method not found|invalid method|not implemented|unsupported/i', $error)) {
            return true;
        }
        // A bare HTTP 404 with no API description means the endpoint itself is absent.
        return (bool) preg_match('/^HTTP\s+404(?:\s+not found)?$/i', $error);
    }

    /** Small messenger GET helper returning a decoded result or a safe error. */
    protected function apiGet(string $method, array $query = []): array
    {
        [$token] = $this->credentials();
        if ($token === '') {
            return ['ok' => false, 'error' => __('توکن موجود نیست.', 'omniseller-hub')];
        }
        $url = $this->apiBase() . '/bot' . $token . '/' . $method;
        if ($query) {
            $url = add_query_arg($query, $url);
        }
        $response = wp_remote_get($url, ['timeout' => 15]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'error' => $this->redactToken($response->get_error_message(), $token)];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);
        if ($code !== 200 || !is_array($decoded) || empty($decoded['ok'])) {
            $description = is_array($decoded) ? (string) ($decoded['description'] ?? '') : '';
            $detail = $description !== ''
                ? $description
                : ($body !== '' ? $this->responseSnippet($body, $token, 160) : __('پاسخ خالی یا نامعتبر', 'omniseller-hub'));
            return ['ok' => false, 'error' => $this->redactToken('HTTP ' . $code . ' ' . $detail, $token)];
        }
        return ['ok' => true, 'result' => is_array($decoded['result'] ?? null) ? $decoded['result'] : []];
    }

    public function deliver(string $action, array $payload): array
    {
        return match ($action) {
            'publish_product' => $this->publish($payload),
            'sync_product' => $this->sync($payload),
            'unpublish_product' => $this->unpublish($payload),
            'announce_campaign' => $this->announce($payload),
            'announce_campaign_edit' => $this->editAnnouncement($payload),
            default => parent::deliver($action, $payload),
        };
    }

    protected function publish(array $payload): array
    {
        $productId = (int) ($payload['product_id'] ?? 0);
        [$token, $chat] = $this->credentials();
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if ($token === '' || $chat === '' || !$product) {
            return ['ok' => false, 'error' => __('توکن، کانال یا محصول موجود نیست', 'omniseller-hub'), 'retryable' => false];
        }
        $check = OSH_Plugin::canPublish(
            $productId,
            $this->key(),
            trim((string) ($payload['caption'] ?? '')) === '',
            (int) ($payload['template_id'] ?? 0)
        );
        if (empty($check['ok'])) {
            return ['ok' => false, 'error' => (string) ($check['reason'] ?? __('محصول آماده انتشار نیست.', 'omniseller-hub')), 'retryable' => false];
        }
        $render = OSH_Templates::renderForProduct(
            $product,
            $this->key(),
            (int) ($payload['template_id'] ?? 0),
            (string) ($payload['caption'] ?? '')
        );
        if (empty($render['ok'])) {
            return ['ok' => false, 'error' => (string) ($render['error'] ?? implode(' ', (array) ($render['warnings'] ?? []))), 'retryable' => false];
        }
        $caption = (string) $render['text'];
        $fingerprint = OSH_Channel_State::fingerprint($product, $this->key());
        $media = OSH_Media::mediaFor($product);
        $mode = (string) $media['mode'];
        $buttonUrl = OSH_Tracking::publicLink($product, $this->key());
        $buttonFallback = false;
        $response = $this->sendDelivery($mode, $media, $token, $chat, $caption, $buttonUrl);
        $result = $this->classify($response, false, '', '', $mode, $fingerprint, $token);
        // A definitive inline-button rejection (for example a channel API that
        // refuses reply_markup) is retried once without the button. The first
        // request was definitively rejected, so no duplicate message is created.
        if (empty($result['ok']) && $buttonUrl !== '' && $this->definitiveButtonFailure($result)) {
            $response = $this->sendDelivery($mode, $media, $token, $chat, $caption, '');
            $result = $this->classify($response, false, '', '', $mode, $fingerprint, $token);
            $buttonFallback = !empty($result['ok']);
            if ($buttonFallback) {
                $result['button_fallback'] = true;
            }
        }
        // A definitive media rejection (for example a video link the host
        // refused) safely falls back to a plain text message. Ambiguous
        // outcomes never retry as text because the first send may have won.
        if (empty($result['ok']) && $mode !== 'text' && $this->definitiveMediaFailure($result)) {
            $fallback = $this->sendDelivery('text', $media, $token, $chat, $caption, $buttonFallback ? '' : $buttonUrl);
            $result = $this->classify($fallback, false, '', '', 'text', $fingerprint, $token);
            if (empty($result['ok']) && !$buttonFallback && $buttonUrl !== '' && $this->definitiveButtonFailure($result)) {
                $fallback = $this->sendDelivery('text', $media, $token, $chat, $caption, '');
                $result = $this->classify($fallback, false, '', '', 'text', $fingerprint, $token);
                $buttonFallback = !empty($result['ok']);
                if ($buttonFallback) {
                    $result['button_fallback'] = true;
                }
            }
            if (!empty($result['ok'])) {
                $result['media_fallback'] = true;
            }
        }
        if (!empty($result['ok'])) {
            OSH_Media::rememberRemoteIdentity($productId, $this->key(), (string) ($result['remote_kind'] ?? 'text') === 'text' ? 'text' : (string) $media['identity']);
        }
        return $result;
    }

    /** Inline URL button payload shared by Telegram and Bale. */
    protected function replyMarkup(string $url): string
    {
        return $this->replyMarkupButtons([[
            'text' => __('مشاهده محصول و ثبت سفارش', 'omniseller-hub'),
            'url' => $url,
        ]]);
    }

    /**
     * Builds one inline-keyboard row per button. Only absolute public URLs are
     * accepted; invalid buttons are dropped instead of sending a broken link.
     *
     * @param array<int, array{text?:string, url?:string}> $buttons
     */
    protected function replyMarkupButtons(array $buttons): string
    {
        $rows = [];
        foreach ($buttons as $button) {
            if (!is_array($button)) {
                continue;
            }
            $text = trim((string) ($button['text'] ?? ''));
            $url = trim((string) ($button['url'] ?? ''));
            if ($text === '' || $url === '' || !OSH_Tracking::isPublicUrl($url)) {
                continue;
            }
            $rows[] = [[
                'text' => mb_substr($text, 0, 64),
                'url' => $url,
            ]];
        }
        if (!$rows) {
            return '';
        }
        return (string) wp_json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }

    /** Sends the rendered caption with the chosen media mode and optional URL button/markup. */
    protected function sendDelivery(string $mode, array $media, string $token, string $chat, string $caption, string $buttonUrl = '', string $markupOverride = '')
    {
        $canButton = in_array('inline_link_button', $this->capabilities(), true);
        $markup = '';
        if ($canButton) {
            $markup = $markupOverride !== ''
                ? $markupOverride
                : ($buttonUrl !== '' ? $this->replyMarkup($buttonUrl) : '');
        }
        $extra = $markup !== '' ? ['reply_markup' => $markup] : [];
        if ($mode === 'video' && !empty($media['video']['ok'])) {
            return wp_remote_post($this->apiBase() . '/bot' . $token . '/sendVideo', [
                'timeout' => 45,
                'body' => ['chat_id' => $chat, 'video' => (string) $media['video']['url'], 'caption' => $caption, 'supports_streaming' => true] + $extra
            ]);
        }
        if ($mode === 'photo' && !empty($media['photo']['ok'])) {
            return wp_remote_post($this->apiBase() . '/bot' . $token . '/sendPhoto', [
                'timeout' => 30,
                'body' => ['chat_id' => $chat, 'photo' => (string) $media['photo']['url'], 'caption' => $caption] + $extra
            ]);
        }
        return wp_remote_post($this->apiBase() . '/bot' . $token . '/sendMessage', [
            'timeout' => 20,
            'body' => ['chat_id' => $chat, 'text' => $caption, 'disable_web_page_preview' => false] + $extra
        ]);
    }

    /** True only when the API clearly rejected reply_markup and sent nothing. */
    protected function definitiveButtonFailure(array $result): bool
    {
        if (!empty($result['ambiguous']) || !empty($result['retryable'])) {
            return false;
        }
        $status = (int) ($result['http_status'] ?? 0);
        $apiCode = (int) ($result['api_error_code'] ?? 0);
        $definitive = in_array($status, [400, 404, 422], true)
            || ($status === 200 && in_array($apiCode, [0, 400, 404, 422], true));
        $error = (string) ($result['error'] ?? '');
        if (!$definitive || $error === '') {
            return false;
        }
        return (bool) preg_match('/reply_markup|inline[_ ]keyboard|inline keyboard|button|BUTTON_URL|keyboard/i', $error);
    }

    /** Sends a standalone campaign announcement text as a plain message. */
    protected function announce(array $payload): array
    {
        [$token, $chat] = $this->credentials();
        $text = trim((string) ($payload['text'] ?? ''));
        if ($token === '' || $chat === '') {
            return ['ok' => false, 'error' => __('توکن یا کانال مقصد موجود نیست', 'omniseller-hub'), 'retryable' => false];
        }
        if ($text === '') {
            return ['ok' => false, 'error' => __('متن اطلاعیه خالی است', 'omniseller-hub'), 'retryable' => false];
        }
        if (mb_strlen($text) > OSH_Templates::TEXT_LIMIT) {
            return ['ok' => false, 'error' => __('متن اطلاعیه از محدودیت مجاز بیشتر است', 'omniseller-hub'), 'retryable' => false];
        }
        $buttons = is_array($payload['buttons'] ?? null) ? $payload['buttons'] : [];
        $buttonUrl = trim((string) ($payload['button_url'] ?? ''));
        if (!$buttons && $buttonUrl !== '') {
            $buttons = [['text' => __('مشاهده محصول و ثبت سفارش', 'omniseller-hub'), 'url' => $buttonUrl]];
        }
        $markup = in_array('inline_link_button', $this->capabilities(), true) ? $this->replyMarkupButtons($buttons) : '';
        $response = $this->sendDelivery('text', [], $token, $chat, $text, '', $markup);
        $result = $this->classify($response, false, '', '', 'text', '', $token);
        if (empty($result['ok']) && $markup !== '' && $this->definitiveButtonFailure($result)) {
            $response = $this->sendDelivery('text', [], $token, $chat, $text, '', '');
            $result = $this->classify($response, false, '', '', 'text', '', $token);
            if (!empty($result['ok'])) {
                $result['button_fallback'] = true;
            }
        }
        return $result;
    }

    /** Edits an existing announcement message; never creates a second message. */
    protected function editAnnouncement(array $payload): array
    {
        [$token, $chat] = $this->credentials();
        $remoteId = trim((string) ($payload['remote_id'] ?? ''));
        $text = trim((string) ($payload['text'] ?? ''));
        if ($token === '' || $chat === '' || $remoteId === '') {
            return ['ok' => false, 'error' => __('پیام موجود یا مقصد برای ویرایش پیدا نشد', 'omniseller-hub'), 'retryable' => false];
        }
        if ($text === '') {
            return ['ok' => false, 'error' => __('متن ویرایش خالی است', 'omniseller-hub'), 'retryable' => false];
        }
        if (mb_strlen($text) > OSH_Templates::TEXT_LIMIT) {
            return ['ok' => false, 'error' => __('متن اطلاعیه از محدودیت مجاز بیشتر است', 'omniseller-hub'), 'retryable' => false];
        }
        $buttons = is_array($payload['buttons'] ?? null) ? $payload['buttons'] : [];
        $markup = in_array('inline_link_button', $this->capabilities(), true) ? $this->replyMarkupButtons($buttons) : '';
        $body = ['chat_id' => $chat, 'message_id' => $remoteId, 'text' => $text, 'disable_web_page_preview' => false];
        if ($markup !== '') {
            $body['reply_markup'] = $markup;
        }
        $response = wp_remote_post($this->apiBase() . '/bot' . $token . '/editMessageText', [
            'timeout' => 20,
            'body' => $body,
        ]);
        $result = $this->classify($response, true, $remoteId, 'text', 'text', '', $token);
        if (empty($result['ok']) && $markup !== '' && $this->definitiveButtonFailure($result)) {
            unset($body['reply_markup']);
            $response = wp_remote_post($this->apiBase() . '/bot' . $token . '/editMessageText', [
                'timeout' => 20,
                'body' => $body,
            ]);
            $result = $this->classify($response, true, $remoteId, 'text', 'text', '', $token);
            if (!empty($result['ok'])) {
                $result['button_fallback'] = true;
            }
        }
        if (!empty($result['ok'])) {
            $result['external_id'] = $remoteId;
        }
        return $result;
    }

    /** True only when the API clearly rejected the media payload and sent nothing. */
    protected function definitiveMediaFailure(array $result): bool
    {
        if (!empty($result['ambiguous']) || !empty($result['retryable'])) {
            return false;
        }
        $status = (int) ($result['http_status'] ?? 0);
        return in_array($status, [400, 413, 415, 422], true);
    }

    protected function sync(array $payload): array
    {
        $productId = (int) ($payload['product_id'] ?? 0);
        [$token, $chat] = $this->credentials();
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        $state = OSH_Channel_State::get($productId, 0, $this->key());
        if ($token === '' || $chat === '' || !$product) {
            return ['ok' => false, 'error' => __('توکن، کانال یا محصول موجود نیست', 'omniseller-hub'), 'retryable' => false];
        }
        if (!$state || (string) $state->remote_id === '') {
            return ['ok' => false, 'error' => __('ابتدا محصول را منتشر کنید.', 'omniseller-hub'), 'retryable' => false];
        }
        if ($product->get_status() !== 'publish') {
            return $this->unpublish(['remote_id' => (string) $state->remote_id]);
        }
        $settings = $this->settings();
        if (!$product->is_in_stock() && ($settings['stock_action'] ?? 'update') === 'unpublish') {
            return $this->unpublish(['remote_id' => (string) $state->remote_id]);
        }
        $publicLink = OSH_Tracking::publicLink($product, $this->key());
        if ($publicLink === '') {
            return ['ok' => false, 'error' => __('نشانی عمومی محصول معتبر نیست؛ در محیط واقعی بدون نشانی عمومی قابل انتشار، ارسال متوقف می‌شود.', 'omniseller-hub'), 'retryable' => false];
        }
        $render = OSH_Templates::renderForProduct(
            $product,
            $this->key(),
            (int) ($payload['template_id'] ?? 0),
            (string) ($payload['caption'] ?? ''),
            false
        );
        if (empty($render['ok'])) {
            return ['ok' => false, 'error' => (string) ($render['error'] ?? implode(' ', (array) ($render['warnings'] ?? []))), 'retryable' => false];
        }
        $caption = (string) $render['text'];
        $kind = in_array((string) $state->remote_kind, ['photo', 'video', 'text'], true) ? (string) $state->remote_kind : 'text';
        $media = OSH_Media::mediaFor($product);
        $localMode = (string) $media['mode'];
        // Editing a caption can never replace the photo/video attached to an
        // already published message. Never delete or repost silently; explain
        // that the manager must remove the old post and publish again.
        if ($localMode !== $kind) {
            return [
                'ok' => false,
                'error' => __('رسانه پیام منتشرشده (', 'omniseller-hub') . OSH_Media::modeLabel($kind) . __(') با رسانه فعلی محصول (', 'omniseller-hub') . OSH_Media::modeLabel($localMode) . __(') یکی نیست. ویرایش کپشن عکس یا ویدیو را عوض نمی‌کند؛ ابتدا پیام قبلی را از کانال بردار و بعد محصول را دوباره منتشر کن.', 'omniseller-hub'),
                'retryable' => false,
                'media_changed' => true,
            ];
        }
        $remoteIdentity = OSH_Media::remoteIdentity($productId, $this->key());
        if ($localMode !== 'text' && $remoteIdentity !== '' && $remoteIdentity !== (string) $media['identity']) {
            return [
                'ok' => false,
                'error' => __('عکس یا ویدیوی محصول بعد از انتشار عوض شده است. ویرایش کپشن رسانه پیام قبلی را تغییر نمی‌دهد؛ ابتدا پیام قبلی را از کانال بردار و بعد محصول را دوباره منتشر کن.', 'omniseller-hub'),
                'retryable' => false,
                'media_changed' => true,
            ];
        }
        $fingerprint = OSH_Channel_State::fingerprint($product, $this->key());
        $body = ['chat_id' => $chat, 'message_id' => (string) $state->remote_id];
        if (in_array($kind, ['photo', 'video'], true)) {
            $body['caption'] = $caption;
            $method = 'editMessageCaption';
        } else {
            $body['text'] = $caption;
            $body['disable_web_page_preview'] = false;
            $method = 'editMessageText';
        }
        $withMarkup = in_array('inline_link_button', $this->capabilities(), true);
        if ($withMarkup) {
            $body['reply_markup'] = $this->replyMarkup($publicLink);
        }
        $response = wp_remote_post($this->apiBase() . '/bot' . $token . '/' . $method, ['timeout' => 20, 'body' => $body]);
        $result = $this->classify($response, true, (string) $state->remote_id, $kind, $kind, $fingerprint, $token);
        if (empty($result['ok']) && $withMarkup && $this->definitiveButtonFailure($result)) {
            unset($body['reply_markup']);
            $response = wp_remote_post($this->apiBase() . '/bot' . $token . '/' . $method, ['timeout' => 20, 'body' => $body]);
            $result = $this->classify($response, true, (string) $state->remote_id, $kind, $kind, $fingerprint, $token);
            if (!empty($result['ok'])) {
                $result['button_fallback'] = true;
            }
        }
        if (!empty($result['ok'])) {
            OSH_Media::rememberRemoteIdentity($productId, $this->key(), $localMode === 'text' ? 'text' : (string) $media['identity']);
        }
        return $result;
    }

    /** Removes a published post; the link is never silently left dangling. */
    protected function unpublish(array $payload): array
    {
        [$token, $chat] = $this->credentials();
        $remoteId = (string) ($payload['remote_id'] ?? '');
        if ($token === '' || $chat === '' || $remoteId === '') {
            return ['ok' => false, 'error' => __('پیام منتشرشده یا اتصال کانال برای برداشتن پیام موجود نیست.', 'omniseller-hub'), 'retryable' => false];
        }
        $response = wp_remote_post($this->apiBase() . '/bot' . $token . '/deleteMessage', [
            'timeout' => 20,
            'body' => ['chat_id' => $chat, 'message_id' => $remoteId],
        ]);
        $result = $this->classify($response, false, $remoteId, '', 'text', '', $token);
        if (empty($result['ok'])) {
            return $result;
        }
        return ['ok' => true, 'external_id' => $remoteId, 'state' => 'unpublished'];
    }

    /**
     * Redacted, bounded body snippet safe for logs and admin notices.
     */
    protected function responseSnippet(string $body, string $token, int $limit = 200): string
    {
        $limit = max(0, $limit);
        if ($limit === 0) {
            return '';
        }
        if (function_exists('mb_substr')) {
            $snippet = mb_substr($body, 0, $limit, 'UTF-8');
        } elseif (preg_match('/^.{0,' . $limit . '}/us', $body, $match) === 1) {
            $snippet = (string) $match[0];
        } else {
            $snippet = substr($body, 0, $limit);
        }
        if (function_exists('wp_check_invalid_utf8')) {
            $snippet = (string) wp_check_invalid_utf8($snippet, true);
        }
        return $this->redactToken($snippet, $token);
    }

    /** Numeric Retry-After seconds from the JSON envelope or HTTP header. */
    protected function retryAfterSeconds(array $decoded, $response): int
    {
        $parameters = is_array($decoded['parameters'] ?? null) ? $decoded['parameters'] : [];
        $retryAfter = (int) ($parameters['retry_after'] ?? 0);
        if ($retryAfter > 0) {
            return $retryAfter;
        }
        $header = wp_remote_retrieve_header($response, 'retry-after');
        if (is_array($header)) {
            $header = reset($header);
        }
        $header = is_scalar($header) ? trim((string) $header) : '';
        return $header !== '' && ctype_digit($header) ? (int) $header : 0;
    }

    /**
     * A 400 "message is not modified" while editing means the desired state
     * already exists, which is an idempotent success.
     *
     * An HTTP 200 without a parseable JSON envelope is ambiguous for a write:
     * the channel may have accepted the request before the reply was lost.
     * A valid envelope with ok:false is a definitive API rejection.
     */
    protected function classify($response, bool $editing, string $remoteId, string $remoteKind, string $kind, string $fingerprint, string $token = ''): array
    {
        if (is_wp_error($response)) {
            // Any transport error means no API reply was received. A write may
            // still have reached the channel, so it stays unknown and is never
            // resent automatically.
            return [
                'ok' => false,
                'error' => $this->redactToken($response->get_error_message(), $token),
                'retryable' => false,
                'ambiguous' => true,
            ];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);
        $data = is_array($decoded) ? $decoded : [];
        if ($code === 200) {
            if (array_key_exists('ok', $data)) {
                if (!empty($data['ok'])) {
                    $messageId = is_scalar($data['result']['message_id'] ?? null) ? (string) $data['result']['message_id'] : '';
                    return [
                        'ok' => true,
                        'external_id' => $messageId !== '' ? $messageId : $remoteId,
                        'remote_kind' => $kind,
                        'fingerprint' => $fingerprint,
                    ];
                }
                $errorCode = (int) ($data['error_code'] ?? 0);
                $description = is_scalar($data['description'] ?? null) ? (string) $data['description'] : '';
                $safeBody = $this->responseSnippet($description !== '' ? $description : $body, $token);
                return [
                    'ok' => false,
                    'error' => 'HTTP 200 ' . ($safeBody !== '' ? $safeBody : __('پاسخ رد شد', 'omniseller-hub')),
                    'http_status' => 200,
                    'retryable' => $errorCode === 429,
                    'ambiguous' => $errorCode >= 500,
                    'retry_after' => $this->retryAfterSeconds($data, $response),
                    'api_error_code' => $errorCode,
                ];
            }
            $safeBody = $this->responseSnippet($body, $token);
            return [
                'ok' => false,
                'error' => __('HTTP 200 پاسخ خالی یا نامعتبر؛ نتیجه ارسال نامشخص است.', 'omniseller-hub') . ($safeBody !== '' ? ' ' . $safeBody : ''),
                'http_status' => 200,
                'retryable' => false,
                'ambiguous' => true,
            ];
        }
        $description = is_scalar($data['description'] ?? null) ? (string) $data['description'] : '';
        if ($editing && $code === 400 && stripos($description, 'message is not modified') !== false) {
            return ['ok' => true, 'external_id' => $remoteId, 'remote_kind' => $remoteKind, 'fingerprint' => $fingerprint];
        }
        $safeBody = $this->responseSnippet($body, $token);
        return [
            'ok' => false,
            'error' => $code === 0
                ? __('پاسخ خالی یا نامعتبر از کانال؛ نتیجه ارسال نامشخص است.', 'omniseller-hub') . ($safeBody !== '' ? ' ' . $safeBody : '')
                : 'HTTP ' . $code . ($safeBody !== '' ? ' ' . $safeBody : ''),
            'http_status' => $code,
            'retryable' => $code === 429,
            'ambiguous' => $code === 0 || $code === 408 || $code >= 500,
            'retry_after' => $this->retryAfterSeconds($data, $response),
        ];
    }
}

final class OSH_Telegram_Connector extends OSH_Messaging_Connector
{
    public const VERIFIED_OPTION = 'osh_telegram_verification';

    public function key(): string
    {
        return 'telegram';
    }

    public function label(): string
    {
        return __('تلگرام', 'omniseller-hub');
    }

    protected function apiBase(): string
    {
        return 'https://api.telegram.org';
    }

    protected function verifiedOption(): string
    {
        return self::VERIFIED_OPTION;
    }
}

final class OSH_Bale_Connector extends OSH_Messaging_Connector
{
    public const VERIFIED_OPTION = 'osh_bale_verification';

    public function key(): string
    {
        return 'bale';
    }

    public function label(): string
    {
        return __('بله', 'omniseller-hub');
    }

    protected function apiBase(): string
    {
        return 'https://tapi.bale.ai';
    }

    protected function verifiedOption(): string
    {
        return self::VERIFIED_OPTION;
    }
}

final class OSH_Connector_Registry
{
    /** @var array<string, OSH_Connector_Contract>|null */
    private static ?array $connectors = null;

    /** @return array<string, OSH_Connector_Contract> */
    public static function all(): array
    {
        if (self::$connectors === null) {
            self::$connectors = [];
            foreach ([new OSH_WooCommerce_Connector(), new OSH_Telegram_Connector(), new OSH_Bale_Connector()] as $connector) {
                self::$connectors[$connector->key()] = $connector;
            }
        }
        return self::$connectors;
    }

    /** Extension point for third-party channel plugins. */
    public static function register(OSH_Connector_Contract $connector): void
    {
        self::all();
        self::$connectors[$connector->key()] = $connector;
    }

    public static function get(string $key): ?OSH_Connector_Contract
    {
        return self::all()[$key] ?? null;
    }
}
