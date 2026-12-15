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
        return ['configured' => false, 'verified' => false, 'detail' => 'کانال تنظیم نشده است'];
    }

    public function test(): array
    {
        return ['ok' => false, 'error' => 'تست اتصال برای این کانال پیاده‌سازی نشده است.'];
    }

    public function deliver(string $action, array $payload): array
    {
        return ['ok' => false, 'error' => 'اقدام پشتیبانی نمی‌شود: ' . $action, 'retryable' => false];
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
        return 'ووکامرس (بومی)';
    }

    public function capabilities(): array
    {
        return ['catalog', 'test'];
    }

    public function status(): array
    {
        $ok = OSH_Plugin::wooActive();
        return ['configured' => $ok, 'verified' => $ok, 'detail' => $ok ? 'فعال؛ منبع موجودی اصلی' : 'ووکامرس غیرفعال است'];
    }

    public function test(): array
    {
        return $this->status()['verified']
            ? ['ok' => true, 'detail' => 'ووکامرس فعال است.']
            : ['ok' => false, 'error' => 'ووکامرس فعال نیست.'];
    }
}

final class OSH_Telegram_Connector extends OSH_Connector_Base
{
    public const VERIFIED_OPTION = 'osh_telegram_verification';

    public function key(): string
    {
        return 'telegram';
    }

    public function label(): string
    {
        return 'تلگرام';
    }

    public function capabilities(): array
    {
        return ['push_product', 'sync_product', 'test'];
    }

    private function settings(): array
    {
        $channel = OSH_Plugin::channel('telegram');
        return $channel ? (json_decode((string) $channel->settings, true) ?: []) : [];
    }

    private function credentials(): array
    {
        return [OSH_Plugin::telegramToken(), (string) ($this->settings()['chat_id'] ?? '')];
    }

    private function credentialFingerprint(string $token, string $chat): string
    {
        return hash('sha256', 'telegram|' . $token . '|' . $chat);
    }

    private function redactToken(string $text, string $token): string
    {
        if ($token === '') {
            return $text;
        }
        return str_replace([$token, rawurlencode($token)], '[REDACTED]', $text);
    }

    /** Clears stored verification for the current credentials before a new test run. */
    private function clearVerification(string $fingerprint): void
    {
        $stored = get_option(self::VERIFIED_OPTION, []);
        if (is_array($stored) && isset($stored['fingerprint']) && hash_equals((string) $stored['fingerprint'], $fingerprint)) {
            delete_option(self::VERIFIED_OPTION);
        }
    }

    public function status(): array
    {
        [$token, $chat] = $this->credentials();
        $configured = $token !== '' && $chat !== '';
        $verified = false;
        $verifiedAt = 0;
        if ($configured) {
            $stored = get_option(self::VERIFIED_OPTION, []);
            if (is_array($stored) && isset($stored['fingerprint']) && isset($stored['verified_at'])) {
                $fingerprint = $this->credentialFingerprint($token, $chat);
                if (hash_equals((string) $stored['fingerprint'], $fingerprint)) {
                    $verified = true;
                    $verifiedAt = (int) $stored['verified_at'];
                }
            }
        }
        $detail = !$configured
            ? 'تنظیم‌نشده (توکن یا مقصد نیست)'
            : ($verified
                ? 'اتصال تأییدشده با آزمایش اتصال در ' . OSH_Utils::jdate(wp_date('Y-m-d H:i:s', $verifiedAt))
                : 'تنظیم‌شده؛ تأیید اتصال (توکن و دسترسی کانال) برای این تنظیمات ثبت نشده یا معتبر نیست');
        return ['configured' => $configured, 'verified' => $verified, 'detail' => $detail];
    }

