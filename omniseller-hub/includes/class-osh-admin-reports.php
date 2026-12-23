<?php
/**
 * Admin reports, price history, CSV export and history undo pages.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Admin_Reports
{
    public static function pageReports(): void
    {
        OSH_Admin_UI::shell(__('گزارش‌ها', 'omniseller-hub'), __('تحلیل واقعی داده‌های فروشگاه و عملیات', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            [$from, $to, $channelFilterKey, $start, $end] = self::reportFilters($_GET);
            $channelWhere = $channelFilterKey !== '' ? ' AND channel_key = %s' : '';
            $channelArgs = array_merge([$start, $end], $channelFilterKey !== '' ? [$channelFilterKey] : []);
            $channelStats = $wpdb->get_results('SELECT channel_key, COUNT(*) n, MIN(price) min_price, MAX(price) max_price, AVG(price) avg_price FROM ' . OSH_Plugin::table('channel_prices') . ($channelFilterKey !== '' ? $wpdb->prepare(' WHERE channel_key = %s', $channelFilterKey) : '') . ' GROUP BY channel_key ORDER BY n DESC');
            $maxChannel = 1;
            foreach ($channelStats as $row) {
                $maxChannel = max($maxChannel, (int) $row->n);
            }
            $changes = $wpdb->get_results($wpdb->prepare('SELECT channel_key, status, COUNT(*) n FROM ' . OSH_Plugin::table('price_history') . " WHERE created_at BETWEEN %s AND %s{$channelWhere} GROUP BY channel_key, status ORDER BY n DESC", ...$channelArgs));
            $totalChanges = array_sum(array_map(static fn ($row) => (int) $row->n, $changes));
            $batchStats = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) n, COALESCE(SUM(success),0) ok, COALESCE(SUM(failed),0) failed FROM ' . OSH_Plugin::table('batches') . ' WHERE created_at BETWEEN %s AND %s GROUP BY status', $start, $end));
            $jobStats = $wpdb->get_results($wpdb->prepare('SELECT channel_key, status, COUNT(*) n FROM ' . OSH_Plugin::table('jobs') . " WHERE created_at BETWEEN %s AND %s{$channelWhere} GROUP BY channel_key, status", ...$channelArgs));
            $failedJobs = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('jobs') . " WHERE status = 'failed' AND created_at BETWEEN %s AND %s{$channelWhere} ORDER BY id DESC LIMIT 8", ...$channelArgs));
            $failedBatches = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . OSH_Plugin::table('batches') . ' WHERE failed > 0 AND created_at BETWEEN %s AND %s ORDER BY created_at DESC LIMIT 8', $start, $end));
            $channelCount = count($channelStats);
            $failedJobCount = 0;
            foreach ($jobStats as $row) {
                if ($row->status === 'failed') {
                    $failedJobCount += (int) $row->n;
                }
            }
            $channels = $wpdb->get_results('SELECT channel_key, label FROM ' . OSH_Plugin::table('channels') . ' ORDER BY id');
            $auditRows = $wpdb->get_results('SELECT a.id, a.created_at, a.user_id, a.action, a.object_type, a.object_id, a.details, u.display_name FROM ' . OSH_Plugin::table('audit') . " a LEFT JOIN {$wpdb->users} u ON u.ID = a.user_id ORDER BY a.id DESC LIMIT 50") ?: [];
            $salesReport = OSH_Reports::salesReport($from, $to);
            $campaignReport = OSH_Reports::campaignReport($from, $to, $channelFilterKey);
            $notificationSummary = OSH_Reports::notificationReport(OSH_Reports::MAX_NOTIFICATION_ROWS)['counts'];
            $campaignStatusLabels = ['DRAFT' => __('پیش‌نویس', 'omniseller-hub'), 'SCHEDULED' => __('زمان‌بندی‌شده', 'omniseller-hub'), 'ACTIVE' => __('فعال', 'omniseller-hub'), 'FAILED' => __('ناموفق (تداخل/خطا)', 'omniseller-hub'), 'COMPLETED' => __('پایان‌یافته', 'omniseller-hub'), 'CANCELLED' => __('لغوشده', 'omniseller-hub')];
            ?>
            <form method="get" class="osh-filters">
                <input type="hidden" name="page" value="osh-reports">
                <label><?php echo esc_html__('از', 'omniseller-hub'); ?><input type="date" name="from" value="<?php echo esc_attr($from); ?>"></label>
                <label><?php echo esc_html__('تا', 'omniseller-hub'); ?><input type="date" name="to" value="<?php echo esc_attr($to); ?>"></label>
                <label><?php echo esc_html__('کانال', 'omniseller-hub'); ?><select name="channel"><option value=""><?php echo esc_html__('همه کانال‌ها', 'omniseller-hub'); ?></option><?php foreach ($channels as $channelRow) : ?><option value="<?php echo esc_attr($channelRow->channel_key); ?>" <?php selected($channelFilterKey, $channelRow->channel_key); ?>><?php echo esc_html($channelRow->label); ?></option><?php endforeach; ?></select></label>
                <button class="button"><?php echo esc_html__('اعمال فیلتر', 'omniseller-hub'); ?></button>
            </form>
            <p class="osh-help"><?php echo esc_html(sprintf(__('ورودی‌های تاریخ در این فیلتر میلادی (YYYY-MM-DD) هستند؛ بازهٔ انتخابی برابر است با %1$s تا %2$s.', 'omniseller-hub'), OSH_Utils::jdate($from . ' 00:00:00', false), OSH_Utils::jdate($to . ' 00:00:00', false))); ?></p>

            <div class="osh-tabs-nav" data-osh-tabs role="tablist" aria-label="<?php echo esc_attr__('بخش‌های گزارش', 'omniseller-hub'); ?>">
                <button type="button" id="osh-report-tab-sales" role="tab" aria-selected="true" aria-controls="osh-report-panel-sales" tabindex="0" class="osh-tabbtn is-active" data-osh-tab="sales"><?php echo esc_html__('فروش و منبع', 'omniseller-hub'); ?></button>
                <button type="button" id="osh-report-tab-campaigns" role="tab" aria-selected="false" aria-controls="osh-report-panel-campaigns" tabindex="-1" class="osh-tabbtn" data-osh-tab="campaigns"><?php echo esc_html__('کمپین و اعلان', 'omniseller-hub'); ?></button>
                <button type="button" id="osh-report-tab-prices" role="tab" aria-selected="false" aria-controls="osh-report-panel-prices" tabindex="-1" class="osh-tabbtn" data-osh-tab="prices"><?php echo esc_html__('قیمت و خروجی', 'omniseller-hub'); ?></button>
            </div>
            <div class="osh-tabpanel is-active" id="osh-report-panel-sales" role="tabpanel" aria-labelledby="osh-report-tab-sales" data-osh-panel="sales">
            <section class="osh-panel">
                <h2><?php echo esc_html__('گزارش فروش ووکامرس (منبع رسمی)', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('مبنای تاریخ: تاریخ ایجاد سفارش به وقت سایت (', 'omniseller-hub'); ?><?php echo esc_html($salesReport['timezone']); ?><?php echo esc_html__(') از', 'omniseller-hub'); ?> <?php echo esc_html($from); ?> <?php echo esc_html__('۰۰:۰۰:۰۰ تا پایان', 'omniseller-hub'); ?> <?php echo esc_html($to); ?><?php echo esc_html__('. وضعیت‌های شامل: در حال انجام، تکمیل‌شده، بازپرداخت‌شده (سفارش‌های کاملاً بازپرداخت‌شده حذف نمی‌شوند). خارج از گزارش: در انتظار پرداخت، در انتظار بررسی، ناموفق، لغوشده، پیش‌نویس و زباله. فروش ناخالص مجموع مبلغ اصلی سفارش‌ها، بازپرداخت مجموع بازپرداخت‌های ثبت‌شده روی همان سفارش‌ها تا لحظه گزارش، و فروش خالص = ناخالص − بازپرداخت است. سود، حاشیه و ارزش انبار محاسبه نمی‌شود. انتساب کانال فقط از فیلد منبعِ ثبت‌شده روی خود سفارش خوانده می‌شود و سفارش بدون منبع در ستون «نامشخص» می‌ماند؛ هیچ منبعی حدس زده نمی‌شود.', 'omniseller-hub'); ?></p>
                <?php if (empty($salesReport['ok'])) : ?>
                    <p class="muted"><?php echo esc_html((string) ($salesReport['error'] ?? esc_html__('گزارش فروش در دسترس نیست.', 'omniseller-hub'))); ?></p>
                <?php else : ?>
                    <?php if (!empty($salesReport['truncated'])) : ?>
                        <p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('گزارش ناقص', 'omniseller-hub'); ?></span> <?php echo esc_html__('تعداد سفارش‌های بازه از سقف', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n((int) $salesReport['max_orders'])); ?> <?php echo esc_html__('بیشتر است؛ اعداد فقط تا سقف پیمایش‌شده‌اند و نباید به‌عنوان کل بازه تفسیر شوند.', 'omniseller-hub'); ?></p>
                    <?php endif; ?>
                    <?php if (!$salesReport['currencies']) : ?>
                        <p class="muted"><?php echo esc_html__('سفارش واجد شرایطی در این بازه پیدا نشد.', 'omniseller-hub'); ?></p>
                    <?php endif; ?>
                    <?php if ($salesReport['currencies']) : ?>
                        <div class="osh-stats">
                            <div class="osh-stat stat-blue"><span><?php echo esc_html__('تعداد سفارش‌ها', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n((int) $salesReport['orders'])); ?></strong><small><?php echo esc_html__('سفارش‌های استاندارد ووکامرس', 'omniseller-hub'); ?></small></div>
                            <?php foreach ($salesReport['currencies'] as $currencyCode => $currencyTotals) : ?>
                                <div class="osh-stat stat-green"><span><?php echo esc_html__('فروش ناخالص (', 'omniseller-hub'); ?><?php echo esc_html($currencyCode); ?>)</span><strong><?php echo wp_kses_post(wc_price((float) $currencyTotals['gross'], ['currency' => $currencyCode])); ?></strong><small><?php echo esc_html__('پیش از بازپرداخت', 'omniseller-hub'); ?></small></div>
                            <?php endforeach; ?>
                        </div>
                        <table class="osh-table"><thead><tr><th><?php echo esc_html__('ارز', 'omniseller-hub'); ?></th><th><?php echo esc_html__('سفارش‌ها', 'omniseller-hub'); ?></th><th><?php echo esc_html__('فروش ناخالص', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بازپرداخت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('فروش خالص', 'omniseller-hub'); ?></th></tr></thead><tbody>
                        <?php foreach ($salesReport['currencies'] as $currencyCode => $currencyTotals) : ?>
                            <tr>
                                <td><?php echo esc_html($currencyCode); ?></td>
                                <td><?php echo esc_html(number_format_i18n((int) $currencyTotals['orders'])); ?></td>
                                <td><?php echo wp_kses_post(wc_price((float) $currencyTotals['gross'], ['currency' => $currencyCode])); ?></td>
                                <td><?php echo wp_kses_post(wc_price((float) $currencyTotals['refunds'], ['currency' => $currencyCode])); ?></td>
                                <td><?php echo wp_kses_post(wc_price((float) $currencyTotals['net'], ['currency' => $currencyCode])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody></table>
                    <?php endif; ?>
                    <p class="osh-help"><?php echo esc_html__('صفحات پیمایش‌شده:', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n((int) $salesReport['scanned_pages'])); ?> <?php echo esc_html__('از حداکثر', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n(OSH_Reports::MAX_ORDER_PAGES)); ?> <?php echo esc_html__('(هر صفحه', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n(OSH_Reports::ORDER_PAGE_SIZE)); ?> <?php echo esc_html__('سفارش).', 'omniseller-hub'); ?></p>
                    <h3><?php echo esc_html__('فروش به تفکیک منبع ورود', 'omniseller-hub'); ?></h3>
                    <p class="osh-help"><?php echo esc_html__('منبع فقط وقتی به تلگرام یا بله نسبت داده می‌شود که مشتری از لینک ردیابی‌شده همان کانال وارد شود و همان‌جا سفارش دهد. سفارش بدون نشانگر کانال در ردیف «نامشخص» می‌ماند و هیچ کانالی حدس زده نمی‌شود. این اعداد «سفارش منتسب‌شده» هستند، نه تعداد کلیک یا بازدید؛ کلیک سنجیده نمی‌شود.', 'omniseller-hub'); ?></p>
                    <?php if (empty($salesReport['sources'])) : ?>
                        <p class="muted"><?php echo esc_html__('در این بازه سفارش واجد شرایطی برای تفکیک منبع وجود ندارد؛ سفارش بدون نشانگر کانال در صورت وجود با عنوان «نامشخص» نمایش داده می‌شود.', 'omniseller-hub'); ?></p>
                    <?php else : ?>
                        <table class="osh-table"><thead><tr><th><?php echo esc_html__('منبع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('سفارش‌ها', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ارز', 'omniseller-hub'); ?></th><th><?php echo esc_html__('فروش ناخالص', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بازپرداخت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('فروش خالص', 'omniseller-hub'); ?></th></tr></thead><tbody>
                        <?php foreach ($salesReport['sources'] as $sourceKey => $sourceTotals) : ?>
                            <?php
                            $sourceLabel = $sourceKey === 'unknown' ? __('نامشخص', 'omniseller-hub') : OSH_Orders::label($sourceKey);
                            $first = true;
                            foreach ((array) $sourceTotals['currencies'] as $currencyCode => $currencyTotals) :
                                ?>
                                <tr>
                                    <td><?php if ($first) : ?><strong><?php echo esc_html($sourceLabel); ?></strong><?php if (in_array($sourceKey, ['telegram', 'bale'], true)) : ?> <span class="osh-pill ok"><?php echo esc_html__('کانال', 'omniseller-hub'); ?></span><?php endif; ?><?php endif; ?></td>
                                    <td><?php if ($first) : ?><?php echo esc_html(number_format_i18n((int) $sourceTotals['orders'])); ?><?php endif; ?></td>
                                    <td><?php echo esc_html($currencyCode); ?></td>
                                    <td><?php echo wp_kses_post(wc_price((float) $currencyTotals['gross'], ['currency' => $currencyCode])); ?></td>
                                    <td><?php echo wp_kses_post(wc_price((float) $currencyTotals['refunds'], ['currency' => $currencyCode])); ?></td>
                                    <td><?php echo wp_kses_post(wc_price((float) $currencyTotals['net'], ['currency' => $currencyCode])); ?></td>
                                </tr>
                                <?php
                                $first = false;
                            endforeach;
                            ?>
                        <?php endforeach; ?>
                        </tbody></table>
                        <?php endif; ?>
                <?php endif; ?>
            </section>
            </div>
            <div class="osh-tabpanel" id="osh-report-panel-campaigns" role="tabpanel" aria-labelledby="osh-report-tab-campaigns" data-osh-panel="campaigns">
            <section class="osh-panel">
                <h2><?php echo esc_html__('چرخه کمپین‌ها', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('کمپین‌های دارای بازه مشترک با بازه گزارش. «اعمال‌شده فعال» ردیف‌های applied، «بازگردانده‌شده» فقط ردیف‌های undone با شاهد صریح، «ردشده» ردیف‌های skipped، «ردشده هنگام اعمال» از Audit اعمال، و «ناموفق» فقط خطاهای ثبت‌شده است. پایان یا لغو بدون شاهد بازگردانی هرگز موفق گزارش نمی‌شود و در ستون «نیازمند بررسی» با علت مشخص می‌آید. ستون‌های رویداد برای کانال انتخابی فیلتر می‌شوند، اما ستون «نیازمند بررسی» همیشه کل کمپین را در همه کانال‌ها می‌سنجد تا خطای یک کانال پنهان نماند. خطاهای Audit سطح کمپین کانال ندارند و در فیلتر کانال نیز شمرده می‌شوند.', 'omniseller-hub'); ?></p>
                <?php if (!empty($campaignReport['truncated'])) : ?><p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('فهرست محدود', 'omniseller-hub'); ?></span> <?php echo esc_html__('فقط', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n(OSH_Reports::MAX_CAMPAIGNS)); ?> <?php echo esc_html__('کمپین اول نمایش داده شده است.', 'omniseller-hub'); ?></p><?php endif; ?>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('کمپین', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بازه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اعمال‌شده فعال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بازگردانده‌شده', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ردشده', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ردشده هنگام اعمال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ناموفق', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مالکیت کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('نیازمند بررسی', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (empty($campaignReport['campaigns'])) : ?><tr class="osh-empty-row"><td colspan="10"><div class="osh-empty is-compact"><?php echo esc_html__('کمپینی در این بازه پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($campaignReport['campaigns'] as $campaignRow) : ?>
                    <tr>
                        <td><?php echo esc_html($campaignRow['name']); ?> <small class="muted">#<?php echo esc_html($campaignRow['id']); ?></small></td>
                        <td><span class="osh-pill <?php echo OSH_Campaigns::normalizeStatus($campaignRow['status']) === 'ACTIVE' ? 'ok' : (OSH_Campaigns::normalizeStatus($campaignRow['status']) === 'FAILED' ? 'danger' : 'muted'); ?>"><?php echo esc_html($campaignStatusLabels[OSH_Campaigns::normalizeStatus($campaignRow['status'])] ?? $campaignRow['status']); ?></span></td>
                        <td><?php echo esc_html(OSH_Utils::jdate($campaignRow['start_at'], false)); ?> <?php echo esc_html__('تا', 'omniseller-hub'); ?> <?php echo esc_html(OSH_Utils::jdate($campaignRow['end_at'], false)); ?></td>
                        <td><?php echo esc_html(number_format_i18n((int) $campaignRow['applied_open'])); ?></td>
                        <td><?php echo esc_html(number_format_i18n((int) $campaignRow['restored'])); ?></td>
                        <td><?php echo esc_html(number_format_i18n((int) $campaignRow['skipped'])); ?></td>
                        <td><?php echo $campaignRow['apply_skipped'] === null ? '—' : esc_html(number_format_i18n((int) $campaignRow['apply_skipped'])); ?></td>
                        <td><?php echo esc_html(number_format_i18n((int) $campaignRow['failed'])); ?></td>
                        <td><?php echo esc_html(number_format_i18n((int) $campaignRow['owned'])); ?></td>
                        <td><?php if ($campaignRow['unresolved']) : ?><span class="osh-pill danger" title="<?php echo esc_attr(implode(esc_html__('، ', 'omniseller-hub'), $campaignRow['unresolved_reasons'])); ?>"><?php echo esc_html__('نیازمند بررسی', 'omniseller-hub'); ?></span><small class="muted"><?php echo esc_html(implode(esc_html__('، ', 'omniseller-hub'), $campaignRow['unresolved_reasons'])); ?></small><?php else : ?><span class="osh-pill ok"><?php echo esc_html__('شفاف', 'omniseller-hub'); ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('خلاصه وضعیت اعلان‌ها', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('تفکیک واقعی «در صف»، «تلاش‌شده»، «پذیرفته‌شده توسط انتقال‌دهنده ایمیل»، «ناموفق» و «تحویل تأییدشده» بر پایه', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n(OSH_Reports::MAX_NOTIFICATION_ROWS)); ?> <?php echo esc_html__('رکورد اخیر. اعلان‌های ایمیل این نسخه همگام‌اند و صف پایدار ندارند؛ ارسال موفق فقط به معنی پذیرش سرویس ایمیل است و رسیدن به صندوق گیرنده را ثابت نمی‌کند.', 'omniseller-hub'); ?></p>
                <div class="osh-stats">
                    <div class="osh-stat stat-purple"><span><?php echo esc_html__('در صف / تلاش‌شده', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($notificationSummary['queued'] + $notificationSummary['attempted'])); ?></strong><small><?php echo esc_html__('در صف:', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n($notificationSummary['queued'])); ?> <?php echo esc_html__('· تلاش‌شده:', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n($notificationSummary['attempted'])); ?></small></div>
                    <div class="osh-stat stat-blue"><span><?php echo esc_html__('پذیرفته‌شده توسط انتقال‌دهنده', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($notificationSummary['accepted'])); ?></strong><small><?php echo esc_html__('تحویل تأیید نشده', 'omniseller-hub'); ?></small></div>
                    <div class="osh-stat stat-gold"><span><?php echo esc_html__('ناموفق', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($notificationSummary['failed'])); ?></strong><small><?php echo esc_html__('خطای ثبت‌شده', 'omniseller-hub'); ?></small></div>
                    <div class="osh-stat stat-green"><span><?php echo esc_html__('تحویل تأییدشده', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($notificationSummary['delivery_confirmed'])); ?></strong><small><?php echo esc_html__('شاهد تحویل واقعی', 'omniseller-hub'); ?></small></div>
                </div>
                <p class="osh-help"><?php echo esc_html__('رکوردهای نامشخص قدیمی:', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n($notificationSummary['unknown'])); ?> <?php echo esc_html__('· نمای کامل در', 'omniseller-hub'); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=osh-automation')); ?>"><?php echo esc_html__('صفحه اتوماسیون', 'omniseller-hub'); ?></a>.</p>
            </section>
            </div>
            <div class="osh-tabpanel" id="osh-report-panel-prices" role="tabpanel" aria-labelledby="osh-report-tab-prices" data-osh-panel="prices">
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                <?php OSH_Plugin::nonceField('osh_export_price_history'); ?>
                <input type="hidden" name="action" value="osh_export_price_history">
                <input type="hidden" name="from" value="<?php echo esc_attr($from); ?>">
                <input type="hidden" name="to" value="<?php echo esc_attr($to); ?>">
                <input type="hidden" name="channel" value="<?php echo esc_attr($channelFilterKey); ?>">
                <button class="button button-secondary"><?php echo esc_html__('خروجی CSV تاریخچه قیمت (', 'omniseller-hub'); ?><?php echo esc_html(OSH_Utils::jdate($from . ' 00:00:00', false)); ?> <?php echo esc_html__('تا', 'omniseller-hub'); ?> <?php echo esc_html(OSH_Utils::jdate($to . ' 00:00:00', false)); ?>)</button>
            </form>
            <div class="osh-stats">
                <div class="osh-stat stat-purple"><span><?php echo esc_html__('تغییرات قیمت بازه', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($totalChanges)); ?></strong><small><?php echo esc_html__('در تاریخچه', 'omniseller-hub'); ?></small></div>
                <div class="osh-stat stat-blue"><span><?php echo esc_html__('کانال‌های دارای قیمت', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($channelCount)); ?></strong><small><?php echo esc_html__('ردیف قیمت کانال', 'omniseller-hub'); ?></small></div>
                <div class="osh-stat stat-green"><span><?php echo esc_html__('عملیات گروهی', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n(array_sum(array_map(static fn ($row) => (int) $row->n, $batchStats)))); ?></strong><small><?php echo esc_html__('تاریخچه عملیات', 'omniseller-hub'); ?></small></div>
                <div class="osh-stat stat-gold"><span><?php echo esc_html__('ارسال‌های ناموفق', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($failedJobCount)); ?></strong><small><?php echo esc_html__('ارسال ناموفق', 'omniseller-hub'); ?></small></div>
            </div>

            <div class="osh-grid two">
                <section class="osh-panel">
                    <h2><?php echo esc_html__('قیمت‌های کانال', 'omniseller-hub'); ?></h2>
                    <div class="osh-chart" role="img" aria-label="<?php echo esc_attr__('نمودار تعداد قیمت هر کانال', 'omniseller-hub'); ?>">
                        <?php if (!$channelStats) : ?><p class="muted"><?php echo esc_html__('هنوز قیمت کانالی ثبت نشده است.', 'omniseller-hub'); ?></p><?php endif; ?>
                        <?php foreach ($channelStats as $row) : $barPct = max(0, min(100, (int) round(((int) $row->n / $maxChannel) * 100))); ?>
                            <div class="osh-bar"><span class="osh-bar-value"><?php echo esc_html(number_format_i18n($row->n)); ?></span><svg class="osh-bar-fill" viewBox="0 0 30 100" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect x="0" y="<?php echo esc_attr(100 - $barPct); ?>" width="30" height="<?php echo esc_attr($barPct); ?>"></rect></svg><small><?php echo esc_html(OSH_Plugin::channelLabel((string) $row->channel_key)); ?></small></div>
                        <?php endforeach; ?>
                    </div>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تعداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کمترین', 'omniseller-hub'); ?></th><th><?php echo esc_html__('میانگین', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بیشترین', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php foreach ($channelStats as $row) : ?><tr><td><?php echo esc_html(OSH_Plugin::channelLabel((string) $row->channel_key)); ?></td><td><?php echo esc_html($row->n); ?></td><td><?php echo wp_kses_post(wc_price((float) $row->min_price)); ?></td><td><?php echo wp_kses_post(wc_price((float) $row->avg_price)); ?></td><td><?php echo wp_kses_post(wc_price((float) $row->max_price)); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                </section>

                <section class="osh-panel">
                    <h2><?php echo esc_html__('تغییرات قیمت در بازه', 'omniseller-hub'); ?></h2>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تعداد', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$changes) : ?><tr class="osh-empty-row"><td colspan="3"><div class="osh-empty is-compact"><?php echo esc_html__('تغییری ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($changes as $row) : ?><tr><td><?php echo esc_html(OSH_Plugin::channelLabel((string) $row->channel_key)); ?></td><td><span class="osh-pill <?php echo esc_attr(OSH_Reports::historyStatusClass((string) $row->status)); ?>"><?php echo esc_html(OSH_Reports::historyStatusLabel((string) $row->status)); ?></span></td><td><?php echo esc_html(number_format_i18n($row->n)); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                </section>
            </div>

            <div class="osh-grid two">
                <section class="osh-panel">
                    <h2><?php echo esc_html__('عملیات گروهی', 'omniseller-hub'); ?></h2>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تعداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موفق', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ناموفق', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$batchStats) : ?><tr class="osh-empty-row"><td colspan="4"><div class="osh-empty is-compact"><?php echo esc_html__('عملیاتی ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($batchStats as $row) : ?><tr><td><?php echo esc_html(OSH_Plugin::batchStatusLabel((string) $row->status)); ?></td><td><?php echo esc_html($row->n); ?></td><td><?php echo esc_html($row->ok); ?></td><td><?php echo esc_html($row->failed); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                    <?php if ($failedBatches) : ?>
                        <h3><?php echo esc_html__('عملیات دارای خطا', 'omniseller-hub'); ?></h3>
                        <table class="osh-table"><thead><tr><th><?php echo esc_html__('شناسه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ناموفق', 'omniseller-hub'); ?></th><th></th></tr></thead><tbody>
                        <?php foreach ($failedBatches as $batch) : ?><tr><td><code><?php echo esc_html($batch->id); ?></code></td><td><?php echo esc_html($batch->failed); ?></td><td><a class="button" href="<?php echo esc_url(add_query_arg(['page' => 'osh-pricing', 'batch_id' => $batch->id], admin_url('admin.php'))); ?>"><?php echo esc_html__('جزئیات', 'omniseller-hub'); ?></a></td></tr><?php endforeach; ?>
                        </tbody></table>
                    <?php endif; ?>
                </section>

                <section class="osh-panel">
                    <h2><?php echo esc_html__('ارسال‌های کانال', 'omniseller-hub'); ?></h2>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تعداد', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$jobStats) : ?><tr class="osh-empty-row"><td colspan="3"><div class="osh-empty is-compact"><?php echo esc_html__('ارسالی ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($jobStats as $row) : ?><tr><td><?php echo esc_html(OSH_Plugin::channelLabel((string) $row->channel_key)); ?></td><td><?php echo esc_html(OSH_Plugin::jobStatusLabel((string) $row->status)); ?></td><td><?php echo esc_html($row->n); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                    <?php if ($failedJobs) : ?>
                        <h3><?php echo esc_html__('خطاهای اخیر', 'omniseller-hub'); ?></h3>
                        <table class="osh-table"><thead><tr><th><?php echo esc_html__('شناسه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تلاش', 'omniseller-hub'); ?></th><th><?php echo esc_html__('خطا', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدام', 'omniseller-hub'); ?></th></tr></thead><tbody>
                        <?php foreach ($failedJobs as $job) : ?><tr><td>#<?php echo esc_html($job->id); ?></td><td><?php echo esc_html(OSH_Plugin::channelLabel((string) $job->channel_key)); ?></td><td><?php echo esc_html((int) $job->attempts); ?></td><td><?php echo esc_html(mb_substr((string) $job->error, 0, 120)); ?></td><td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این ارسال ناموفق دوباره در صف قرار بگیرد؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_retry_job'); ?><input type="hidden" name="action" value="osh_retry_job"><input type="hidden" name="job_id" value="<?php echo esc_attr($job->id); ?>"><input type="hidden" name="return_to" value="osh-reports"><button class="button"><?php echo esc_html__('تلاش مجدد', 'omniseller-hub'); ?></button></form></td></tr><?php endforeach; ?>
                        </tbody></table>
                    <?php endif; ?>
                </section>
            </div>
            </div>

            <section class="osh-panel">
                <h2><?php echo esc_html__('رویدادهای اخیر (Audit)', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('آخرین ۵۰ رویداد مهم با نام کاربر، نوع عملیات، محصول/کانال و جزئیات پاک‌سازی‌شده نمایش داده می‌شود.', 'omniseller-hub'); ?></p>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کاربر', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رویداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مورد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('جزئیات', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$auditRows) : ?><tr class="osh-empty-row"><td colspan="5"><div class="osh-empty is-compact"><?php echo esc_html__('رویدادی ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($auditRows as $auditRow) : ?>
                    <?php
                    $auditDetails = json_decode((string) $auditRow->details, true);
                    $detailParts = [];
                    if (is_array($auditDetails)) {
                        foreach ($auditDetails as $detailKey => $detailValue) {
                            if (!is_scalar($detailValue)) {
                                continue;
                            }
                            $detailKey = (string) $detailKey;
                            if (!str_starts_with($detailKey, 'has_') && preg_match('/token|password|secret|api_key|authorization/i', $detailKey)) {
                                continue;
                            }
                            if (is_bool($detailValue)) {
                                $detailValue = $detailValue ? 'true' : 'false';
                            }
                            $detailParts[] = $detailKey . '=' . mb_substr((string) $detailValue, 0, 80);
                        }
                    }
                    ?>
                    <tr>
                        <td><?php echo esc_html(OSH_Utils::jdate((string) $auditRow->created_at)); ?></td>
                        <td><?php echo esc_html($auditRow->display_name ?: '#' . (int) $auditRow->user_id); ?></td>
                        <td><?php echo esc_html(OSH_Plugin::auditLabel((string) $auditRow->action)); ?></td>
                        <td><?php echo esc_html((string) $auditRow->object_type . ($auditRow->object_id ? ' #' . (int) $auditRow->object_id : '')); ?></td>
                        <td><?php echo esc_html(implode(' · ', $detailParts)); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            </section>
            <?php
        });
    }

    /** Validated report range shared by the page and the CSV export. */
    public static function reportFilters(array $input): array
    {
        $date = static function ($value): string {
            if (!is_scalar($value)) {
                return '';
            }
            $value = sanitize_text_field(wp_unslash((string) $value));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
                return '';
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());
            return $parsed && $parsed->format('Y-m-d') === $value ? $value : '';
        };
        $from = $date($input['from'] ?? '');
        $to = $date($input['to'] ?? '');
        if ($from === '') {
            $from = wp_date('Y-m-d', strtotime('-29 days'));
        }
        if ($to === '') {
            $to = wp_date('Y-m-d');
        }
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $fromDate = DateTimeImmutable::createFromFormat('!Y-m-d', $from, wp_timezone());
        $toDate = DateTimeImmutable::createFromFormat('!Y-m-d', $to, wp_timezone());
        if ($fromDate && $toDate && (int) $fromDate->diff($toDate)->days > 366) {
            $from = $toDate->modify('-366 days')->format('Y-m-d');
        }
        $channelInput = $input['channel'] ?? '';
        $channel = is_scalar($channelInput) ? sanitize_key(wp_unslash((string) $channelInput)) : '';
        return [$from, $to, $channel, $from . ' 00:00:00', $to . ' 23:59:59'];
    }

    /** Neutralizes spreadsheet formula prefixes in exported CSV cells. */
    public static function csvSafeCell($value): string
    {
        $text = (string) $value;
        if ($text === '') {
            return '';
        }
        if (in_array($text[0], ["\t", "\r", "\n"], true)) {
            return "'" . $text;
        }
        // Spreadsheet apps may ignore leading whitespace/control characters before
        // evaluating a formula prefix, so inspect the first non-whitespace byte.
        $leadingTrimmed = preg_replace('/^[\x00-\x20\x7F\p{Z}\x{FEFF}]+/u', '', $text);
        if (!is_string($leadingTrimmed)) {
            $leadingTrimmed = preg_replace('/^[\x00-\x20\x7F]+/', '', $text);
        }
        if ($leadingTrimmed !== '' && in_array($leadingTrimmed[0], ['=', '+', '-', '@'], true)) {
            return "'" . $text;
        }
        return $text;
    }

    /** @return array{filename: string, rows: array, from: string, to: string, channel: string} */
    public static function priceHistoryExport(array $input): array
    {
        global $wpdb;
        [$from, $to, $channel, $start, $end] = self::reportFilters($input);
        $where = 'created_at BETWEEN %s AND %s';
        $args = [$start, $end];
        if ($channel !== '') {
            $where .= ' AND channel_key = %s';
            $args[] = $channel;
        }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, created_at, channel_key, product_id, variation_id, old_price, new_price, status, batch_id FROM ' . OSH_Plugin::table('price_history') . " WHERE {$where} ORDER BY id DESC LIMIT 50000", ...$args), ARRAY_A);
        return [
            'filename' => 'osh-price-history-' . $from . '-' . $to . ($channel !== '' ? '-' . $channel : '') . '.csv',
            'rows' => $rows,
            'from' => $from,
            'to' => $to,
            'channel' => $channel,
        ];
    }

    public static function exportPriceHistory(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_export_price_history');
        $export = self::priceHistoryExport($_POST);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $export['filename'] . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['id', 'created_at', 'channel_key', 'product_id', 'variation_id', 'old_price', 'new_price', 'status', 'batch_id'], ',', '"', '');
        foreach ($export['rows'] as $row) {
            fputcsv($out, array_map([self::class, 'csvSafeCell'], array_values($row)), ',', '"', '');
        }
        fclose($out);
        OSH_Plugin::audit('price_history_exported', 'report', 0, ['from' => $export['from'], 'to' => $export['to'], 'channel' => $export['channel'], 'rows' => count($export['rows'])]);
        exit;
    }

    public static function pageHistory(): void
    {
        OSH_Admin_UI::shell(__('تاریخچه قیمت', 'omniseller-hub'), __('همه تغییرات قیمت، کانال‌ها و تنوع‌ها', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $H = OSH_Plugin::table('price_history');
            $channel = OSH_Plugin::getKey('channel');
            $status = OSH_Plugin::getKey('status');
            $batch = OSH_Plugin::getText('batch');
            $paged = max(1, OSH_Plugin::getInt('paged', 1));
            $perPage = 40;
            $where = '1=1';
            $params = [];
            if ($channel !== '') {
                $where .= ' AND channel_key = %s';
                $params[] = $channel;
            }
            if ($status !== '') {
                $where .= ' AND status = %s';
                $params[] = $status;
            }
            if ($batch !== '') {
                $where .= ' AND batch_id LIKE %s';
                $params[] = '%' . $wpdb->esc_like($batch) . '%';
            }
            $total = (int) $wpdb->get_var($params ? $wpdb->prepare("SELECT COUNT(*) FROM {$H} WHERE {$where}", $params) : "SELECT COUNT(*) FROM {$H} WHERE {$where}");
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$H} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", array_merge($params, [$perPage, ($paged - 1) * $perPage])));
            $pages = max(1, (int) ceil($total / $perPage));
            ?>
            <section class="osh-panel">
                <form method="get" class="osh-filters">
                    <input type="hidden" name="page" value="osh-history">
                    <label><?php echo esc_html__('کانال', 'omniseller-hub'); ?><select name="channel">
                        <option value=""><?php echo esc_html__('همه کانال‌ها', 'omniseller-hub'); ?></option>
                        <?php foreach (['woocommerce' => __('ووکامرس', 'omniseller-hub'), 'telegram' => __('تلگرام', 'omniseller-hub'), 'bale' => __('بله', 'omniseller-hub')] as $key => $label) : ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($channel, $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?><select name="status">
                        <option value=""><?php echo esc_html__('همه وضعیت‌ها', 'omniseller-hub'); ?></option>
                        <?php foreach (['applied', 'pending', 'ending', 'undone', 'skipped', 'failed', 'missing'] as $key) : ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($status, $key); ?>><?php echo esc_html(OSH_Reports::historyStatusLabel($key)); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><?php echo esc_html__('شناسه عملیات', 'omniseller-hub'); ?><input type="text" name="batch" value="<?php echo esc_attr($batch); ?>" placeholder="<?php echo esc_attr__('شناسه عملیات', 'omniseller-hub'); ?>"></label>
                    <button class="button"><?php echo esc_html__('فیلتر', 'omniseller-hub'); ?></button>
                    <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=osh-history')); ?>"><?php echo esc_html__('پاک کردن', 'omniseller-hub'); ?></a>
                </form>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت قبل', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت بعد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('عملیات', 'omniseller-hub'); ?></th><th></th></tr></thead><tbody>
                <?php if (!$rows) : ?><tr class="osh-empty-row"><td colspan="9"><div class="osh-empty is-compact"><?php echo esc_html__('ردیفی با این فیلتر پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php $seenUndoBatches = []; foreach ($rows as $row) : ?>
                    <?php $title = get_the_title((int) $row->product_id) ?: '#' . $row->product_id; ?>
                    <?php $canUndo = in_array((string) $row->status, ['applied', 'pending'], true) && !isset($seenUndoBatches[(string) $row->batch_id]) && (str_starts_with($row->batch_id, 'pb_') || str_starts_with($row->batch_id, 'bt_') || str_starts_with($row->batch_id, 'mk_') || str_starts_with($row->batch_id, 'ch_')); if ($canUndo) : $seenUndoBatches[(string) $row->batch_id] = true; endif; ?>
                    <tr>
                        <td><?php echo esc_html(OSH_Utils::jdate($row->created_at)); ?></td>
                        <td><?php echo esc_html($title); ?></td>
                        <td><?php echo esc_html($row->variation_id ?: '—'); ?></td>
                        <td><?php echo esc_html(OSH_Plugin::channelLabel((string) $row->channel_key)); ?></td>
                        <td><?php echo wp_kses_post(wc_price((float) $row->old_price)); ?></td>
                        <td><?php echo wp_kses_post(wc_price((float) $row->new_price)); ?></td>
                        <td><span class="osh-pill <?php echo esc_attr(OSH_Reports::historyStatusClass((string) $row->status)); ?>"><?php echo esc_html(OSH_Reports::historyStatusLabel((string) $row->status)); ?></span></td>
                        <td><code><?php echo esc_html($row->batch_id); ?></code></td>
                        <td>
                            <?php if ($canUndo && str_starts_with($row->batch_id, 'ch_')) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این دستهٔ قیمت کانال بازگردانی شود؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_undo_batch'); ?><input type="hidden" name="action" value="osh_undo_batch"><input type="hidden" name="batch_id" value="<?php echo esc_attr($row->batch_id); ?>"><button class="button"><?php echo esc_html__('بازگردانی کانال', 'omniseller-hub'); ?></button></form>
                            <?php elseif ($canUndo) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این دسته قیمت بازگردانی شود؟', 'omniseller-hub'); ?>"><?php OSH_Plugin::nonceField('osh_undo_batch'); ?><input type="hidden" name="action" value="osh_undo_batch"><input type="hidden" name="batch_id" value="<?php echo esc_attr($row->batch_id); ?>"><button class="button"><?php echo esc_html__('بازگردانی دسته', 'omniseller-hub'); ?></button></form>
                            <?php elseif (!in_array((string) $row->status, ['applied', 'pending', 'undone'], true)) : ?>
                                <span class="muted"><?php echo esc_html__('غیرقابل بازگردانی', 'omniseller-hub'); ?></span>
                            <?php else : ?>
                                <span class="muted"><?php echo esc_html__('از صفحه کمپین', 'omniseller-hub'); ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <div class="osh-pagination">
                    <?php for ($page = 1; $page <= min($pages, 30); $page++) : ?>
                        <a class="button <?php echo $page === $paged ? 'button-primary' : ''; ?>" href="<?php echo esc_url(add_query_arg(['page' => 'osh-history', 'channel' => $channel, 'status' => $status, 'batch' => $batch, 'paged' => $page], admin_url('admin.php'))); ?>"><?php echo esc_html(OSH_Utils::faDigits((string) $page)); ?></a>
                    <?php endfor; ?>
                    <span class="muted"><?php echo esc_html(sprintf(esc_html__('%s ردیف', 'omniseller-hub'), OSH_Utils::faDigits((string) $total))); ?></span>
                </div>
            </section>
            <?php
        });
    }

    public static function undoBatchHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_undo_batch');
        $batchId = OSH_Plugin::postText('batch_id');
        if ($batchId === '') {
            OSH_Plugin::redirect('osh-history', __('شناسه دسته نامعتبر است.', 'omniseller-hub'), 'error');
        }
        if (str_starts_with($batchId, 'ch_')) {
            $result = OSH_Admin_Products::undoChannelBatch($batchId);
        } elseif (str_starts_with($batchId, 'pb_') || str_starts_with($batchId, 'bt_') || str_starts_with($batchId, 'mk_')) {
            $result = OSH_Admin_Products::undoPriceBatch($batchId);
        } else {
            OSH_Plugin::redirect('osh-history', __('این دسته از صفحه کمپین‌ها بازگردانی می‌شود.', 'omniseller-hub'), 'error');
            return;
        }
        OSH_Plugin::audit('history_batch_undone', 'batch', 0, ['batch' => $batchId] + $result);
        OSH_Plugin::redirect('osh-history', sprintf(__('بازگردانی %s: %d برگشت، %d رد شد.', 'omniseller-hub'), $batchId, $result['restored'] ?? 0, $result['skipped'] ?? 0));
    }
}
