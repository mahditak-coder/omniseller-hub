<?php
/**
 * Admin shell, menu, notices, dashboard, general settings and internal guide rendering.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_Admin_UI
{
    /** Six top-level sections; each can contain tabs for related tools. */
    public static function navGroups(): array
    {
        return [
            'omniseller-hub' => ['label' => __('خانه', 'omniseller-hub'), 'icon' => 'dashicons-dashboard', 'pages' => ['omniseller-hub' => __('خانه', 'omniseller-hub')]],
            'osh-pricing' => ['label' => __('محصولات', 'omniseller-hub'), 'icon' => 'dashicons-tag', 'pages' => ['osh-pricing' => __('محصولات و قیمت', 'omniseller-hub'), 'osh-campaigns' => __('تخفیف‌ها', 'omniseller-hub'), 'osh-inventory' => __('موجودی', 'omniseller-hub'), 'osh-announcements' => __('اطلاعیه کمپین', 'omniseller-hub')]],
            'osh-orders' => ['label' => __('سفارش‌ها', 'omniseller-hub'), 'icon' => 'dashicons-list-view', 'pages' => ['osh-orders' => __('سفارش‌ها', 'omniseller-hub')]],
            'osh-channels' => ['label' => __('کانال‌ها', 'omniseller-hub'), 'icon' => 'dashicons-share', 'pages' => ['osh-channels' => __('اتصال و انتشار', 'omniseller-hub'), 'osh-publication' => __('وضعیت انتشار', 'omniseller-hub'), 'osh-templates' => __('قالب پیام‌ها', 'omniseller-hub')]],
            'osh-reports' => ['label' => __('گزارش‌ها', 'omniseller-hub'), 'icon' => 'dashicons-chart-area', 'pages' => ['osh-reports' => __('فروش و منبع', 'omniseller-hub'), 'osh-history' => __('تاریخچه قیمت', 'omniseller-hub')]],
            'osh-settings' => ['label' => __('تنظیمات', 'omniseller-hub'), 'icon' => 'dashicons-admin-generic', 'pages' => ['osh-settings' => __('عمومی', 'omniseller-hub'), 'osh-automation' => __('اتوماسیون', 'omniseller-hub'), 'osh-sync' => __('بررسی و تعمیر', 'omniseller-hub')]],
        ];
    }

    public static function adminBodyClass($classes)
    {
        $page = OSH_Plugin::getKey('page');
        if ($page === 'omniseller-hub' || str_starts_with($page, 'osh-')) {
            $classes = trim((string) $classes . ' osh-admin-page');
        }
        return $classes;
    }

    public static function menuParent($parentFile)
    {
        $page = OSH_Plugin::getKey('page');
        foreach (self::navGroups() as $group) {
            if (isset($group['pages'][$page])) {
                return 'omniseller-hub';
            }
        }
        return $parentFile;
    }

    public static function menuSubmenu($submenuFile)
    {
        $page = OSH_Plugin::getKey('page');
        foreach (self::navGroups() as $group) {
            if (isset($group['pages'][$page])) {
                return (string) array_key_first($group['pages']);
            }
        }
        return $submenuFile;
    }

    public static function menu(): void
    {
        add_menu_page('OmniSeller Hub', 'OmniSeller Hub', OSH_Plugin::CAP, 'omniseller-hub', [OSH_Plugin::class, 'pageDashboard'], 'dashicons-networking', 56);
        add_submenu_page('omniseller-hub', __('خانه', 'omniseller-hub'), __('خانه', 'omniseller-hub'), OSH_Plugin::CAP, 'omniseller-hub', [OSH_Plugin::class, 'pageDashboard']);
        add_submenu_page('omniseller-hub', __('محصولات', 'omniseller-hub'), __('محصولات', 'omniseller-hub'), OSH_Plugin::CAP, 'osh-pricing', [OSH_Plugin::class, 'pagePricing']);
        add_submenu_page('omniseller-hub', __('سفارش‌ها', 'omniseller-hub'), __('سفارش‌ها', 'omniseller-hub'), OSH_Plugin::CAP, 'osh-orders', [OSH_Plugin::class, 'pageOrders']);
        add_submenu_page('omniseller-hub', __('کانال‌ها', 'omniseller-hub'), __('کانال‌ها', 'omniseller-hub'), OSH_Plugin::CAP, 'osh-channels', [OSH_Plugin::class, 'pageChannels']);
        add_submenu_page('omniseller-hub', __('گزارش‌ها', 'omniseller-hub'), __('گزارش‌ها', 'omniseller-hub'), OSH_Plugin::CAP, 'osh-reports', [OSH_Plugin::class, 'pageReports']);
        add_submenu_page('omniseller-hub', __('تنظیمات', 'omniseller-hub'), __('تنظیمات', 'omniseller-hub'), OSH_Plugin::CAP, 'osh-settings', [OSH_Plugin::class, 'pageSettings']);
        $hidden = [
            'osh-inventory' => [OSH_Plugin::class, 'pageInventory'],
            'osh-campaigns' => [OSH_Plugin::class, 'pageCampaigns'],
            'osh-templates' => [OSH_Plugin::class, 'pageTemplates'],
            'osh-publication' => [OSH_Publication::class, 'page'],
            'osh-announcements' => [OSH_Campaign_Announcements::class, 'page'],
            'osh-history' => [OSH_Plugin::class, 'pageHistory'],
            'osh-automation' => [OSH_Plugin::class, 'pageAutomation'],
            'osh-sync' => [OSH_Plugin::class, 'pageSync'],
            'osh-guide' => [OSH_Plugin::class, 'pageGuide'],
        ];
        foreach ($hidden as $slug => $callback) {
            add_submenu_page('', $slug, $slug, OSH_Plugin::CAP, $slug, $callback);
            remove_submenu_page('', $slug);
        }
    }

    public static function assets(string $hook): void
    {
        if (!str_contains($hook, 'omniseller-hub') && !str_contains($hook, 'osh-')) {
            return;
        }
        wp_enqueue_style('osh-admin', OSH_Plugin::assetUrl('admin.css'), [], OSH_VERSION);
        wp_enqueue_style('dashicons');
        wp_enqueue_script('osh-admin-js', OSH_Plugin::assetUrl('admin.js'), [], OSH_VERSION, true);
        wp_localize_script('osh-admin-js', 'OSH_AJAX', [
            'url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('osh_batch_status'),
            'product_nonce' => wp_create_nonce('osh_product_search')
        ]);
        wp_localize_script('osh-admin-js', 'OSH_L10N', [
            'light' => __('حالت روشن', 'omniseller-hub'),
            'dark' => __('حالت تیره', 'omniseller-hub'),
            'confirmDefault' => __('ادامه می‌دهید؟', 'omniseller-hub'),
            'selected' => __('%d مورد انتخاب شده', 'omniseller-hub'),
            'searching' => __('در حال جست‌وجو…', 'omniseller-hub'),
            'searchFound' => __('%d محصول پیدا شد.', 'omniseller-hub'),
            'searchEmpty' => __('محصولی پیدا نشد؛ گزینه‌های فعلی حفظ شد.', 'omniseller-hub'),
            'searchError' => __('جست‌وجو ناموفق بود؛ گزینه‌های فعلی حفظ شد.', 'omniseller-hub'),
            'mediaPrompt' => __('شناسه فایل در کتابخانه رسانه را وارد کن:', 'omniseller-hub'),
            'chooseVideo' => __('انتخاب ویدیو', 'omniseller-hub'),
            'choosePhoto' => __('انتخاب عکس', 'omniseller-hub'),
            'batchSummary' => __('%1$d موفق · %2$d ناموفق · %3$d کل', 'omniseller-hub'),
            'jalaliMonths' => OSH_Utils::months(),
            'jalaliWeekdays' => [
                __('ش', 'omniseller-hub'),
                __('ی', 'omniseller-hub'),
                __('د', 'omniseller-hub'),
                __('س', 'omniseller-hub'),
                __('چ', 'omniseller-hub'),
                __('پ', 'omniseller-hub'),
                __('ج', 'omniseller-hub'),
            ],
            'jalaliToday' => OSH_Utils::mysqlToJalaliDate(current_time('mysql')),
            'jalaliInvalid' => __('تاریخ شمسی نامعتبر است؛ روز و ماه و سال کبیسه را بررسی کنید.', 'omniseller-hub'),
            'jalaliPrevMonth' => __('ماه قبل', 'omniseller-hub'),
            'jalaliNextMonth' => __('ماه بعد', 'omniseller-hub'),
            'jalaliPrevYear' => __('سال قبل', 'omniseller-hub'),
            'jalaliNextYear' => __('سال بعد', 'omniseller-hub'),
            'jalaliChoose' => __('انتخاب تاریخ', 'omniseller-hub'),
            'jalaliClose' => __('بستن تقویم', 'omniseller-hub'),
        ]);
    }

    public static function wooNotice(): void
    {
        if (OSH_Plugin::wooActive() || !current_user_can(OSH_Plugin::CAP)) {
            return;
        }
        echo wp_kses_post(__('<div class="notice notice-error"><p><strong>OmniSeller Hub:</strong> ووکامرس فعال نیست. مدیریت محصول، قیمت، موجودی و سفارش نیازمند نصب و فعال‌سازی WooCommerce است.</p></div>', 'omniseller-hub'));
    }

    public static function notice(): void
    {
        $rawNotice = OSH_Plugin::getInput('osh_notice');
        if ($rawNotice === '') {
            return;
        }
        $type = OSH_Plugin::getInput('osh_type', 'success') === 'error' ? 'error' : 'success';
        $notice = sanitize_text_field(rawurldecode($rawNotice));
        $role = $type === 'error' ? 'alert' : 'status';
        $live = $type === 'error' ? 'assertive' : 'polite';
        printf('<div class="osh-notice %s" role="%s" aria-live="%s">%s</div>', esc_attr($type), esc_attr($role), esc_attr($live), esc_html($notice));
    }

    public static function shell(string $title, string $subtitle, callable $render): void
    {
        if (!current_user_can(OSH_Plugin::CAP)) {
            wp_die(esc_html__('دسترسی مجاز نیست.', 'omniseller-hub'), 403);
        }
        $groups = self::navGroups();
        $current = OSH_Plugin::getKey('page', 'omniseller-hub');
        $groupKey = '';
        foreach ($groups as $key => $group) {
            if (isset($group['pages'][$current])) {
                $groupKey = $key;
                break;
            }
        }
        $pluginLocale = OSH_Plugin::pluginLocale();
        $htmlLang = $pluginLocale === 'fa_IR' ? 'fa' : str_replace('_', '-', $pluginLocale);
        echo '<a class="osh-skip-link" href="#osh-main-content">' . esc_html__('پرش به محتوای اصلی', 'omniseller-hub') . '</a>';
        echo '<div class="wrap osh-wrap osh-app" dir="' . (OSH_Plugin::isPluginRtl() ? 'rtl' : 'ltr') . '" lang="' . esc_attr($htmlLang) . '">';
        echo '<main id="osh-main-content" class="osh-main" tabindex="-1">';
        echo '<div class="osh-page-head">';
        echo '<div class="osh-page-title"><span class="osh-logo-mark" aria-hidden="true"><span class="dashicons dashicons-store"></span></span><div><h1>' . esc_html($title) . '</h1><p class="osh-sub">' . esc_html($subtitle) . '</p></div></div>';
        echo '<div class="osh-page-tools"><span class="osh-collapse-tools" data-osh-collapse-tools hidden><button type="button" class="button button-small" data-osh-collapse-all>' . esc_html__('جمع‌کردن همه', 'omniseller-hub') . '</button><button type="button" class="button button-small" data-osh-expand-all>' . esc_html__('بازکردن همه', 'omniseller-hub') . '</button></span><button type="button" class="button button-small" data-osh-theme-toggle aria-pressed="false" aria-label="' . esc_attr__('تغییر حالت روشن و تیره', 'omniseller-hub') . '">' . esc_html__('حالت تیره', 'omniseller-hub') . '</button><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=osh-guide')) . '">' . esc_html__('راهنما', 'omniseller-hub') . '</a><span class="osh-pill muted">' . esc_html__('نسخه ', 'omniseller-hub') . esc_html(OSH_Plugin::version()) . '</span></div>';
        echo '</div>';
        if ($groupKey !== '' && count($groups[$groupKey]['pages']) > 1) {
            echo '<nav class="osh-subtabs" aria-label="' . esc_attr__('بخش‌های مرتبط', 'omniseller-hub') . '">';
            foreach ($groups[$groupKey]['pages'] as $slug => $label) {
                printf(
                    '<a class="osh-subtab%s" href="%s"%s>%s</a>',
                    $slug === $current ? ' is-active' : '',
                    esc_url(admin_url('admin.php?page=' . $slug)),
                    $slug === $current ? ' aria-current="page"' : '',
                    esc_html($label)
                );
            }
            echo '</nav>';
        }
        self::notice();
        $render();
        echo '</main></div>';
    }

    public static function pageDashboard(): void
    {
        self::shell(__('خانه', 'omniseller-hub'), __('خلاصه وضعیت فروشگاه و قدم‌های بعدی', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!OSH_Plugin::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><h2>ووکامرس فعال نیست</h2><p class="osh-help">برای استفاده از افزونه، ابتدا ووکامرس را نصب و فعال کنید.</p></div>', 'omniseller-hub'));
                return;
            }
            $published = (int) wp_count_posts('product')->publish;
            $channels = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('channels') . ' ORDER BY id');
            $channelStatus = [];
            $activeChannels = 0;
            foreach ($channels as $channelRow) {
                $connector = OSH_Connector_Registry::get($channelRow->channel_key);
                $status = $connector ? $connector->status() : ['verified' => false, 'detail' => ''];
                $channelStatus[$channelRow->channel_key] = $status;
                $activeChannels += !empty($status['verified']) ? 1 : 0;
            }
            $pendingJobs = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . OSH_Plugin::table('jobs') . " WHERE status IN ('pending','running')");
            $failedJobs = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . OSH_Plugin::table('jobs') . " WHERE status IN ('failed','unknown')");
            $outOfStock = 0;
            $lookup = $wpdb->prefix . 'wc_product_meta_lookup';
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $lookup)) === $lookup) {
                $outOfStock = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$lookup} WHERE stock_status = 'outofstock'");
            } else {
                $oosPage = 1;
                $oosMaxPages = max(1, (int) apply_filters('osh_dashboard_count_max_pages', 100));
                do {
                    $oosResult = wc_get_products(['limit' => 100, 'page' => $oosPage, 'return' => 'ids', 'stock_status' => 'outofstock', 'paginate' => true]);
                    $oosIds = is_object($oosResult) && isset($oosResult->products) ? (array) $oosResult->products : (is_array($oosResult) ? $oosResult : []);
                    $outOfStock += count($oosIds);
                    $oosTotal = is_object($oosResult) && isset($oosResult->max_num_pages) ? max(1, (int) $oosResult->max_num_pages) : 1;
                    $oosPage++;
                } while ($oosPage <= $oosTotal && $oosPage <= $oosMaxPages && count($oosIds) === 100);
            }
            $invMismatch = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . OSH_Plugin::table('inventory') . " i LEFT JOIN {$wpdb->postmeta} m ON m.post_id = IF(i.variation_id > 0, i.variation_id, i.product_id) AND m.meta_key = '_stock' WHERE i.warehouse = 'main' AND m.meta_value IS NOT NULL AND i.qty <> CAST(m.meta_value AS SIGNED)");
            $blockedCampaigns = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . OSH_Plugin::table('campaigns') . " WHERE status IN ('FAILED','blocked')");
            $alerts = [];
            if ($failedJobs > 0) {
                $alerts[] = [__('ارسال ناموفق کانال', 'omniseller-hub'), $failedJobs, 'osh-sync'];
            }
            if ($invMismatch > 0) {
                $alerts[] = [__('مغایرت موجودی', 'omniseller-hub'), $invMismatch, 'osh-sync'];
            }
            if ($blockedCampaigns > 0) {
                $alerts[] = [__('کمپین مسدود', 'omniseller-hub'), $blockedCampaigns, 'osh-campaigns'];
            }
            $alerts = array_slice($alerts, 0, 3);
            $templateCount = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . OSH_Plugin::table('templates') . ' WHERE is_active = 1');
            $setup = [
                [__('اتصال تلگرام تأیید شده', 'omniseller-hub'), !empty($channelStatus['telegram']['verified']), 'osh-channels', __('تنظیم اتصال', 'omniseller-hub')],
                [__('اتصال بله تأیید شده', 'omniseller-hub'), !empty($channelStatus['bale']['verified']), 'osh-channels', __('تنظیم اتصال', 'omniseller-hub')],
                [__('قالب پیام فعال وجود دارد', 'omniseller-hub'), $templateCount > 0, 'osh-templates', __('مدیریت قالب‌ها', 'omniseller-hub')],
                [__('حداقل یک محصول منتشر شده است', 'omniseller-hub'), $published > 0, 'osh-pricing', __('مدیریت محصولات', 'omniseller-hub')],
            ];
            ?>
            <div class="osh-stats">
                <div class="osh-stat stat-purple"><span><?php echo esc_html__('محصولات منتشرشده', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($published)); ?></strong><small><?php echo esc_html__('در ووکامرس', 'omniseller-hub'); ?></small></div>
                <div class="osh-stat stat-blue"><span><?php echo esc_html__('کانال‌های آماده', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($activeChannels)); ?></strong><small><?php echo esc_html__('از', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n(count($channels))); ?> <?php echo esc_html__('کانال', 'omniseller-hub'); ?></small></div>
                <div class="osh-stat stat-green"><span><?php echo esc_html__('عملیات در صف', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($pendingJobs)); ?></strong><small><?php echo esc_html(number_format_i18n($failedJobs)); ?> <?php echo esc_html__('نیازمند بررسی', 'omniseller-hub'); ?></small></div>
                <div class="osh-stat stat-gold"><span><?php echo esc_html__('محصولات ناموجود', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($outOfStock)); ?></strong><small><?php echo esc_html__('در فروشگاه', 'omniseller-hub'); ?></small></div>
            </div>

            <section class="osh-panel">
                <h2><?php echo esc_html__('نیازمند توجه', 'omniseller-hub'); ?></h2>
                <?php if ($alerts) : ?>
                    <div class="osh-alerts">
                        <?php foreach ($alerts as [$alertLabel, $alertCount, $alertPage]) : ?>
                            <a class="osh-alert is-warn" href="<?php echo esc_url(admin_url('admin.php?page=' . $alertPage)); ?>">
                                <strong><?php echo esc_html(number_format_i18n($alertCount)); ?></strong><span><?php echo esc_html($alertLabel); ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php else : ?>
                    <div class="osh-state is-success"><strong><?php echo esc_html__('همه‌چیز عادی است؛ موردی برای بررسی وجود ندارد.', 'omniseller-hub'); ?></strong></div>
                <?php endif; ?>
            </section>

            <div class="osh-grid two">
                <section class="osh-panel">
                    <h2><?php echo esc_html__('راه‌اندازی', 'omniseller-hub'); ?></h2>
                    <ul class="osh-checks">
                        <?php foreach ($setup as [$setupLabel, $setupDone, $setupPage, $setupAction]) : ?>
                            <li>
                                <span class="osh-pill <?php echo $setupDone ? 'ok' : 'muted'; ?>"><?php echo $setupDone ? '✓' : '○'; ?></span>
                                <?php echo esc_html($setupLabel); ?>
                                <?php if (!$setupDone) : ?>
                                    <a href="<?php echo esc_url(admin_url('admin.php?page=' . $setupPage)); ?>"><?php echo esc_html($setupAction); ?></a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
                <section class="osh-panel">
                    <h2><?php echo esc_html__('دسترسی سریع', 'omniseller-hub'); ?></h2>
                    <div class="osh-quick">
                        <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-pricing')); ?>"><span class="dashicons dashicons-tag" aria-hidden="true"></span><?php echo esc_html__('محصولات', 'omniseller-hub'); ?></a>
                        <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-channels')); ?>"><span class="dashicons dashicons-share" aria-hidden="true"></span><?php echo esc_html__('کانال‌ها', 'omniseller-hub'); ?></a>
                        <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-publication')); ?>"><span class="dashicons dashicons-visibility" aria-hidden="true"></span><?php echo esc_html__('وضعیت انتشار', 'omniseller-hub'); ?></a>
                        <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-announcements')); ?>"><span class="dashicons dashicons-megaphone" aria-hidden="true"></span><?php echo esc_html__('اطلاعیه کمپین', 'omniseller-hub'); ?></a>
                        <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-campaigns')); ?>"><span class="dashicons dashicons-tickets-alt" aria-hidden="true"></span><?php echo esc_html__('تخفیف‌ها', 'omniseller-hub'); ?></a>
                        <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-reports')); ?>"><span class="dashicons dashicons-chart-area" aria-hidden="true"></span><?php echo esc_html__('گزارش‌ها', 'omniseller-hub'); ?></a>
                    </div>
                </section>
            </div>
            <?php
        });
    }

    public static function pageSettings(): void
    {
        self::shell(__('تنظیمات', 'omniseller-hub'), __('تنظیمات کلی و دسترسی به ابزارهای پیشرفته', 'omniseller-hub'), function (): void {
            $woo = OSH_Plugin::wooActive();
            $channels = [
                'telegram' => OSH_Connector_Registry::get('telegram'),
                'bale' => OSH_Connector_Registry::get('bale'),
            ];
            ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('وضعیت فروشگاه', 'omniseller-hub'); ?></h2>
                <ul class="osh-list">
                    <li><?php echo esc_html__('ووکامرس:', 'omniseller-hub'); ?> <strong><?php echo $woo ? esc_html__('فعال', 'omniseller-hub') : esc_html__('فعال نیست', 'omniseller-hub'); ?></strong></li>
                    <?php foreach ($channels as $key => $connector) : ?>
                        <?php $status = $connector ? $connector->status() : ['verified' => false, 'detail' => '']; ?>
                        <li><?php echo esc_html(OSH_Plugin::channelLabel($key)); ?>: <strong><?php echo esc_html(!empty($status['verified']) ? esc_html__('آماده', 'omniseller-hub') : (!empty($status['detail']) ? $status['detail'] : esc_html__('تنظیم نشده', 'omniseller-hub'))); ?></strong></li>
                    <?php endforeach; ?>
                </ul>
                <div class="osh-quick">
                    <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-automation')); ?>"><span class="dashicons dashicons-controls-repeat" aria-hidden="true"></span><?php echo esc_html__('اتوماسیون', 'omniseller-hub'); ?></a>
                    <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-sync')); ?>"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php echo esc_html__('بررسی و تعمیر', 'omniseller-hub'); ?></a>
                    <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-guide')); ?>"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span><?php echo esc_html__('راهنما', 'omniseller-hub'); ?></a>
                </div>
            </section>
            <section class="osh-panel">
                <h2><?php echo esc_html__('زبان رابط افزونه', 'omniseller-hub'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php OSH_Plugin::nonceField('osh_save_general'); ?>
                    <input type="hidden" name="action" value="osh_save_general">
                    <label for="osh_locale"><?php echo esc_html__('زبان رابط افزونه', 'omniseller-hub'); ?></label>
                    <select name="osh_locale" id="osh_locale">
                        <option value="fa_IR" <?php selected(OSH_Plugin::pluginLocale(), 'fa_IR'); ?>><?php echo esc_html__('فارسی', 'omniseller-hub'); ?></option>
                        <option value="en_US" <?php selected(OSH_Plugin::pluginLocale(), 'en_US'); ?>>English</option>
                    </select>
                    <p class="osh-help"><?php echo esc_html__('زبان رابط افزونه مستقل از زبان پیش‌فرض سایت است و فقط بر متن‌های خود افزونه اثر می‌گذارد.', 'omniseller-hub'); ?></p>
                    <div class="osh-inline">
                        <button class="button button-primary"><?php echo esc_html__('ذخیره زبان رابط', 'omniseller-hub'); ?></button>
                    </div>
                </form>
            </section>
            <section class="osh-panel">
                <h2><?php echo esc_html__('حذف داده هنگام حذف افزونه', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('غیرفعال‌سازی افزونه داده‌های فروشگاه را حذف نمی‌کند. حذف کامل جدول‌ها و تنظیمات فقط هنگام حذف افزونه و تنها اگر گزینه زیر را صریحاً فعال کنید انجام می‌شود. پیش از فعال‌کردن این گزینه از پایگاه داده پشتیبان کامل بگیرید.', 'omniseller-hub'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form" data-osh-confirm="<?php echo esc_attr__('ذخیرهٔ تنظیمات حذف داده انجام شود؟ اگر گزینهٔ حذف کامل فعال باشد، هنگام حذف افزونه همهٔ داده‌ها پاک می‌شوند.', 'omniseller-hub'); ?>">
                    <?php OSH_Plugin::nonceField('osh_save_general'); ?>
                    <input type="hidden" name="action" value="osh_save_general">
                    <input type="hidden" name="delete_data_present" value="1">
                    <label class="osh-check"><input type="checkbox" name="delete_data" value="1" <?php checked(get_option('osh_delete_data_on_uninstall', 'no'), 'yes'); ?>> <?php echo esc_html__('حذف کامل داده‌های افزونه هنگام حذف افزونه (غیرقابل بازگشت)', 'omniseller-hub'); ?></label>
                    <div class="osh-inline">
                        <button class="button button-primary"><?php echo esc_html__('ذخیره تنظیمات حذف داده', 'omniseller-hub'); ?></button>
                    </div>
                </form>
            </section>
            <?php
        });
    }

    public static function saveGeneral(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_general');
        if (OSH_Plugin::postHas('delete_data_present') || !OSH_Plugin::postHas('osh_locale')) {
            update_option('osh_delete_data_on_uninstall', OSH_Plugin::postHas('delete_data') ? 'yes' : 'no', false);
        }
        if (OSH_Plugin::postHas('osh_locale')) {
            $locale = OSH_Plugin::postKey('osh_locale');
            if (in_array($locale, ['fa_IR', 'en_US'], true)) {
                update_option('osh_locale', $locale, false);
            }
        }
        OSH_Plugin::audit('general_saved', 'settings', 0, ['delete_data_on_uninstall' => get_option('osh_delete_data_on_uninstall'), 'plugin_locale' => OSH_Plugin::pluginLocale()]);
        OSH_Plugin::redirect('osh-settings', __('تنظیمات عمومی ذخیره شد.', 'omniseller-hub'));
    }

    public static function pageGuide(): void
    {
        $sections = [
            [__('شروع سریع', 'omniseller-hub'), __('پس از نصب، از منوی OmniSeller Hub وارد داشبورد شوید. برای مدیریت محصولات، ووکامرس باید فعال باشد.', 'omniseller-hub'), [__('نصب', 'omniseller-hub'), __('فروشگاه', 'omniseller-hub')]],
            [__('قیمت‌گذاری گروهی', 'omniseller-hub'), __('در «محصولات و قیمت» دسته‌بندی و نوع تغییر را انتخاب کنید. ابتدا «پیش‌نمایش» بزنید و سپس «اعمال تغییرات». هر تغییر در تاریخچه ثبت می‌شود.', 'omniseller-hub'), [__('قیمت', 'omniseller-hub'), __('تخفیف', 'omniseller-hub')]],
            [__('موجودی', 'omniseller-hub'), __('با دکمه همگام‌سازی، موجودی مرکزی از ووکامرس خوانده و مغایرت‌ها اصلاح می‌شود. ستون رزرو برای سفارش‌های در جریان است.', 'omniseller-hub'), [__('موجودی مرکزی', 'omniseller-hub'), __('ووکامرس', 'omniseller-hub')]],
            [__('اتصال تلگرام', 'omniseller-hub'), __('توکن ربات را از BotFather بگیرید، کانال مقصد را وارد کنید و «آزمایش اتصال و دسترسی کانال» را بزنید. این آزمایش دسترسی انتشار را بررسی می‌کند و پیام آزمایشی نمی‌فرستد. توکن رمزنگاری ذخیره می‌شود.', 'omniseller-hub'), [__('تلگرام', 'omniseller-hub'), __('کانال', 'omniseller-hub')]],
            [__('وضعیت انتشار و انتشار گروهی', 'omniseller-hub'), __('در بخش «کانال‌ها → وضعیت انتشار» وضعیت واقعی هر محصول در هر کانال را ببینید، با فیلتر کانال/دسته/وضعیت جست‌وجو کنید، موارد موردنظر را انتخاب و پیش‌نمایش بگیرید و پس از تأیید، انتشار گروهی را از همان مسیر صف و گیت انتشار تکی اجرا کنید. انتشار خودکار محصول جدید به‌صورت پیش‌فرض برای هر کانال خاموش است.', 'omniseller-hub'), [__('انتشار', 'omniseller-hub'), __('صف', 'omniseller-hub'), __('وضعیت انتشار', 'omniseller-hub')]],
            [__('اطلاعیه کمپین', 'omniseller-hub'), __('در بخش «محصولات → اطلاعیه کمپین» برای کمپین فعال، قالب قیمت را انتخاب کنید و نوع لینک را صریحاً مشخص کنید: لینک پیام قبلی محصول در همان کانال (پیش‌فرض) یا لینک عمومی سایت محصول. ابتدا پیش‌نمایش متن و دکمه‌ها را ببینید و سپس تأیید کنید. اگر لینک پیام کانال موجود نباشد، محصول با وضعیت مشخص نمایش داده می‌شود و لینک سایت بدون انتخاب صریح استفاده نمی‌شود.', 'omniseller-hub'), [__('اطلاعیه', 'omniseller-hub'), __('کمپین', 'omniseller-hub'), __('لینک', 'omniseller-hub')]],
            [__('اتصال بله', 'omniseller-hub'), __('توکن بازو را از @botfather در بله بگیرید، کانال مقصد را وارد کنید و «آزمایش اتصال و دسترسی کانال» را بزنید. بله از همان قرارداد تلگرام استفاده می‌کند؛ انتشار و ویرایش پیام پشتیبانی می‌شود و توکن رمزنگاری ذخیره می‌شود.', 'omniseller-hub'), [__('بله', 'omniseller-hub'), __('کانال', 'omniseller-hub'), __('انتشار', 'omniseller-hub')]],
            [__('رفع خطاهای رایج', 'omniseller-hub'), __('اگر ماژول ووکامرس خطا داد، ووکامرس را فعال کنید. اگر توکن تلگرام رد شد، آن را در BotFather بازتولید کنید.', 'omniseller-hub'), [__('خطا', 'omniseller-hub'), __('پشتیبانی', 'omniseller-hub')]]
        ];
        self::shell(__('راهنمای افزونه', 'omniseller-hub'), __('مرجع دائمی آموزش و رفع مشکل', 'omniseller-hub'), function () use ($sections): void {
            ?>
            <section class="osh-panel">
                <input id="osh-search" class="osh-search" type="search" placeholder="<?php echo esc_attr__('جست‌وجو در راهنما…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجو در راهنما', 'omniseller-hub'); ?>" aria-controls="osh-guide-list" data-osh-guide-search>
                <div class="osh-guide" id="osh-guide-list" data-osh-guide-list>
                    <?php foreach ($sections as [$title, $body, $tags]) : ?>
                        <article class="osh-guide-item" data-tags="<?php echo esc_attr(implode(' ', $tags) . ' ' . $title . ' ' . $body); ?>">
                            <h2><?php echo esc_html($title); ?></h2>
                            <p><?php echo esc_html($body); ?></p>
                            <div class="osh-tags"><?php foreach ($tags as $tag) : ?><span>#<?php echo esc_html($tag); ?></span><?php endforeach; ?></div>
                        </article>
                    <?php endforeach; ?>
                </div>
                <div id="osh-empty" class="osh-empty" role="status" hidden><strong><?php echo esc_html__('نتیجه‌ای پیدا نشد.', 'omniseller-hub'); ?></strong><span><?php echo esc_html__('عبارت دیگری را امتحان کنید.', 'omniseller-hub'); ?></span></div>
            </section>
            <?php
        });
    }
}
