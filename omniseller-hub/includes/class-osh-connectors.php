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
        return ['catalog', 'push_price', 'push_stock', 'pull_orders', 'test'];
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
        return ['push_product', 'test'];
    }

    private function settings(): array
    {
        $channel = OSH_Plugin::channel('telegram');
        return $channel ? (json_decode((string) $channel->settings, true) ?: []) : [];
    }

    public function status(): array
    {
        global $wpdb;
        $settings = $this->settings();
        $configured = OSH_Plugin::telegramToken() !== '' && !empty($settings['chat_id']);
        $last = $configured ? $wpdb->get_var("SELECT MAX(updated_at) FROM " . OSH_Plugin::table('jobs') . " WHERE channel_key = 'telegram' AND status = 'done'") : null;
        return [
            'configured' => $configured,
            'verified' => (bool) $last,
            'detail' => !$configured
                ? 'تنظیم‌نشده (توکن یا مقصد نیست)'
                : ($last ? 'آخرین ارسال موفق: ' . OSH_Utils::jdate((string) $last) : 'تنظیم‌شده؛ هنوز ارسال موفقی تأیید نشده'),
        ];
    }

    public function test(): array
    {
        $token = OSH_Plugin::telegramToken();
        if ($token === '') {
            return ['ok' => false, 'error' => 'توکن تلگرام موجود نیست.'];
        }
        $response = wp_remote_get('https://api.telegram.org/bot' . $token . '/getMe', ['timeout' => 15]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'error' => $response->get_error_message()];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        return $code === 200
            ? ['ok' => true, 'detail' => 'API تلگرام پاسخ داد.']
            : ['ok' => false, 'error' => 'HTTP ' . $code . ' ' . substr((string) wp_remote_retrieve_body($response), 0, 160)];
    }

    public function deliver(string $action, array $payload): array
    {
        if ($action !== 'publish_product') {
            return parent::deliver($action, $payload);
        }
        $productId = (int) ($payload['product_id'] ?? 0);
        $token = OSH_Plugin::telegramToken();
        $chat = (string) ($this->settings()['chat_id'] ?? '');
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if ($token === '' || $chat === '' || !$product) {
            return ['ok' => false, 'error' => 'توکن، کانال یا محصول موجود نیست', 'retryable' => false];
        }
        $caption = OSH_Plugin::telegramCaption($product);
        $image = wp_get_attachment_image_url($product->get_image_id(), 'large');
        if ($image) {
            $response = wp_remote_post('https://api.telegram.org/bot' . $token . '/sendPhoto', [
                'timeout' => 30,
                'body' => ['chat_id' => $chat, 'photo' => $image, 'caption' => mb_substr($caption, 0, 1000)]
            ]);
        } else {
            $response = wp_remote_post('https://api.telegram.org/bot' . $token . '/sendMessage', [
                'timeout' => 20,
                'body' => ['chat_id' => $chat, 'text' => $caption, 'disable_web_page_preview' => false]
            ]);
        }
        if (is_wp_error($response)) {
            $message = $response->get_error_message();
            // A timeout may have reached Telegram: never resend automatically.
            $ambiguous = (bool) preg_match('/timed out|timeout|cURL error 28/i', $message);
            return ['ok' => false, 'error' => $message, 'retryable' => !$ambiguous];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $body = (string) wp_remote_retrieve_body($response);
        if ($code === 200) {
            $decoded = json_decode($body, true);
            return ['ok' => true, 'external_id' => (string) ($decoded['result']['message_id'] ?? '')];
        }
        $decoded = json_decode($body, true);
        return [
            'ok' => false,
            'error' => 'HTTP ' . $code . ' ' . substr($body, 0, 200),
            'http_status' => $code,
            'retryable' => $code === 429 || $code >= 500,
            'retry_after' => (int) ($decoded['parameters']['retry_after'] ?? 0)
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
        return ['feed'];
    }

    public function status(): array
    {
        $configured = (bool) get_option('osh_feed_key');
        return [
            'configured' => $configured,
            'verified' => false,
            'detail' => $configured ? 'فید محلی آماده؛ پذیرش ترب تأیید نشده' : 'کلید فید تنظیم نشده',
        ];
    }

    public function test(): array
    {
        return ['ok' => false, 'error' => 'تأیید اتصال به بازارگاه ترب از این افزونه ممکن نیست.'];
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
