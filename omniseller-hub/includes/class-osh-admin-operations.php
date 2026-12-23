<?php
/**
 * Admin orders, automation, sync/repair screens and order lifecycle handlers.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Admin_Operations
{
    public static function pageSync(): void
    {
        OSH_Admin_UI::shell(__('بررسی و تعمیر', 'omniseller-hub'), __('وضعیت ارسال‌ها، موجودی و مغایرت‌های داده', 'omniseller-hub'), function (): void {
            global $wpdb;
            $jobsTable = OSH_Plugin::table('jobs');
            $inventory = OSH_Plugin::table('inventory');
            $reservations = OSH_Plugin::table('reservations');
            $batchesTable = OSH_Plugin::table('batches');
            $stale = wp_date('Y-m-d H:i:s', time() - 900);
            $staleBatches = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$batchesTable} WHERE status = 'running' AND updated_at < %s", $stale));
            $blockedCampaigns = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . OSH_Plugin::table('campaigns') . " WHERE status IN ('FAILED','blocked')");
            $badChannelPrices = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . OSH_Plugin::table('channel_prices') . " cp LEFT JOIN {$wpdb->posts} p ON p.ID = cp.product_id WHERE cp.price <= 0 OR p.ID IS NULL");
            $lastReconcile = get_option('osh_last_reconcile', []);
            $reconcileErrors = (int) ($lastReconcile['errors'] ?? 0);
            $invMismatchSql = "SELECT COUNT(*) FROM {$inventory} i LEFT JOIN {$wpdb->postmeta} m ON m.post_id = IF(i.variation_id > 0, i.variation_id, i.product_id) AND m.meta_key = '_stock' WHERE i.warehouse = 'main' AND m.meta_value IS NOT NULL AND i.qty <> CAST(m.meta_value AS SIGNED)";
            $invMismatchCount = (int) $wpdb->get_var($invMismatchSql);
            $invMismatch = $wpdb->get_results("SELECT i.product_id, i.variation_id, i.qty, m.meta_value woo_qty FROM {$inventory} i LEFT JOIN {$wpdb->postmeta} m ON m.post_id = IF(i.variation_id > 0, i.variation_id, i.product_id) AND m.meta_key = '_stock' WHERE i.warehouse = 'main' AND m.meta_value IS NOT NULL AND i.qty <> CAST(m.meta_value AS SIGNED) ORDER BY i.id DESC LIMIT 10");
            $holdJoin = "FROM {$inventory} i LEFT JOIN (SELECT product_id, variation_id, warehouse, SUM(qty) qty FROM {$reservations} WHERE status = 'reserved' GROUP BY product_id, variation_id, warehouse) r ON r.product_id = i.product_id AND r.variation_id = i.variation_id AND r.warehouse = i.warehouse WHERE i.warehouse = 'main' AND i.reserved <> COALESCE(r.qty, 0)";
            $holdMismatchCount = (int) $wpdb->get_var("SELECT COUNT(*) {$holdJoin}");
            $holdMismatch = $wpdb->get_results("SELECT i.product_id, i.variation_id, i.reserved, COALESCE(r.qty, 0) holds {$holdJoin} LIMIT 10");

            $opKind = OSH_Plugin::getKey('op_kind');
            $opStatus = OSH_Plugin::getKey('op_status');
            $opActor = OSH_Plugin::getInt('op_actor', 0);
            $opCorrelation = OSH_Plugin::getText('op_correlation');
            $opPage = max(1, OSH_Plugin::getInt('op_page', 1));
            $operations = OSH_Operations::list(['kind' => $opKind, 'status' => $opStatus, 'actor' => $opActor, 'correlation' => $opCorrelation], 20, $opPage);
            $actorOptions = OSH_Operations::actors();

            $channels = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('channels') . ' ORDER BY id');
            $jobStats = [];
            foreach ($wpdb->get_results("SELECT channel_key, status, COUNT(*) n FROM {$jobsTable} GROUP BY channel_key, status") as $row) {
                $jobStats[$row->channel_key][$row->status] = (int) $row->n;
            }
            $lastAny = [];
            foreach ($wpdb->get_results("SELECT channel_key, MAX(updated_at) last_at FROM {$jobsTable} GROUP BY channel_key") as $row) {
                $lastAny[$row->channel_key] = $row->last_at;
            }
            $channelPriceStats = [];
            foreach ($wpdb->get_results('SELECT channel_key, COUNT(*) n FROM ' . OSH_Plugin::table('channel_prices') . ' GROUP BY channel_key') as $row) {
                $channelPriceStats[$row->channel_key] = (int) $row->n;
            }
            $channelState = static function (string $key): array {
                $connector = OSH_Connector_Registry::get($key);
                if (!$connector) {
                    return ['muted', __('اتصال واقعی برای این کانال پیاده‌سازی نشده', 'omniseller-hub')];
                }
                $status = $connector->status();
                return [$status['verified'] ? 'ok' : 'muted', $status['detail']];
            };
            ?>
            <div class="osh-stats">
                <div class="osh-stat stat-green"><span><?php echo esc_html__('ارسال در صف', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n(array_sum(array_map(static fn ($n) => (int) ($n['pending'] ?? 0) + (int) ($n['running'] ?? 0), $jobStats)))); ?></strong><small><?php echo esc_html__('در انتظار یا جاری', 'omniseller-hub'); ?></small></div>
                <div class="osh-stat stat-gold"><span><?php echo esc_html__('ارسال نیازمند بررسی', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n(array_sum(array_map(static fn ($n) => (int) ($n['failed'] ?? 0) + (int) ($n['unknown'] ?? 0), $jobStats)))); ?></strong><small><?php echo esc_html__('ناموفق یا نامشخص', 'omniseller-hub'); ?></small></div>
                <div class="osh-stat stat-purple"><span><?php echo esc_html__('مغایرت موجودی', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($invMismatchCount)); ?></strong><small><?php echo esc_html__('موجودی مرکزی با ووکامرس', 'omniseller-hub'); ?></small></div>
                <div class="osh-stat stat-blue"><span><?php echo esc_html__('مغایرت رزرو', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($holdMismatchCount)); ?></strong><small><?php echo esc_html__('شمارنده با رزروهای فعال', 'omniseller-hub'); ?></small></div>
            </div>

            <section class="osh-panel">
                <h2><?php echo esc_html__('سلامت کانال‌ها', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت واقعی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('در صف', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ناموفق', 'omniseller-hub'); ?></th><th><?php echo esc_html__('نامشخص', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین رویداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت کانال', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php foreach ($channels as $channelRow) : [$pillClass, $stateLabel] = $channelState($channelRow->channel_key); $stats = $jobStats[$channelRow->channel_key] ?? []; ?>
                    <tr>
                        <td><strong><?php echo esc_html($channelRow->label); ?></strong></td>
                        <td><span class="osh-pill <?php echo esc_attr($pillClass); ?>"><?php echo esc_html($stateLabel); ?></span></td>
                        <td><?php echo esc_html((int) ($stats['pending'] ?? 0) + (int) ($stats['running'] ?? 0)); ?></td>
                        <td><?php echo esc_html((int) ($stats['failed'] ?? 0)); ?></td>
                        <td><?php echo esc_html((int) ($stats['unknown'] ?? 0)); ?></td>
                        <td><?php echo esc_html(isset($lastAny[$channelRow->channel_key]) ? OSH_Utils::jdate($lastAny[$channelRow->channel_key]) : '—'); ?></td>
                        <td><?php echo esc_html(number_format_i18n($channelPriceStats[$channelRow->channel_key] ?? 0)); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <p class="osh-help"><?php echo esc_html__('وضعیت «تأییدشده» تلگرام فقط از آزمایش اتصال موفق با همین توکن و مقصد گرفته می‌شود؛ تغییر توکن/مقصد یا شکست آزمایش، تأیید قبلی را باطل می‌کند. وجود توکن به معنی اتصال سالم نیست و تلگرام تا آزمایش موفق API تأییدنشده می‌ماند.', 'omniseller-hub'); ?></p>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('هماهنگی آگهی‌ها در کانال‌ها', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت هماهنگی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت‌ها', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تغییر سایت بدون به‌روزرسانی آگهی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('دلیل خطا', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین موفقیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدام مجاز بعدی', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php foreach (OSH_Plugin::messagingChannelKeys() as $coordChannel) : $coord = OSH_Channel_State::coordination($coordChannel); $coordPill = $coord['status'] === 'coordinated' ? 'ok' : ($coord['status'] === 'pending' ? 'muted' : 'danger'); ?>
                    <tr>
                        <td><strong><?php echo esc_html(OSH_Plugin::channelLabel($coordChannel)); ?></strong></td>
                        <td><span class="osh-pill <?php echo esc_attr($coordPill); ?>"><?php echo esc_html($coord['label']); ?></span></td>
                        <td><?php echo esc_html(sprintf(__('هماهنگ %1$d · در انتظار %2$d · ناموفق %3$d · نیازمند بررسی %4$d', 'omniseller-hub'), (int) $coord['counts']['published'], (int) $coord['counts']['pending'], (int) $coord['counts']['failed'], (int) $coord['counts']['needs_review'])); ?></td>
                        <td><?php echo esc_html(number_format_i18n((int) $coord['drift'])); ?></td>
                        <td><?php echo esc_html($coord['reason'] !== '' ? $coord['reason'] : '—'); ?></td>
                        <td><?php echo esc_html($coord['last_success'] !== '' ? OSH_Utils::jdate($coord['last_success']) : '—'); ?></td>
                        <td><?php echo esc_html((string) $coord['next_action']['label']); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <p class="osh-help"><?php echo esc_html__('این وضعیت از حالت ذخیره‌شده هر محصول/کانال و صف موجود محاسبه می‌شود؛ تغییر سایت بدون همگام‌سازی آگهی به‌صورت «نیازمند بررسی» و با شمارنده تغییر سایت نمایش داده می‌شود.', 'omniseller-hub'); ?></p>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('مغایرت‌های داده', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('بررسی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تعداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('توضیح', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <tr><td><?php echo esc_html__('موجودی مرکزی با ووکامرس', 'omniseller-hub'); ?></td><td><?php echo esc_html($invMismatchCount); ?></td><td><span class="osh-pill <?php echo $invMismatchCount ? 'muted' : 'ok'; ?>"><?php echo $invMismatchCount ? esc_html__('نیازمند اصلاح', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('جدول موجودی باید آینه', 'omniseller-hub'); ?> <code>_stock</code> <?php echo esc_html__('ووکامرس باشد.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('شمارنده رزرو با رزروهای فعال', 'omniseller-hub'); ?></td><td><?php echo esc_html($holdMismatchCount); ?></td><td><span class="osh-pill <?php echo $holdMismatchCount ? 'muted' : 'ok'; ?>"><?php echo $holdMismatchCount ? esc_html__('نیازمند اصلاح', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('جمع ردیف‌های رزروشده باید با ستون رزرو موجودی مرکزی برابر باشد.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('ارسال‌های گیرکرده (بیش از ۱۵ دقیقه)', 'omniseller-hub'); ?></td><td><?php echo esc_html((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$jobsTable} WHERE status = 'running' AND (updated_at IS NULL OR updated_at < %s)", $stale))); ?></td><td><span class="osh-pill muted"><?php echo esc_html__('بررسی شود', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('وضعیت ارسال چنین کاری نامشخص است و خودکار دوباره ارسال نمی‌شود.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('عملیات گروهی گیرکرده', 'omniseller-hub'); ?></td><td><?php echo esc_html($staleBatches); ?></td><td><span class="osh-pill <?php echo $staleBatches ? 'muted' : 'ok'; ?>"><?php echo $staleBatches ? esc_html__('نیازمند بازیابی', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('پس از ۱۵ دقیقه قفل کارگر مرده قابل بازیابی است.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('کمپین مسدود', 'omniseller-hub'); ?></td><td><?php echo esc_html($blockedCampaigns); ?></td><td><span class="osh-pill <?php echo $blockedCampaigns ? 'muted' : 'ok'; ?>"><?php echo $blockedCampaigns ? esc_html__('در انتظار رفع تداخل', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('پس از پایان کمپین متداخل خودکار دوباره تلاش می‌شود.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('قیمت کانال نامعتبر یا محصول‌ی‌حذف‌شده', 'omniseller-hub'); ?></td><td><?php echo esc_html($badChannelPrices); ?></td><td><span class="osh-pill <?php echo $badChannelPrices ? 'muted' : 'ok'; ?>"><?php echo $badChannelPrices ? esc_html__('نیازمند بررسی', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('قیمت صفر/منفی یا ردیفی که محصولش دیگر وجود ندارد.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('خطای آخرین هم‌ترازی ارتقا', 'omniseller-hub'); ?></td><td><?php echo esc_html($reconcileErrors); ?></td><td><span class="osh-pill <?php echo $reconcileErrors ? 'muted' : 'ok'; ?>"><?php echo $reconcileErrors ? esc_html__('بررسی شود', 'omniseller-hub') : esc_html__('بدون خطا', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('مغایرت داده‌ای مانع ثبت نسخه پایگاه داده نمی‌شود، اما باید با «اصلاح مغایرت» رفع شود.', 'omniseller-hub'); ?></td></tr>
                </tbody></table>
            </section>

            <details class="osh-advanced">
            <summary><?php echo esc_html__('نمونه ردیف‌های مشکل‌دار', 'omniseller-hub'); ?></summary>
            <div class="osh-grid two">
                <section class="osh-panel"><h2><?php echo esc_html__('نمونه مغایرت موجودی', 'omniseller-hub'); ?></h2>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('افزونه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ووکامرس', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$invMismatch) : ?><tr class="osh-empty-row"><td colspan="4"><div class="osh-empty is-compact"><?php echo esc_html__('مغایرتی نیست.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($invMismatch as $row) : ?><tr><td>#<?php echo esc_html($row->product_id); ?></td><td><?php echo esc_html($row->variation_id ?: '—'); ?></td><td><?php echo esc_html($row->qty); ?></td><td><?php echo esc_html($row->woo_qty ?? esc_html__('بدون ردیف', 'omniseller-hub')); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                </section>
                <section class="osh-panel"><h2><?php echo esc_html__('نمونه مغایرت رزرو', 'omniseller-hub'); ?></h2>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شمارنده', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رزروهای فعال', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$holdMismatch) : ?><tr class="osh-empty-row"><td colspan="3"><div class="osh-empty is-compact"><?php echo esc_html__('مغایرتی نیست.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($holdMismatch as $row) : ?><tr><td>#<?php echo esc_html($row->product_id); ?><?php echo $row->variation_id ? ' / ' . esc_html($row->variation_id) : ''; ?></td><td><?php echo esc_html($row->reserved); ?></td><td><?php echo esc_html($row->holds); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                </section>
            </div>
            </details>

            <section class="osh-panel">
                <h2><?php echo esc_html__('اقدامات امن', 'omniseller-hub'); ?></h2>
                <div class="osh-inline">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('مغایرت‌های موجودی و رزرو اصلاح شوند؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_sync_repair'); ?><input type="hidden" name="action" value="osh_sync_repair"><button class="button button-primary"><?php echo esc_html__('اصلاح مغایرت موجودی و رزرو', 'omniseller-hub'); ?></button></form>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('تلاش مجدد تا ۲۰ ارسال ناموفق در صف قرار بگیرد؟ ممکن است پیام تکراری در کانال ایجاد شود؛ پیش از تأیید وضعیت کانال را بررسی کنید.', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_sync_retry_jobs'); ?><input type="hidden" name="action" value="osh_sync_retry_jobs"><button class="button"><?php echo esc_html__('تلاش مجدد تا ۲۰ ارسال ناموفق', 'omniseller-hub'); ?></button></form>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('کارگرهای متوقف بازیابی شوند؟ ارسال‌های نامشخص دوباره ارسال نمی‌شوند.', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_sync_recover'); ?><input type="hidden" name="action" value="osh_sync_recover"><button class="button"><?php echo esc_html__('بازیابی کارگرهای متوقف', 'omniseller-hub'); ?></button></form>
                </div>
                <p class="osh-help"><?php echo esc_html__('اصلاح مغایرت فقط ردیف‌های متفاوت را تغییر می‌دهد و هر تغییر در دفتر گردش ثبت می‌شود. تلاش مجدد ارسال، پیش از بررسی کانال می‌تواند پیام تکراری بسازد.', 'omniseller-hub'); ?></p>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('عملیات اخیر', 'omniseller-hub'); ?></h2>
                <form method="get" class="osh-filters">
                    <input type="hidden" name="page" value="osh-sync">
                    <label><?php echo esc_html__('نوع', 'omniseller-hub'); ?><select name="op_kind"><option value=""><?php echo esc_html__('همه', 'omniseller-hub'); ?></option><option value="job" <?php selected($opKind, 'job'); ?>><?php echo esc_html__('ارسال کانال', 'omniseller-hub'); ?></option><option value="batch" <?php selected($opKind, 'batch'); ?>><?php echo esc_html__('عملیات گروهی', 'omniseller-hub'); ?></option></select></label>
                    <label><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?><select name="op_status"><option value=""><?php echo esc_html__('همه', 'omniseller-hub'); ?></option><?php foreach (OSH_Operations::statuses() as $opValue => $opLabel) : ?><option value="<?php echo esc_attr($opValue); ?>" <?php selected($opStatus, $opValue); ?>><?php echo esc_html($opLabel); ?></option><?php endforeach; ?></select></label>
                    <label><?php echo esc_html__('بازیگر', 'omniseller-hub'); ?><select name="op_actor"><option value="0"><?php echo esc_html__('همه', 'omniseller-hub'); ?></option><?php foreach ($actorOptions as $actorId => $actorName) : ?><option value="<?php echo esc_attr($actorId); ?>" <?php selected($opActor, $actorId); ?>><?php echo esc_html($actorName); ?></option><?php endforeach; ?></select></label>
                    <label><?php echo esc_html__('شناسه پیگیری', 'omniseller-hub'); ?><input type="search" name="op_correlation" value="<?php echo esc_attr($opCorrelation); ?>"></label>
                    <button class="button"><?php echo esc_html__('فیلتر', 'omniseller-hub'); ?></button>
                </form>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('شناسه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('نوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('عنوان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('پیشرفت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تلاش', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بازیگر', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شناسه پیگیری', 'omniseller-hub'); ?></th><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('خطا', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدام', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$operations['rows']) : ?><tr class="osh-empty-row"><td colspan="11"><div class="osh-empty is-compact"><?php echo esc_html__('عملیاتی با این فیلتر نیست.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($operations['rows'] as $op) : $opLabels = OSH_Operations::statuses(); $opLabel = $opLabels[$op->status] ?? $op->status; $opPill = $op->status === 'succeeded' ? 'ok' : ($op->status === 'failed' ? 'danger' : ($op->status === 'unknown' ? 'warn' : 'muted')); ?>
                    <tr>
                        <td><?php echo $op->kind === 'job' ? 'J#' : 'B#'; ?><?php echo esc_html($op->ref); ?></td>
                        <td><?php echo esc_html($op->kind === 'job' ? esc_html__('ارسال', 'omniseller-hub') : esc_html__('گروهی', 'omniseller-hub')); ?></td>
                        <td><?php echo esc_html($op->kind === 'job' ? OSH_Plugin::jobActionLabel((string) $op->title) : OSH_Plugin::batchTypeLabel((string) $op->title)); ?><small class="muted"><?php echo esc_html($op->kind === 'job' ? OSH_Plugin::channelLabel((string) $op->channel) : OSH_Plugin::batchTypeLabel((string) $op->channel)); ?></small></td>
                        <td><span class="osh-pill <?php echo esc_attr($opPill); ?>"><?php echo esc_html($opLabel); ?></span></td>
                        <td><progress class="osh-progress" max="100" value="<?php echo esc_attr($op->progress); ?>" aria-label="<?php echo esc_attr__('پیشرفت', 'omniseller-hub'); ?>"><?php echo esc_html($op->progress); ?>%</progress><small class="muted"><?php echo esc_html($op->progress); ?>%</small></td>
                        <td><?php echo esc_html($op->kind === 'job' ? (int) $op->attempts : '—'); ?></td>
                        <td><?php echo esc_html($op->actor); ?></td>
                        <td><?php echo $op->correlation_id ? '<code>' . esc_html($op->correlation_id) . '</code>' : '—'; ?></td>
                        <td><?php echo esc_html(OSH_Utils::jdate($op->updated_at ?: $op->created_at)); ?></td>
                        <td><?php echo esc_html(mb_substr((string) $op->error, 0, 90)); ?></td>
                        <td class="osh-op-actions">
                        <?php if ($op->kind === 'batch') : ?>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['page' => 'osh-pricing', 'batch_id' => $op->ref], admin_url('admin.php'))); ?>"><?php echo esc_html__('جزئیات', 'omniseller-hub'); ?></a>
                        <?php elseif ($op->raw_status === 'failed') : ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این ارسال ناموفق دوباره در صف قرار بگیرد؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_retry_job'); ?><input type="hidden" name="action" value="osh_retry_job"><input type="hidden" name="job_id" value="<?php echo esc_attr($op->ref); ?>"><input type="hidden" name="return_to" value="osh-sync"><button class="button"><?php echo esc_html__('تلاش مجدد', 'omniseller-hub'); ?></button></form>
                        <?php elseif ($op->raw_status === 'unknown') : ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-reconcile"><?php OSH_Plugin::nonceField('osh_reconcile_job'); ?><input type="hidden" name="action" value="osh_reconcile_job"><input type="hidden" name="job_id" value="<?php echo esc_attr($op->ref); ?>"><select name="outcome" required aria-label="<?php echo esc_attr__('نتیجه ارسال', 'omniseller-hub'); ?>"><option value=""><?php echo esc_html__('انتخاب نتیجه', 'omniseller-hub'); ?></option><option value="sent"><?php echo esc_html__('ارسال شده', 'omniseller-hub'); ?></option><option value="not_sent"><?php echo esc_html__('ارسال نشده', 'omniseller-hub'); ?></option></select><input type="text" name="remote_id" placeholder="<?php echo esc_attr__('شناسه پیام', 'omniseller-hub'); ?>" dir="ltr" class="osh-input-compact" aria-label="<?php echo esc_attr__('شناسه پیام', 'omniseller-hub'); ?>"><button class="button"><?php echo esc_html__('تطبیق', 'omniseller-hub'); ?></button></form>
                        <?php else : ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php if ($operations['pages'] > 1) : $opQuery = array_filter(['page' => 'osh-sync', 'op_kind' => $opKind, 'op_status' => $opStatus, 'op_actor' => $opActor ?: null, 'op_correlation' => $opCorrelation]); $opBase = add_query_arg($opQuery, admin_url('admin.php')); ?>
                    <div class="osh-pagination">
                        <span><?php echo esc_html(number_format_i18n($operations['total'])); ?> <?php echo esc_html__('عملیات · صفحه', 'omniseller-hub'); ?> <?php echo esc_html($opPage); ?> <?php echo esc_html__('از', 'omniseller-hub'); ?> <?php echo esc_html($operations['pages']); ?></span>
                        <?php if ($opPage > 1) : ?><a class="button" href="<?php echo esc_url(add_query_arg('op_page', $opPage - 1, $opBase)); ?>"><?php echo esc_html__('قبلی', 'omniseller-hub'); ?></a><?php endif; ?>
                        <?php if ($opPage < $operations['pages']) : ?><a class="button" href="<?php echo esc_url(add_query_arg('op_page', $opPage + 1, $opBase)); ?>"><?php echo esc_html__('بعدی', 'omniseller-hub'); ?></a><?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>
            <?php
        });
    }

    public static function syncRepairHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_sync_repair');
        if (!OSH_Plugin::wooActive()) {
            OSH_Plugin::redirect('osh-sync', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $report = self::syncRepair();
        OSH_Plugin::audit('sync_repaired', 'inventory', 0, $report);
        OSH_Plugin::redirect('osh-sync', sprintf(__('هم‌ترازی: %d قیمت موجودی، %d رزرو اصلاح شد؛ %d خطا.', 'omniseller-hub'), $report['qty_fixed'], $report['reserved_fixed'], $report['errors']), $report['errors'] ? 'error' : 'success');
    }

    public static function syncRepair(): array
    {
        return OSH_Inventory::reconcile();
    }

    public static function syncRetryJobsHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_sync_retry_jobs');
        $retried = self::syncRetryJobs();
        OSH_Plugin::audit('sync_jobs_retried', 'job', 0, ['retried' => $retried]);
        OSH_Plugin::redirect('osh-sync', $retried ? sprintf(__('%d ارسال برای تلاش مجدد در صف قرار گرفت.', 'omniseller-hub'), $retried) : __('ارسال ناموفقی برای تلاش مجدد نیست.', 'omniseller-hub'), $retried ? 'success' : 'error');
    }

    public static function syncRetryJobs(int $limit = 20): int
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM " . OSH_Plugin::table('jobs') . " WHERE status = 'failed' ORDER BY id DESC LIMIT %d", max(1, $limit)));
        $retried = 0;
        foreach ($ids as $jobId) {
            if (!empty(OSH_Queue::retryJob((int) $jobId)['ok'])) {
                $retried++;
            }
        }
        return $retried;
    }

    public static function syncRecoverHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_sync_recover');
        $recovered = self::syncRecover();
        OSH_Plugin::audit('sync_recovered', 'system', 0, ['batches' => $recovered['batches'], 'jobs' => $recovered['jobs']]);
        OSH_Plugin::redirect('osh-sync', sprintf(__('بازیابی: %d عملیات گروهی، %d زمان‌بندی مجدد و %d ارسال. برای ارسال‌های نامشخص، وضعیت پیام را در کانال بررسی کنید.', 'omniseller-hub'), count($recovered['batches']['recovered']), count($recovered['batches']['rescheduled']), $recovered['jobs']));
    }

    public static function syncRecover(): array
    {
        delete_transient('osh_batch_recover');
        delete_transient('osh_job_recover');
        return ['batches' => OSH_Batches::recover(), 'jobs' => OSH_Queue::recoverJobs()];
    }

    public static function pageOrders(): void
    {
        OSH_Admin_UI::shell(__('سفارش‌ها', 'omniseller-hub'), __('سفارش‌های ووکامرس در یک نگاه', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $status = OSH_Plugin::getKey('status');
            $source = OSH_Plugin::getKey('source');
            $orderPage = max(1, OSH_Plugin::getInt('order_page', 1));
            $perPage = 30;
            $scanTruncated = false;
            $args = ['limit' => $perPage, 'page' => $orderPage, 'orderby' => 'date', 'order' => 'DESC', 'paginate' => true];
            if ($status !== '') {
                $args['status'] = $status;
            }
            if ($source !== '' && isset(OSH_Orders::SOURCES[$source])) {
                // WooCommerce 9.2+ rejects meta_query on the legacy CPT order
                // datastore, and older versions silently ignore it. Scan a
                // bounded set of canonical orders instead so HPOS and legacy
                // both filter by the stored order source through CRUD meta.
                $matches = [];
                $scanPageSize = 100;
                $maxScanPages = 10;
                for ($scanPage = 1; $scanPage <= $maxScanPages; $scanPage++) {
                    $scanArgs = $args;
                    $scanArgs['limit'] = $scanPageSize;
                    $scanArgs['page'] = $scanPage;
                    $scan = wc_get_orders($scanArgs);
                    $scanOrders = is_object($scan) && isset($scan->orders) && is_array($scan->orders) ? $scan->orders : [];
                    foreach ($scanOrders as $scanOrder) {
                        if ($scanOrder instanceof WC_Order && OSH_Orders::source($scanOrder) === $source) {
                            $matches[] = $scanOrder;
                        }
                    }
                    if (count($scanOrders) < $scanPageSize) {
                        $scanTruncated = false;
                        break;
                    }
                    if (isset($scan->max_num_pages) && $scanPage >= (int) $scan->max_num_pages) {
                        $scanTruncated = false;
                        break;
                    }
                    if ($scanPage === $maxScanPages) {
                        $scanTruncated = true;
                    }
                }
                $totalMatches = count($matches);
                $result = (object) [
                    'orders' => array_slice($matches, ($orderPage - 1) * $perPage, $perPage),
                    'max_num_pages' => max(1, (int) ceil($totalMatches / $perPage)),
                    'total' => $totalMatches,
                ];
            } else {
                $result = wc_get_orders($args);
            }
            $manualProducts = OSH_Admin_Products::pickerProducts();
            $holdMap = [];
            if ($result->orders) {
                $orderIds = array_map(static fn ($order) => (int) $order->get_id(), $result->orders);
                foreach ($wpdb->get_results('SELECT order_id, SUM(qty) q FROM ' . OSH_Plugin::table('reservations') . " WHERE status = 'reserved' AND order_id IN (" . implode(',', $orderIds) . ') GROUP BY order_id') as $holdRow) {
                    $holdMap[(int) $holdRow->order_id] = (int) $holdRow->q;
                }
            }
            $all = wc_get_order_statuses();
            echo '<div class="osh-inline">';
            echo '<a class="button' . ($status === '' ? ' button-primary' : '') . '" href="' . esc_url(admin_url('admin.php?page=osh-orders')) . '">' . esc_html__('همه', 'omniseller-hub') . '</a>';
            foreach ($all as $key => $label) {
                $slug = str_replace('wc-', '', $key);
                echo '<a class="button' . ($status === $slug ? ' button-primary' : '') . '" href="' . esc_url(add_query_arg(['page' => 'osh-orders', 'status' => $slug], admin_url('admin.php'))) . '">' . esc_html($label) . '</a>';
            }
            echo '</div>';
            if ($scanTruncated) {
                echo '<div class="osh-state is-warning"><strong>' . esc_html__('فقط ۱۰۰۰ سفارش اخیر اسکن شد؛ ممکن است سفارش‌های قدیمی‌تر منطبق در این فهرست نباشند. برای گزارش کامل به صفحه گزارش‌ها مراجعه کنید.', 'omniseller-hub') . '</strong></div>';
            }
            ?>
            <form method="get" class="osh-filters">
                <input type="hidden" name="page" value="osh-orders">
                <?php if ($status !== '') : ?><input type="hidden" name="status" value="<?php echo esc_attr($status); ?>"><?php endif; ?>
                <label><?php echo esc_html__('منبع سفارش', 'omniseller-hub'); ?><select name="source"><option value=""><?php echo esc_html__('همه منابع', 'omniseller-hub'); ?></option><?php foreach (OSH_Orders::labels() as $sourceKey => $sourceLabel) : ?><option value="<?php echo esc_attr($sourceKey); ?>" <?php selected($source, $sourceKey); ?>><?php echo esc_html($sourceLabel); ?></option><?php endforeach; ?></select></label>
                <button class="button"><?php echo esc_html__('فیلتر منبع', 'omniseller-hub'); ?></button>
            </form>

            <details class="osh-advanced">
            <summary><?php echo esc_html__('ثبت سفارش تلفنی یا حضوری', 'omniseller-hub'); ?></summary>
            <section class="osh-panel">
                <h2><?php echo esc_html__('ثبت سفارش دستی (تلفنی/حضوری)', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('این فرم یک سفارش واقعی ووکامرس می‌سازد. با وضعیت «در حال انجام» موجودی دقیقاً از چرخه خود ووکامرس کم می‌شود، نه به‌صورت موازی.', 'omniseller-hub'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_create_manual_order'); ?>
                    <input type="hidden" name="action" value="osh_create_manual_order">
                    <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول', 'omniseller-hub'); ?>" data-osh-filter-select="osh-manual-product">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('منبع', 'omniseller-hub'); ?><select name="source"><option value="phone"><?php echo esc_html__('تلفنی', 'omniseller-hub'); ?></option><option value="in_person"><?php echo esc_html__('حضوری', 'omniseller-hub'); ?></option><option value="other"><?php echo esc_html__('سایر', 'omniseller-hub'); ?></option></select></label>
                        <label><?php echo esc_html__('نام مشتری', 'omniseller-hub'); ?><input type="text" name="customer" maxlength="120"></label>
                        <label><?php echo esc_html__('تلفن', 'omniseller-hub'); ?><input type="tel" name="phone" maxlength="30" dir="ltr"></label>
                        <label><?php echo esc_html__('محصول', 'omniseller-hub'); ?><select id="osh-manual-product" name="product_id" data-osh-ajax-search="1" data-osh-ajax-status="publish"><?php foreach ($manualProducts as $manualProduct) : ?><option value="<?php echo esc_attr($manualProduct->get_id()); ?>"><?php echo esc_html($manualProduct->get_name()); ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('شناسه تنوع (اختیاری)', 'omniseller-hub'); ?><input type="number" name="variation_id" min="0" value="0"></label>
                        <label><?php echo esc_html__('تعداد', 'omniseller-hub'); ?><input type="number" name="qty" min="1" value="1" required></label>
                        <label><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?><select name="status"><option value="pending"><?php echo esc_html__('در انتظار پرداخت', 'omniseller-hub'); ?></option><option value="processing"><?php echo esc_html__('در حال انجام (کاهش موجودی)', 'omniseller-hub'); ?></option><option value="completed"><?php echo esc_html__('تکمیل‌شده', 'omniseller-hub'); ?></option></select></label>
                        <label><?php echo esc_html__('یادداشت', 'omniseller-hub'); ?><input type="text" name="note" maxlength="190"></label>
                    </div>
                    <button class="button button-primary"><?php echo esc_html__('ثبت سفارش دستی', 'omniseller-hub'); ?></button>
                </form>
            </section>
            </details>

            <section class="osh-panel">
                <table class="osh-table">
                    <thead><tr><th><?php echo esc_html__('شماره', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تاریخ', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مشتری', 'omniseller-hub'); ?></th><th><?php echo esc_html__('منبع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مبلغ', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقلام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$result->orders) : ?><tr class="osh-empty-row"><td colspan="9"><div class="osh-empty is-compact"><?php echo esc_html__('سفارشی با این فیلتر پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($result->orders as $order) : $stockReduced = (bool) $order->get_data_store()->get_stock_reduced($order->get_id()); $held = $holdMap[$order->get_id()] ?? 0; $orderSource = OSH_Orders::source($order); ?>
                        <tr>
                            <td>#<?php echo esc_html($order->get_order_number()); ?></td>
                            <td><?php echo esc_html(wc_format_datetime($order->get_date_created())); ?></td>
                            <td><?php echo esc_html(trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()) ?: esc_html__('مهمان', 'omniseller-hub')); ?></td>
                            <td><?php echo $orderSource ? '<span class="osh-pill muted">' . esc_html(OSH_Orders::label($orderSource)) . '</span>' : '—'; ?></td>
                            <td><?php echo esc_html(wc_get_order_status_name($order->get_status())); ?></td>
                            <td><?php echo wp_kses_post($order->get_formatted_order_total()); ?><?php if ((float) $order->get_total_refunded() > 0) : ?><small class="muted"> <?php echo esc_html__('بازپرداخت:', 'omniseller-hub'); ?> <?php echo wp_kses_post(wc_price((float) $order->get_total_refunded())); ?></small><?php endif; ?></td>
                            <td><?php echo esc_html($order->get_item_count()); ?></td>
                            <td><span class="osh-pill <?php echo $stockReduced ? 'ok' : 'muted'; ?>"><?php echo $stockReduced ? esc_html__('کاهش‌یافته', 'omniseller-hub') : esc_html__('کاهش‌نیافته', 'omniseller-hub'); ?></span><?php if ($held) : ?> <span class="osh-pill muted"><?php echo esc_html__('رزرو', 'omniseller-hub'); ?> <?php echo esc_html($held); ?></span><?php endif; ?></td>
                            <td>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-order-form">
                                    <?php OSH_Plugin::nonceField('osh_update_order'); ?>
                                    <input type="hidden" name="action" value="osh_update_order">
                                    <input type="hidden" name="order_id" value="<?php echo esc_attr($order->get_id()); ?>">
                                    <select name="status" aria-label="<?php echo esc_attr__('وضعیت سفارش', 'omniseller-hub'); ?>"><?php foreach ($all as $key => $label) : ?><option value="<?php echo esc_attr(str_replace('wc-', '', $key)); ?>" <?php selected($order->get_status(), str_replace('wc-', '', $key)); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
                                    <button class="button"><?php echo esc_html__('تغییر', 'omniseller-hub'); ?></button>
                                </form>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-order-form">
                                    <?php OSH_Plugin::nonceField('osh_reconcile_order'); ?>
                                    <input type="hidden" name="action" value="osh_reconcile_order">
                                    <input type="hidden" name="order_id" value="<?php echo esc_attr($order->get_id()); ?>">
                                    <button class="button"><?php echo esc_html__('هم‌ترازی موجودی', 'omniseller-hub'); ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <p class="osh-help"><?php echo esc_html__('هم‌ترازی، موجودی هر قلم را از ووکامرس می‌خواند و رزروهای مصرف‌شده همان سفارش را آزاد می‌کند؛ قیمت‌ها را تغییر نمی‌دهد. بازپرداخت‌ها از پنل ووکامرس انجام می‌شود و در تاریخچه عملیات ثبت می‌شوند.', 'omniseller-hub'); ?></p>
                <?php $maxOrderPages = max(1, (int) ($result->max_num_pages ?? 1)); if ($maxOrderPages > 1) : ?>
                    <div class="osh-inline">
                        <?php if ($orderPage > 1) : ?><a class="button" href="<?php echo esc_url(add_query_arg(array_filter(['page' => 'osh-orders', 'status' => $status, 'source' => $source, 'order_page' => $orderPage - 1]), admin_url('admin.php'))); ?>"><?php echo esc_html__('صفحه قبل', 'omniseller-hub'); ?></a><?php endif; ?>
                        <span class="osh-help"><?php echo esc_html(sprintf(__('صفحه %1$d از %2$d', 'omniseller-hub'), $orderPage, $maxOrderPages)); ?></span>
                        <?php if ($orderPage < $maxOrderPages) : ?><a class="button" href="<?php echo esc_url(add_query_arg(array_filter(['page' => 'osh-orders', 'status' => $status, 'source' => $source, 'order_page' => $orderPage + 1]), admin_url('admin.php'))); ?>"><?php echo esc_html__('صفحه بعد', 'omniseller-hub'); ?></a><?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>
            <?php
        });
    }

    public static function pageAutomation(): void
    {
        OSH_Admin_UI::shell(__('اتوماسیون', 'omniseller-hub'), __('کارهای خودکار ساده برای مراقبت از فروشگاه', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
            $channels = OSH_Automation::channels();
            $rules = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('rules') . ' ORDER BY id DESC');
            ?>
            <?php $interval = get_option('osh_automation_interval', 'off'); $nextRun = function_exists('as_next_scheduled_action') ? as_next_scheduled_action('osh_run_automation', [], 'omniseller-hub') : false; ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('زمان‌بندی اجرای خودکار', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('اجرای بعدی:', 'omniseller-hub'); ?> <strong><?php echo esc_html($nextRun ? OSH_Utils::jdate(wp_date('Y-m-d H:i:s', (int) $nextRun)) : esc_html__('زمان‌بندی نشده', 'omniseller-hub')); ?></strong></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_save_automation_schedule'); ?>
                    <input type="hidden" name="action" value="osh_save_automation_schedule">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('فاصله اجرا', 'omniseller-hub'); ?><select name="interval">
                            <option value="off" <?php selected($interval, 'off'); ?>><?php echo esc_html__('خاموش', 'omniseller-hub'); ?></option>
                            <option value="hourly" <?php selected($interval, 'hourly'); ?>><?php echo esc_html__('هر ساعت', 'omniseller-hub'); ?></option>
                            <option value="twicedaily" <?php selected($interval, 'twicedaily'); ?>><?php echo esc_html__('هر ۱۲ ساعت', 'omniseller-hub'); ?></option>
                            <option value="daily" <?php selected($interval, 'daily'); ?>><?php echo esc_html__('روزانه', 'omniseller-hub'); ?></option>
                        </select></label>
                    </div>
                    <button class="button button-primary"><?php echo esc_html__('ذخیره زمان‌بندی', 'omniseller-hub'); ?></button>
                </form>
                <p class="osh-help"><?php echo esc_html__('اجرا فقط وقتی سرور وردپرس فعال است انجام می‌شود؛ زمان‌بند ووکامرس وظایف را از دست نمی‌دهد.', 'omniseller-hub'); ?></p>
            </section>
            <section class="osh-panel">
                <h2><?php echo esc_html__('قاعده جدید', 'omniseller-hub'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_save_rule'); ?>
                    <input type="hidden" name="action" value="osh_save_rule">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('نام قاعده', 'omniseller-hub'); ?><input type="text" name="name" required placeholder="<?php echo esc_attr__('مثلاً توقف تلگرام برای کالای کم‌موجود', 'omniseller-hub'); ?>"></label>
                        <label><?php echo esc_html__('کانال هدف', 'omniseller-hub'); ?><select name="channel"><?php foreach ($channels as $channel) : ?><option value="<?php echo esc_attr($channel->channel_key); ?>"><?php echo esc_html($channel->label); ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('دسته‌بندی', 'omniseller-hub'); ?><select name="category"><option value="0"><?php echo esc_html__('همه محصولات', 'omniseller-hub'); ?></option><?php foreach ($categories as $cat) : ?><option value="<?php echo esc_attr($cat->term_id); ?>"><?php echo esc_html($cat->name); ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('شرط', 'omniseller-hub'); ?><select name="operator"><option value="lte"><?php echo esc_html__('موجودی کمتر یا مساوی', 'omniseller-hub'); ?></option><option value="eq"><?php echo esc_html__('موجودی دقیقاً', 'omniseller-hub'); ?></option></select></label>
                        <label><?php echo esc_html__('مقدار', 'omniseller-hub'); ?><input type="number" name="threshold" value="5" required></label>
                        <label><?php echo esc_html__('اقدام', 'omniseller-hub'); ?><select name="rule_action"><option value="block_channel"><?php echo esc_html__('توقف انتشار در کانال', 'omniseller-hub'); ?></option><option value="notify"><?php echo esc_html__('ارسال ایمیل هشدار', 'omniseller-hub'); ?></option></select></label>
                    </div>
                    <button class="button button-primary"><?php echo esc_html__('ذخیره قاعده', 'omniseller-hub'); ?></button>
                </form>
                <details class="osh-advanced"><summary><?php echo esc_html__('توضیح بیشتر درباره این قاعده', 'omniseller-hub'); ?></summary><p class="osh-help"><?php echo esc_html__('«توقف انتشار در کانال» فقط انتشار همان محصول در آن کانال را متوقف می‌کند و قیمت، مالکیت کمپین و تاریخچه را تغییر نمی‌دهد. «ارسال ایمیل هشدار» به مدیر فروشگاه ایمیل می‌فرستد؛ موفقیت ارسال فقط یعنی سرویس ایمیل آن را پذیرفته و رسیدن به صندوق ورودی تضمین نمی‌شود.', 'omniseller-hub'); ?></p></details>
            </section>
            <section class="osh-panel">
                <h2><?php echo esc_html__('قواعد', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('نام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شرط', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین اجرا', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تطبیق', 'omniseller-hub'); ?></th><th></th></tr></thead><tbody>
                <?php if (!$rules) : ?><tr class="osh-empty-row"><td colspan="7"><div class="osh-empty is-compact"><?php echo esc_html__('قاعده‌ای ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($rules as $rule) : ?>
                    <tr>
                        <td><?php echo esc_html($rule->name); ?><?php if (!$rule->active) : ?> <span class="osh-pill muted"><?php echo esc_html__('غیرفعال', 'omniseller-hub'); ?></span><?php endif; ?></td>
                        <td><?php echo esc_html(OSH_Plugin::channelLabel((string) $rule->channel_key)); ?></td>
                        <td><?php echo esc_html__('موجودی', 'omniseller-hub'); ?> <?php echo esc_html($rule->operator === 'eq' ? '=' : '≤'); ?> <?php echo esc_html($rule->threshold); ?></td>
                        <td><?php echo esc_html($rule->action === 'block_channel' ? esc_html__('توقف انتشار', 'omniseller-hub') : esc_html__('ایمیل هشدار', 'omniseller-hub')); ?></td>
                        <td><?php echo esc_html($rule->last_run ? OSH_Utils::jdate((string) $rule->last_run) : '—'); ?></td>
                        <td><?php echo esc_html($rule->last_actions); ?></td>
                        <td class="osh-row-actions">
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php OSH_Plugin::nonceField('osh_toggle_rule'); ?><input type="hidden" name="action" value="osh_toggle_rule"><input type="hidden" name="rule_id" value="<?php echo esc_attr($rule->id); ?>"><button class="button"><?php echo $rule->active ? esc_html__('غیرفعال', 'omniseller-hub') : esc_html__('فعال', 'omniseller-hub'); ?></button></form>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این قاعدهٔ اتوماسیون حذف شود؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_delete_rule'); ?><input type="hidden" name="action" value="osh_delete_rule"><input type="hidden" name="rule_id" value="<?php echo esc_attr($rule->id); ?>"><button class="button"><?php echo esc_html__('حذف', 'omniseller-hub'); ?></button></form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                    <?php OSH_Plugin::nonceField('osh_run_rules'); ?>
                    <input type="hidden" name="action" value="osh_run_rules">
                    <button class="button button-primary"><?php echo esc_html__('اجرای همه قواعد', 'omniseller-hub'); ?></button>
                </form>
            </section>
            <section class="osh-panel">
                <h2><?php echo esc_html__('آخرین اعلان‌های ایمیل', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('«پذیرفته‌شده توسط انتقال‌دهنده ایمیل» تضمین رسیدن به صندوق ورودی نیست؛ فقط یعنی سرویس ایمیل ارسال را قبول کرده است. «تحویل تأییدشده» فقط با شاهد تحویل واقعی ثبت می‌شود.', 'omniseller-hub'); ?></p>
                <details class="osh-advanced"><summary><?php echo esc_html__('وضعیت‌های ایمیل چه معنایی دارند؟', 'omniseller-hub'); ?></summary><p class="osh-help"><?php echo esc_html__('«پذیرفته‌شده» فقط یعنی سرویس ایمیل ارسال را قبول کرده و تضمین رسیدن به صندوق ورودی نیست. «تحویل تأییدشده» فقط با شاهد تحویل واقعی ثبت می‌شود. این نسخه صف پایدار اعلان ایمیل ندارد.', 'omniseller-hub'); ?></p></details>
                <?php $notificationAll = OSH_Reports::notificationReport(); $notificationCounts = $notificationAll['counts']; $notificationRows = array_slice($notificationAll['items'], 0, 15); ?>
                <div class="osh-stats">
                    <div class="osh-stat stat-blue"><span><?php echo esc_html__('پذیرفته‌شده توسط انتقال‌دهنده', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($notificationCounts['accepted'])); ?></strong><small><?php echo esc_html__('تحویل تأیید نشده', 'omniseller-hub'); ?></small></div>
                    <div class="osh-stat stat-gold"><span><?php echo esc_html__('ناموفق', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($notificationCounts['failed'])); ?></strong><small><?php echo esc_html__('خطای ارسال ایمیل یا گیرنده', 'omniseller-hub'); ?></small></div>
                    <div class="osh-stat stat-purple"><span><?php echo esc_html__('تلاش‌شده / در صف', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($notificationCounts['attempted'] + $notificationCounts['queued'])); ?></strong><small><?php echo esc_html__('در صف:', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n($notificationCounts['queued'])); ?> <?php echo esc_html__('· تلاش‌شده:', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n($notificationCounts['attempted'])); ?></small></div>
                    <div class="osh-stat stat-green"><span><?php echo esc_html__('تحویل تأییدشده', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($notificationCounts['delivery_confirmed'])); ?></strong><small><?php echo esc_html__('فقط با شاهد تحویل', 'omniseller-hub'); ?></small></div>
                </div>
                <p class="osh-help"><?php echo esc_html__('شمارنده‌ها از', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n(OSH_Reports::MAX_NOTIFICATION_ROWS)); ?> <?php echo esc_html__('رکورد اخیر محاسبه شده‌اند؛ «نامشخص (ثبت قدیمی)»:', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n($notificationCounts['unknown'])); ?>.</p>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قاعده', 'omniseller-hub'); ?></th><th><?php echo esc_html__('گیرنده', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('خطا', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$notificationRows) : ?><tr class="osh-empty-row"><td colspan="6"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز اعلانی تلاش نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($notificationRows as $notificationRow) : ?>
                    <tr>
                        <td><?php echo esc_html(OSH_Utils::jdate($notificationRow['created_at'])); ?></td>
                        <td>#<?php echo esc_html($notificationRow['object_id']); ?></td>
                        <td>#<?php echo esc_html($notificationRow['rule'] ?: '—'); ?></td>
                        <td><?php echo esc_html($notificationRow['recipient'] ?: '—'); ?></td>
                        <td><span class="osh-pill <?php echo esc_attr($notificationRow['class']); ?>"><?php echo esc_html($notificationRow['label']); ?></span></td>
                        <td><?php echo esc_html($notificationRow['state'] === 'failed' ? $notificationRow['error'] : ''); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            </section>
            <?php
        });
    }

    /** Marks a checkout order with its landing channel once (classic + Store API). */
    public static function attributeOrder($order): void
    {
        if (!$order instanceof WC_Order) {
            return;
        }
        $before = OSH_Orders::source($order);
        OSH_Orders::tagCheckout($order);
        // Store API processed hooks run after the order exists; persist the meta.
        if ($order->get_id() > 0 && OSH_Orders::source($order) !== $before) {
            $order->save_meta_data();
        }
    }

    /** Woo has already deducted physical stock. Retire active holds for the item (main plus legacy rows). */
    public static function settleOrder($order): void
    {
        $order = is_numeric($order) ? wc_get_order($order) : $order;
        if (!$order) {
            return;
        }
        foreach ($order->get_items() as $item) {
            if ((float) $item->get_meta('_reduced_stock', true) <= 0) {
                continue;
            }
            $result = OSH_Inventory::release($order->get_id(), null, $item->get_product_id(), $item->get_variation_id());
            if (!$result['ok'] || $result['released']) {
                OSH_Plugin::audit('order_settled', 'order', $order->get_id(), $result);
            }
        }
    }

    public static function releaseOrder(int $orderId): void
    {
        $result = OSH_Inventory::release($orderId);
        OSH_Plugin::audit('order_released', 'order', $orderId, $result);
    }

    /** WooCommerce restored stock (pending/cancel/failed): release remaining holds. */
    public static function releaseOrderStock($order): void
    {
        $order = is_numeric($order) ? wc_get_order($order) : $order;
        if (!$order instanceof WC_Order) {
            return;
        }
        $result = OSH_Inventory::release($order->get_id());
        if (empty($result['ok']) || !empty($result['released'])) {
            OSH_Plugin::audit('order_stock_restored', 'order', $order->get_id(), $result);
        }
    }

    public static function createManualOrderHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_create_manual_order');
        $result = OSH_Orders::createManual($_POST);
        if (empty($result['ok'])) {
            OSH_Plugin::redirect('osh-orders', $result['error'] ?? __('ثبت سفارش ناموفق بود.', 'omniseller-hub'), 'error');
        }
        OSH_Plugin::audit('manual_order_created', 'order', (int) $result['order_id'], ['total' => $result['total'], 'source' => OSH_Orders::source((int) $result['order_id'])]);
        OSH_Plugin::redirect('osh-orders', sprintf(__('سفارش دستی #%d ثبت شد.', 'omniseller-hub'), $result['order_id']));
    }

    /** After a full or partial refund, free only the refunded holds and re-read Woo stock. */
    public static function refundOrder(int $orderId, int $refundId): void
    {
        $refund = wc_get_order($refundId);
        if (!$refund instanceof WC_Order_Refund) {
            return;
        }
        $lines = [];
        foreach ($refund->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $lines[] = [
                'product_id' => (int) $item->get_product_id(),
                'variation_id' => (int) $item->get_variation_id(),
                'qty' => abs((int) $item->get_quantity())
            ];
        }
        $release = OSH_Inventory::releaseItems($orderId, $lines);
        $errors = [];
        foreach ($lines as $line) {
            $result = OSH_Inventory::reconcileItem($line['product_id'], $line['variation_id']);
            if (empty($result['ok'])) {
                $errors[] = $result['error'];
            }
        }
        OSH_Plugin::audit('order_refunded', 'order', $orderId, ['refund' => $refundId, 'lines' => $lines, 'release' => $release, 'sync_errors' => array_values(array_unique($errors))]);
    }

    /** Re-reads Woo stock for every line and retires holds Woo has already consumed. */
    public static function reconcileOrder(int $orderId): array
    {
        $order = wc_get_order($orderId);
        if (!$order) {
            return ['ok' => false, 'items' => 0, 'released' => 0, 'errors' => [__('سفارش پیدا نشد.', 'omniseller-hub')]];
        }
        $lines = [];
        $items = 0;
        $errors = [];
        foreach ($order->get_items() as $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }
            $productId = (int) $item->get_product_id();
            $variationId = (int) $item->get_variation_id();
            $lines[] = ['product_id' => $productId, 'variation_id' => $variationId, 'qty' => (int) $item->get_quantity()];
            $result = OSH_Inventory::reconcileItem($productId, $variationId);
            if (!empty($result['ok'])) {
                $items++;
            } else {
                $errors[] = $result['error'];
            }
        }
        $stockReduced = (bool) $order->get_data_store()->get_stock_reduced($orderId);
        $release = $stockReduced ? OSH_Inventory::release($orderId) : ['ok' => true, 'released' => 0];
        if (empty($release['ok'])) {
            $errors[] = $release['error'];
        }
        $result = ['ok' => !$errors, 'items' => $items, 'released' => (int) ($release['released'] ?? 0), 'stock_reduced' => $stockReduced, 'errors' => array_values(array_unique($errors))];
        OSH_Plugin::audit('order_reconciled', 'order', $orderId, $result);
        return $result;
    }

    public static function reconcileOrderHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_reconcile_order');
        $orderId = OSH_Plugin::postInt('order_id', 0);
        $result = self::reconcileOrder($orderId);
        OSH_Plugin::redirect(
            'osh-orders',
            empty($result['ok'])
                ? __('هم‌ترازی با خطا: ', 'omniseller-hub') . implode(' · ', array_slice($result['errors'], 0, 3))
                : sprintf(__('هم‌ترازی: %d قلم بررسی و %d رزرو آزاد شد.', 'omniseller-hub'), $result['items'], $result['released']),
            empty($result['ok']) ? 'error' : 'success'
        );
    }

    public static function updateOrder(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_update_order');
        $order = wc_get_order(OSH_Plugin::postInt('order_id', 0));
        $status = OSH_Plugin::postKey('status');
        if (!$order || !array_key_exists('wc-' . $status, wc_get_order_statuses())) {
            OSH_Plugin::redirect('osh-orders', __('سفارش یا وضعیت نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $order->update_status($status, __('تغییر از OmniSeller Hub', 'omniseller-hub'));
        OSH_Plugin::audit('order_status_changed', 'order', $order->get_id(), ['status' => $status]);
        OSH_Plugin::redirect('osh-orders', __('وضعیت سفارش به‌روزرسانی شد.', 'omniseller-hub'));
    }

    /** Schedules (or clears) the recurring automation run on Action Scheduler. */
    public static function scheduleAutomation(): void
    {
        if (!function_exists('as_schedule_recurring_action')) {
            return;
        }
        as_unschedule_all_actions('osh_run_automation', [], 'omniseller-hub');
        $interval = (string) get_option('osh_automation_interval', 'off');
        $seconds = ['hourly' => HOUR_IN_SECONDS, 'twicedaily' => 12 * HOUR_IN_SECONDS, 'daily' => DAY_IN_SECONDS][$interval] ?? 0;
        if ($seconds > 0) {
            as_schedule_recurring_action(time() + $seconds, $seconds, 'osh_run_automation', [], 'omniseller-hub');
        }
    }

    public static function saveAutomationSchedule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_automation_schedule');
        $interval = OSH_Plugin::postKey('interval', 'off');
        if (!in_array($interval, ['off', 'hourly', 'twicedaily', 'daily'], true)) {
            $interval = 'off';
        }
        update_option('osh_automation_interval', $interval, false);
        self::scheduleAutomation();
        OSH_Plugin::audit('automation_schedule_saved', 'rule', 0, ['interval' => $interval]);
        OSH_Plugin::redirect('osh-automation', __('زمان‌بندی اتوماسیون ذخیره شد.', 'omniseller-hub'));
    }

    public static function saveRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_rule');
        global $wpdb;
        $operatorInput = OSH_Plugin::postInput('operator');
        $operator = in_array($operatorInput, OSH_Automation::OPERATORS, true) ? $operatorInput : 'lte';
        $actionInput = OSH_Plugin::postInput('rule_action');
        $ruleAction = in_array($actionInput, OSH_Automation::ACTIONS, true) ? $actionInput : 'notify';
        $channelKey = OSH_Plugin::postKey('channel');
        $validChannels = array_map(static fn ($row) => (string) $row->channel_key, OSH_Automation::channels());
        if (!in_array($channelKey, $validChannels, true)) {
            OSH_Plugin::redirect('osh-automation', __('کانال هدف قاعده نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $name = OSH_Plugin::postText('name');
        if (trim($name) === '') {
            OSH_Plugin::redirect('osh-automation', __('نام قاعده لازم است.', 'omniseller-hub'), 'error');
        }
        $categoryId = OSH_Plugin::postInt('category', 0);
        if ($categoryId !== 0) {
            $categoryCheck = OSH_Admin_Products::validatePriceCategory($categoryId);
            if (!$categoryCheck['ok']) {
                OSH_Plugin::redirect('osh-automation', $categoryCheck['error'], 'error');
            }
        }
        $thresholdRaw = OSH_Plugin::postInput('threshold');
        if ($thresholdRaw === '' || !OSH_Plugin::postHas('threshold')) {
            OSH_Plugin::redirect('osh-automation', __('مقدار شرط نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $thresholdText = trim((string) $thresholdRaw);
        if ($thresholdText === '' || !is_numeric($thresholdText) || !is_finite((float) $thresholdText)) {
            OSH_Plugin::redirect('osh-automation', __('مقدار شرط باید عددی باشد.', 'omniseller-hub'), 'error');
        }
        $threshold = (int) $thresholdText;
        $inserted = $wpdb->insert(OSH_Plugin::table('rules'), [
            'name' => $name,
            'channel_key' => $channelKey,
            'category_id' => $categoryId,
            'operator' => $operator,
            'threshold' => $threshold,
            'action' => $ruleAction,
            'active' => 1,
            'created_at' => current_time('mysql')
        ]);
        if (!$inserted || (int) $wpdb->insert_id <= 0) {
            OSH_Plugin::redirect('osh-automation', __('ثبت قاعده ناموفق بود.', 'omniseller-hub'), 'error');
        }
        OSH_Plugin::audit('rule_saved', 'rule', (int) $wpdb->insert_id, ['operator' => $operator, 'action' => $ruleAction]);
        OSH_Plugin::redirect('osh-automation', __('قاعده ذخیره شد.', 'omniseller-hub'));
    }

    public static function deleteRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_delete_rule');
        global $wpdb;
        $id = OSH_Plugin::postInt('rule_id', 0);
        if ($id <= 0) {
            OSH_Plugin::redirect('osh-automation', __('قاعده پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $rule = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('rules') . ' WHERE id = %d', $id));
        if (!$rule) {
            OSH_Plugin::redirect('osh-automation', __('قاعده پیدا نشد یا قبلاً حذف شده است.', 'omniseller-hub'), 'error');
        }
        OSH_Automation::releaseRule($id, (string) $rule->channel_key);
        $deleted = $wpdb->delete(OSH_Plugin::table('rules'), ['id' => $id], ['%d']);
        if ($deleted !== 1) {
            OSH_Plugin::redirect('osh-automation', __('حذف قاعده ناموفق بود.', 'omniseller-hub'), 'error');
        }
        OSH_Plugin::audit('rule_deleted', 'rule', $id);
        OSH_Plugin::redirect('osh-automation', __('قاعده حذف شد.', 'omniseller-hub'));
    }

    public static function toggleRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_toggle_rule');
        global $wpdb;
        $id = OSH_Plugin::postInt('rule_id', 0);
        $rule = $id > 0 ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('rules') . ' WHERE id = %d', $id)) : null;
        if (!$rule) {
            OSH_Plugin::redirect('osh-automation', __('قاعده پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $updated = $wpdb->query($wpdb->prepare('UPDATE ' . OSH_Plugin::table('rules') . ' SET active = 1 - active WHERE id = %d', $id));
        if ($updated !== 1) {
            OSH_Plugin::redirect('osh-automation', __('تغییر وضعیت قاعده ناموفق بود.', 'omniseller-hub'), 'error');
        }
        if ((int) $rule->active === 1) {
            OSH_Automation::releaseRule($id, (string) $rule->channel_key);
        }
        OSH_Plugin::audit('rule_toggled', 'rule', $id);
        OSH_Plugin::redirect('osh-automation', __('وضعیت قاعده تغییر کرد.', 'omniseller-hub'));
    }

    public static function runRules(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_run_rules');
        $result = OSH_Automation::run();
        if (!empty($result['skipped'])) {
            OSH_Plugin::redirect('osh-automation', __('اجرای خودکار دیگری در حال انجام است. لطفاً بعداً دوباره تلاش کنید.', 'omniseller-hub'), 'error');
        }
        $message = sprintf(__('%d قاعده اجرا شد؛ %d اقدام انجام شد.', 'omniseller-hub'), (int) ($result['rules'] ?? 0), (int) ($result['actions'] ?? 0));
        if (!empty($result['notifications_sent']) || !empty($result['notifications_failed']) || !empty($result['notifications_suppressed'])) {
            $message .= sprintf(
                __(' %d ایمیل توسط انتقال‌دهنده پذیرفته شد (تحویل به صندوق تأیید نشده)؛ %d ایمیل ناموفق بود؛ %d اعلان تکراری سرکوب شد.', 'omniseller-hub'),
                (int) ($result['notifications_accepted'] ?? $result['notifications_sent'] ?? 0),
                (int) ($result['notifications_failed'] ?? 0),
                (int) ($result['notifications_suppressed'] ?? 0)
            );
        }
        OSH_Plugin::redirect('osh-automation', $message, !empty($result['notifications_failed']) ? 'error' : 'success');
    }
}
