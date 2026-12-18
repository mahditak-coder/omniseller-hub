<?php
/**
 * Canonical WooCommerce orders with a normalized source.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Orders
{
    /** Known internal source keys. Labels are translated by labels()/label(). */
    public const SOURCES = [
        'website' => 'website',
        'phone' => 'phone',
        'in_person' => 'in_person',
        'telegram' => 'telegram',
        'bale' => 'bale',
        'other' => 'other',
    ];

    /** @return array<string, string> Translated order source labels. */
    public static function labels(): array
    {
        return [
            'website' => __('وب‌سایت', 'omniseller-hub'),
            'phone' => __('تلفنی', 'omniseller-hub'),
            'in_person' => __('حضوری', 'omniseller-hub'),
            'telegram' => __('تلگرام', 'omniseller-hub'),
            'bale' => __('بله', 'omniseller-hub'),
            'other' => __('سایر', 'omniseller-hub'),
        ];
    }

    public static function label(string $source): string
    {
        $labels = self::labels();
        return $labels[$source] ?? $source;
    }

    public static function source($order): string
    {
        $order = is_numeric($order) ? wc_get_order($order) : $order;
        if (!$order instanceof WC_Order) {
            return '';
        }
        $source = (string) $order->get_meta('_osh_order_source');
        return array_key_exists($source, self::SOURCES) ? $source : '';
    }

    public static function setSource($order, string $source): bool
    {
        if (!$order instanceof WC_Order || !array_key_exists($source, self::SOURCES)) {
            return false;
        }
        $order->update_meta_data('_osh_order_source', $source);
        return true;
    }

    /** Native checkout orders are attributed to the landing channel when known. */
    public static function tagCheckout($order): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }
        if (class_exists('OSH_Tracking')) {
            OSH_Tracking::tagOrder($order);
        }
    }

    /**
     * Creates a canonical WooCommerce order for a phone/in-person sale.
     * Stock goes through WooCommerce's normal lifecycle, never a parallel deduction.
     *
     * @return array{ok: bool, order_id?: int, total?: float, error?: string}
     */
    public static function createManual(array $data): array
    {
        if (!function_exists('wc_create_order')) {
            return ['ok' => false, 'error' => __('ووکامرس فعال نیست.', 'omniseller-hub')];
        }
        $scalar = static function (string $key, string $default = '') use ($data): string {
            if (!array_key_exists($key, $data) || !is_scalar($data[$key])) {
                return $default;
            }
            return (string) $data[$key];
        };
        $productId = (int) $scalar('product_id', '0');
        $variationId = (int) $scalar('variation_id', '0');
        $product = wc_get_product($variationId ?: $productId);
        if (!$product || ($variationId && (int) $product->get_parent_id() !== $productId)) {
            return ['ok' => false, 'error' => __('محصول یا Variation معتبر نیست.', 'omniseller-hub')];
        }
        $qty = max(1, (int) $scalar('qty', '1'));
        $sourceInput = $scalar('source');
        $source = array_key_exists($sourceInput, self::SOURCES) ? $sourceInput : 'phone';
        $statusInput = $scalar('status', 'pending');
        $status = in_array($statusInput, ['pending', 'on-hold', 'processing', 'completed'], true) ? $statusInput : 'pending';
        $customer = sanitize_text_field(wp_unslash($scalar('customer')));
        $phone = sanitize_text_field(wp_unslash($scalar('phone')));
        $note = sanitize_text_field(wp_unslash($scalar('note')));

        $order = wc_create_order(['status' => 'pending']);
        if (is_wp_error($order)) {
            return ['ok' => false, 'error' => $order->get_error_message()];
        }
        try {
            $order->add_product($product, $qty);
            $order->set_billing_first_name($customer !== '' ? $customer : __('مشتری دستی', 'omniseller-hub'));
            $order->set_billing_phone($phone);
            $order->set_created_via('omniseller-hub');
            self::setSource($order, $source);
            if ($note !== '') {
                $order->add_order_note($note);
            }
            $order->calculate_totals();
            $order->save();
            // Setting a status uses WooCommerce's own stock reduction/restoration.
            if ($status !== 'pending') {
                $order->update_status($status, __('سفارش دستی از OmniSeller Hub', 'omniseller-hub'));
            }
            return ['ok' => true, 'order_id' => $order->get_id(), 'total' => (float) $order->get_total()];
        } catch (Throwable $error) {
            if ($order->get_id()) {
                $order->delete(true);
            }
            return ['ok' => false, 'error' => __('ثبت سفارش ناموفق بود: ', 'omniseller-hub') . $error->getMessage()];
        }
    }
}
