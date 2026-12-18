<?php
/**
 * Per product/channel publication state with drift detection.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Channel_State
{
    public const STATES = ['draft', 'queued', 'published', 'unpublished', 'blocked', 'failed', 'unknown'];
    public const TABLE = 'channel_product_state';

    /** @param array{remote_id?:string, fingerprint?:string, error?:string|null} $extra */
    public static function record(int $productId, int $variationId, string $channel, string $state, array $extra = []): bool
    {
        global $wpdb;
        if ($productId < 1 || !in_array($state, self::STATES, true) || !OSH_Connector_Registry::get($channel)) {
            return false;
        }
        $table = OSH_Plugin::table(self::TABLE);
        $existing = self::get($productId, $variationId, $channel);
        $data = ['state' => $state, 'updated_at' => current_time('mysql')];
        if (array_key_exists('remote_id', $extra)) {
            $data['remote_id'] = substr((string) $extra['remote_id'], 0, 190);
        }
        if (array_key_exists('fingerprint', $extra)) {
            $data['fingerprint'] = substr((string) $extra['fingerprint'], 0, 32);
        }
        if (array_key_exists('error', $extra)) {
            $data['error'] = $extra['error'] === null || $extra['error'] === '' ? null : mb_substr((string) $extra['error'], 0, 300);
        }
        if (array_key_exists('remote_kind', $extra)) {
            $data['remote_kind'] = in_array($extra['remote_kind'], ['text', 'photo', 'video'], true) ? $extra['remote_kind'] : '';
        }
        if ($state === 'published') {
            $data['last_confirmed_at'] = current_time('mysql');
        }
        $previousState = $existing ? (string) $existing->state : '';
        if ($existing) {
            $saved = $wpdb->update($table, $data, ['id' => (int) $existing->id]) !== false;
        } else {
            $data += [
                'product_id' => $productId,
                'variation_id' => $variationId,
                'channel_key' => $channel,
                'created_at' => current_time('mysql'),
            ];
            $saved = $wpdb->insert($table, $data) !== false;
        }
        if ($saved && $previousState !== $state && class_exists('OSH_Plugin')) {
            OSH_Plugin::audit('channel_state_changed', 'product', $productId, [
                'channel' => $channel,
                'variation_id' => $variationId,
                'from' => $previousState !== '' ? $previousState : 'none',
                'to' => $state,
            ]);
        }
        return $saved;
    }

    public static function get(int $productId, int $variationId, string $channel): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . OSH_Plugin::table(self::TABLE) . ' WHERE product_id = %d AND variation_id = %d AND channel_key = %s',
            $productId,
            $variationId,
            $channel
        )) ?: null;
    }

    public static function recent(int $limit = 50): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table(self::TABLE) . ' ORDER BY updated_at DESC, id DESC LIMIT %d', max(1, $limit)));
    }

    public static function summary(): array
    {
        global $wpdb;
        return $wpdb->get_results('SELECT channel_key, state, COUNT(*) n FROM ' . OSH_Plugin::table(self::TABLE) . ' GROUP BY channel_key, state ORDER BY channel_key, state');
    }

    /** Stable fingerprint of what a channel post represents, including price, template and media. */
    public static function fingerprint($product, string $channel = ''): string
    {
        if (!$product instanceof WC_Product) {
            return '';
        }
        $channelPrice = $channel !== '' ? OSH_Plugin::channelPrice((int) $product->get_id(), $channel) : null;
        $template = $channel !== '' ? (int) get_post_meta((int) $product->get_id(), '_osh_template_' . $channel, true) : 0;
        $caption = $channel !== '' ? (string) get_post_meta((int) $product->get_id(), '_osh_caption_' . $channel, true) : '';
        $media = class_exists('OSH_Media') ? OSH_Media::identity($product) : 'text';
        return md5(implode('|', [
            $product->get_id(),
            $product->get_regular_price(),
            $product->get_sale_price(),
            $product->get_stock_quantity(),
            $product->get_stock_status(),
            $product->get_date_modified() ? $product->get_date_modified()->getTimestamp() : 0,
            $channelPrice === null ? '' : $channelPrice,
            $template,
            $caption,
            $media,
        ]));
    }

    /** The product changed after the channel last confirmed this state. */
    public static function drifted(object $row): bool
    {
        $product = wc_get_product((int) ($row->variation_id ?: $row->product_id));
        if (!$product) {
            return true;
        }
        return (string) $row->fingerprint !== '' && (string) $row->fingerprint !== self::fingerprint($product, (string) $row->channel_key);
    }
}