    /**
     * Verifies the token, the destination chat and that this bot actually has
     * posting rights there. Token validity alone is not a successful test.
     */
    public function test(): array
    {
        $token = OSH_Plugin::telegramToken();
        $chat = trim((string) ($this->settings()['chat_id'] ?? ''));
        if ($token !== '' && $chat !== '') {
            $this->clearVerification($this->credentialFingerprint($token, $chat));
        }
        if ($token === '') {
            return ['ok' => false, 'error' => 'توکن تلگرام موجود نیست.'];
        }
        $bot = $this->apiGet($token, 'getMe');
        if (empty($bot['ok'])) {
            return ['ok' => false, 'error' => 'توکن تلگرام معتبر نیست: ' . $bot['error']];
        }
        $botId = (int) ($bot['result']['id'] ?? 0);
        $botUsername = (string) ($bot['result']['username'] ?? '');
        if ($botId <= 0) {
            return ['ok' => false, 'error' => 'پاسخ getMe شناسه ربات معتبر نداشت.'];
        }
        if ($chat === '') {
            return ['ok' => false, 'error' => 'توکن معتبر است، اما شناسه کانال/گروه مقصد تنظیم نشده است؛ دسترسی کانال تأیید نشد.'];
        }
        $chatInfo = $this->apiGet($token, 'getChat', ['chat_id' => $chat]);
        if (empty($chatInfo['ok'])) {
            return ['ok' => false, 'error' => 'دسترسی به کانال/گروه مقصد تأیید نشد: ' . $chatInfo['error']];
        }
        $chatType = (string) ($chatInfo['result']['type'] ?? '');
        $chatTitle = (string) ($chatInfo['result']['title'] ?? $chatInfo['result']['username'] ?? 'کانال/گروه مقصد');
        if (!in_array($chatType, ['channel', 'supergroup', 'group'], true)) {
            return ['ok' => false, 'error' => 'مقصد انتخاب‌شده کانال یا گروه نیست (نوع: ' . ($chatType ?: 'نامشخص') . ').'];
        }
        $memberInfo = $this->apiGet($token, 'getChatMember', ['chat_id' => $chat, 'user_id' => $botId]);
        if (empty($memberInfo['ok'])) {
            return ['ok' => false, 'error' => 'دسترسی ربات به کانال/گروه «' . $chatTitle . '» تأیید نشد: ' . $memberInfo['error']];
        }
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
            $reason = $status === '' ? 'وضعیت ربات نامشخص است' : 'وضعیت ربات: ' . $status;
            if ($chatType === 'channel' && in_array($status, ['creator', 'administrator'], true) && !$canPost) {
                $reason .= '؛ can_post_messages=false';
            } elseif ($chatType === 'channel') {
                $reason .= '؛ ربات باید مدیر کانال با اجازه ارسال باشد';
            } elseif ($status === 'restricted' && !$canSend) {
                $reason .= '؛ ارسال پیام برای ربات محدود شده است';
            }
            return ['ok' => false, 'error' => 'ربات به انتشار در «' . $chatTitle . '» دسترسی ندارد (' . $reason . ').'];
        }
        update_option(self::VERIFIED_OPTION, [
            'fingerprint' => $this->credentialFingerprint($token, $chat),
            'verified_at' => time(),
        ], false);
        return [
            'ok' => true,
            'detail' => sprintf(
                'اتصال تلگرام تأیید شد: توکن ربات%s معتبر است و ربات دسترسی انتشار در «%s» را دارد.',
                $botUsername !== '' ? ' @' . $botUsername : '',
                $chatTitle
            ),
        ];
    }

    /** Small Telegram GET helper returning decoded result or a safe error. */
    private function apiGet(string $token, string $method, array $query = []): array
    {
        $url = 'https://api.telegram.org/bot' . $token . '/' . $method;
        if ($query) {
            $url = add_query_arg($query, $url);
        }
        $response = wp_remote_get($url, ['timeout' => 15]);
        $redact = fn (string $text): string => $this->redactToken($text, $token);
        if (is_wp_error($response)) {
            return ['ok' => false, 'error' => $redact($response->get_error_message())];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);
        if ($code !== 200 || !is_array($decoded) || empty($decoded['ok'])) {
            $description = is_array($decoded) ? (string) ($decoded['description'] ?? '') : '';
            return ['ok' => false, 'error' => $redact('HTTP ' . $code . ' ' . mb_substr($description !== '' ? $description : $body, 0, 160))];
        }
        return ['ok' => true, 'result' => is_array($decoded['result'] ?? null) ? $decoded['result'] : []];
    }

    public function deliver(string $action, array $payload): array
    {
        return match ($action) {
            'publish_product' => $this->publish($payload),
            'sync_product' => $this->sync($payload),
            default => parent::deliver($action, $payload),
        };
    }

    private function publish(array $payload): array
    {
        $productId = (int) ($payload['product_id'] ?? 0);
        [$token, $chat] = $this->credentials();
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if ($token === '' || $chat === '' || !$product) {
            return ['ok' => false, 'error' => 'توکن، کانال یا محصول موجود نیست', 'retryable' => false];
        }
        $fingerprint = OSH_Channel_State::fingerprint($product);
        $caption = OSH_Plugin::telegramCaption($product);
        $image = wp_get_attachment_image_url($product->get_image_id(), 'large');
        $response = $image
            ? wp_remote_post('https://api.telegram.org/bot' . $token . '/sendPhoto', [
                'timeout' => 30,
                'body' => ['chat_id' => $chat, 'photo' => $image, 'caption' => mb_substr($caption, 0, 1000)]
            ])
            : wp_remote_post('https://api.telegram.org/bot' . $token . '/sendMessage', [
                'timeout' => 20,
                'body' => ['chat_id' => $chat, 'text' => $caption, 'disable_web_page_preview' => false]
            ]);
        return $this->classify($response, false, '', '', $image ? 'photo' : 'text', $fingerprint, $token);
    }

    private function sync(array $payload): array
    {
        $productId = (int) ($payload['product_id'] ?? 0);
        [$token, $chat] = $this->credentials();
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        $state = OSH_Channel_State::get($productId, 0, 'telegram');
        if ($token === '' || $chat === '' || !$product) {
            return ['ok' => false, 'error' => 'توکن، کانال یا محصول موجود نیست', 'retryable' => false];
        }
        if (!$state || (string) $state->remote_id === '') {
            return ['ok' => false, 'error' => 'ابتدا محصول را منتشر کنید.', 'retryable' => false];
        }
        $kind = in_array($state->remote_kind, ['photo', 'text'], true) ? $state->remote_kind : 'text';
        $caption = OSH_Plugin::telegramCaption($product);
        $fingerprint = OSH_Channel_State::fingerprint($product);
        $body = ['chat_id' => $chat, 'message_id' => (string) $state->remote_id];
        if ($kind === 'photo') {
            $body['caption'] = mb_substr($caption, 0, 1000);
            $method = 'editMessageCaption';
        } else {
            $body['text'] = $caption;
            $body['disable_web_page_preview'] = false;
            $method = 'editMessageText';
        }
        $response = wp_remote_post('https://api.telegram.org/bot' . $token . '/' . $method, ['timeout' => 20, 'body' => $body]);
        return $this->classify($response, true, (string) $state->remote_id, $kind, $kind, $fingerprint, $token);
    }

    /**
     * A 400 "message is not modified" while editing means the desired state
     * already exists, which is an idempotent success.
     */
    private function classify($response, bool $editing, string $remoteId, string $remoteKind, string $kind, string $fingerprint, string $token = ''): array
    {
        if (is_wp_error($response)) {
            $message = $this->redactToken($response->get_error_message(), $token);
            $ambiguous = (bool) preg_match('/timed out|timeout|cURL error 28|cURL error 52|cURL error 56|empty reply|connection reset/i', $message);
            return ['ok' => false, 'error' => $message, 'retryable' => !$ambiguous, 'ambiguous' => $ambiguous];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        $decoded = json_decode($body, true);
        if ($code === 200) {
            return [
                'ok' => true,
                'external_id' => (string) ($decoded['result']['message_id'] ?? $remoteId),
                'remote_kind' => $kind,
                'fingerprint' => $fingerprint,
            ];
        }
        if ($editing && $code === 400 && stripos((string) ($decoded['description'] ?? ''), 'message is not modified') !== false) {
            return ['ok' => true, 'external_id' => $remoteId, 'remote_kind' => $remoteKind, 'fingerprint' => $fingerprint];
        }
        $safeBody = $this->redactToken(substr($body, 0, 200), $token);
        return [
            'ok' => false,
            'error' => 'HTTP ' . $code . ' ' . $safeBody,
            'http_status' => $code,
            'retryable' => $code === 429,
            'ambiguous' => $code >= 500,
            'retry_after' => (int) ($decoded['parameters']['retry_after'] ?? 0),
        ];
    }
}

final class OSH_Torob_Connector extends OSH_Connector_Base
{
    public function key(): string
    {
        return 'torob';
    }

    public function label(): string
    {
        return 'فید ترب';
    }

    public function capabilities(): array
    {
        return [];
    }

    public function status(): array
    {
        $enabled = get_option('osh_torob_feed_enabled') === 'yes';
        $configured = $enabled && (bool) get_option('osh_feed_key');
        return [
            'configured' => $configured,
            'verified' => false,
            'detail' => 'خارج از محدوده نسخه ۱ (ADR-010)؛ فید قدیمی پیش‌فرض غیرفعال است و داده‌ها حفظ شده‌اند',
        ];
    }

    public function test(): array
    {
        return ['ok' => false, 'error' => 'تأیید اتصال به بازارگاه ترب خارج از محدوده نسخه ۱ و از این افزونه ممکن نیست.'];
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
            foreach ([new OSH_WooCommerce_Connector(), new OSH_Telegram_Connector(), new OSH_Torob_Connector()] as $connector) {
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
