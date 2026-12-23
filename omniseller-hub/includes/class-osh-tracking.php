<?php
/**
 * Customer-source attribution for links published to Telegram and Bale.
 *
 * The store is the only checkout. A published post carries a direct product
 * link with a channel marker; the marker is kept in the WooCommerce session
 * and a first-party cookie until the customer orders, then copied to order
 * meta. No IP address, device fingerprint or personal data is stored.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Tracking
{
    public const COOKIE = 'osh_channel';
    public const CAMPAIGN_COOKIE = 'osh_campaign';
    public const SESSION_KEY = 'osh_channel';
    public const CAMPAIGN_SESSION_KEY = 'osh_campaign';
    public const DAYS = 30;

    public static function channels(): array
    {
        return ['telegram', 'bale'];
    }

    /**
     * Builds the direct product URL with standard UTM parameters plus explicit
     * channel/product markers. Invalid or unrelated query arguments are not
     * copied from the request.
     */
    public static function link($product, string $channel, array $extra = []): string
    {
        $productId = $product instanceof WC_Product ? (int) $product->get_id() : (int) $product;
        $url = $product instanceof WC_Product ? get_permalink($productId) : get_permalink($productId);
        if (!$url) {
            $url = home_url('/');
        }
        if (!in_array($channel, self::channels(), true)) {
            return $url;
        }
        $args = [
            'utm_source' => $channel,
            'utm_medium' => 'social',
            'utm_campaign' => 'omniseller_hub',
            'osh_channel' => $channel,
            'osh_product' => $productId,
        ];
        $campaignId = (int) ($extra['campaign'] ?? 0);
        if ($campaignId > 0) {
            $args['osh_campaign'] = $campaignId;
        }
        return add_query_arg($args, $url);
    }

    /**
     * Public product link for publication. Returns an empty string when the
     * real permalink is not a valid public URL (never a local/private host).
     * A local URL is allowed only when the explicit QA switch is enabled.
     */
    public static function publicLink($product, string $channel, array $extra = []): string
    {
        $url = self::link($product, $channel, $extra);
        return self::isPublicUrl($url) ? $url : '';
    }

    /** Explicit QA-only switch; default off so local URLs never publish. */
    public static function allowPrivateLinks(): bool
    {
        $option = (string) get_option('osh_allow_private_links', 'no');
        return (bool) apply_filters('osh_allow_private_links', $option === 'yes');
    }

    /**
     * True only for an absolute http(s) URL with a public host. Loopback,
     * private, reserved, single-label and local-only names are rejected unless
     * the explicit QA switch is on.
     */
    public static function isPublicUrl(string $url, ?bool $allowPrivate = null): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }
        $parts = function_exists('wp_parse_url') ? wp_parse_url($url) : parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(rtrim(trim((string) ($parts['host'] ?? '')), '.'));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if ($allowPrivate === null) {
            $allowPrivate = self::allowPrivateLinks();
        }
        if ($allowPrivate) {
            return true;
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')
            || str_ends_with($host, '.test') || str_ends_with($host, '.invalid')
            || str_ends_with($host, '.internal') || str_ends_with($host, '.lan') || str_ends_with($host, '.home')) {
            return false;
        }
        $ip = trim($host, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }
        // Reject non-canonical numeric IPv4 forms (127.1, 0x7f.0.0.1, 0177.0.0.1, 127.000.000.001).
        if (preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+))+$/i', $host)) {
            return false;
        }
        // Single-label hostnames resolve on local networks, never a public store.
        return str_contains($host, '.');
    }

    /** Captures a valid channel marker from a landing URL. Frontend only. */
    public static function capture(): void
    {
        if (is_admin() || wp_doing_ajax()) {
            return;
        }
        $channel = isset($_GET['osh_channel']) && is_scalar($_GET['osh_channel'])
            ? sanitize_key(wp_unslash((string) $_GET['osh_channel']))
            : '';
        if (!in_array($channel, self::channels(), true)) {
            return;
        }
        $campaign = isset($_GET['osh_campaign']) && is_scalar($_GET['osh_campaign'])
            ? absint(wp_unslash((string) $_GET['osh_campaign']))
            : 0;
        if (function_exists('WC') && WC()->session) {
            WC()->session->set(self::SESSION_KEY, $channel);
            if ($campaign > 0) {
                WC()->session->set(self::CAMPAIGN_SESSION_KEY, $campaign);
            }
        }
        self::setCookie(self::COOKIE, $channel);
        if ($campaign > 0) {
            self::setCookie(self::CAMPAIGN_COOKIE, (string) $campaign);
        }
    }

    /** The attributed channel for this visitor, or an empty string when unknown. */
    public static function source(): string
    {
        $channel = '';
        if (function_exists('WC') && WC()->session) {
            $channel = (string) WC()->session->get(self::SESSION_KEY, '');
        }
        if ($channel === '' && isset($_COOKIE[self::COOKIE]) && is_scalar($_COOKIE[self::COOKIE])) {
            $channel = sanitize_key(wp_unslash((string) $_COOKIE[self::COOKIE]));
        }
        return in_array($channel, self::channels(), true) ? $channel : '';
    }

    public static function campaign(): int
    {
        $campaign = 0;
        if (function_exists('WC') && WC()->session) {
            $campaign = (int) WC()->session->get(self::CAMPAIGN_SESSION_KEY, 0);
        }
        if ($campaign < 1 && isset($_COOKIE[self::CAMPAIGN_COOKIE]) && is_scalar($_COOKIE[self::CAMPAIGN_COOKIE])) {
            $campaign = absint(wp_unslash((string) $_COOKIE[self::CAMPAIGN_COOKIE]));
        }
        return $campaign > 0 ? $campaign : 0;
    }

    /**
     * Copies the attributed source to the order exactly once. An existing
     * explicit source is never overwritten.
     */
    public static function tagOrder($order): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }
        if (OSH_Orders::source($order) !== '') {
            return;
        }
        $channel = self::source();
        if ($channel === '') {
            // No first-party marker: the landing source is unknown. Never guess a channel.
            return;
        }
        OSH_Orders::setSource($order, $channel);
        $campaign = self::campaign();
        if ($campaign > 0) {
            $order->update_meta_data('_osh_campaign_id', (string) $campaign);
        }
    }

    private static function setCookie(string $name, string $value): void
    {
        if (headers_sent()) {
            return;
        }
        $expires = time() + (self::DAYS * DAY_IN_SECONDS);
        if (function_exists('wc_setcookie')) {
            wc_setcookie($name, $value, $expires, is_ssl(), true);
            return;
        }
        setcookie($name, $value, [
            'expires' => $expires,
            'path' => COOKIEPATH,
            'domain' => COOKIE_DOMAIN ?: '',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
