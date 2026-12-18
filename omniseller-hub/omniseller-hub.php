<?php
/**
 * Plugin Name: OmniSeller Hub
 * Plugin URI:  https://github.com/mahditak-coder
 * Description: مرکز فرماندهی چندکاناله برای مدیریت محصول، قیمت، موجودی، انتشار و سفارش‌های ووکامرس همراه با اتصال کامل تلگرام و بله.
 * Version:     1.15.0
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * WC requires at least: 8.0
 * WC tested up to: 11.3
 * Author:      AI Product Company
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: omniseller-hub
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('OSH_VERSION', '1.15.0');
define('OSH_FILE', __FILE__);
define('OSH_DIR', plugin_dir_path(__FILE__));
define('OSH_URL', plugin_dir_url(__FILE__));

require_once OSH_DIR . 'includes/class-osh-pricing.php';
require_once OSH_DIR . 'includes/class-osh-db.php';
require_once OSH_DIR . 'includes/class-osh-connectors.php';
require_once OSH_DIR . 'includes/class-osh-upgrades.php';
require_once OSH_DIR . 'includes/class-osh-inventory.php';
require_once OSH_DIR . 'includes/class-osh-allocations.php';
require_once OSH_DIR . 'includes/class-osh-orders.php';
require_once OSH_DIR . 'includes/class-osh-channel-state.php';
require_once OSH_DIR . 'includes/class-osh-operations.php';
require_once OSH_DIR . 'includes/class-osh-automation.php';
require_once OSH_DIR . 'includes/class-osh-campaigns.php';
require_once OSH_DIR . 'includes/class-osh-batches.php';
require_once OSH_DIR . 'includes/class-osh-tasks.php';
require_once OSH_DIR . 'includes/class-osh-utils.php';
require_once OSH_DIR . 'includes/class-osh-reports.php';
require_once OSH_DIR . 'includes/class-osh-tracking.php';
require_once OSH_DIR . 'includes/class-osh-templates.php';
require_once OSH_DIR . 'includes/class-osh-media.php';

final class OSH_Plugin
{
    public const CAP = 'manage_woocommerce';

    public static function init(): void
    {
        self::loadTranslations();
        if (!OSH_Upgrades::ensure()) {
            add_action('admin_notices', [OSH_Upgrades::class, 'notice']);
            return;
        }
        add_action('admin_menu', [self::class, 'menu']);
        add_filter('parent_file', [self::class, 'menuParent']);
        add_filter('submenu_file', [self::class, 'menuSubmenu']);
        add_filter('admin_body_class', [self::class, 'adminBodyClass']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        add_action('admin_post_osh_save_telegram', [self::class, 'saveTelegram']);
        add_action('admin_post_osh_test_telegram', [self::class, 'testTelegram']);
        add_action('admin_post_osh_save_bale', [self::class, 'saveBale']);
        add_action('admin_post_osh_test_bale', [self::class, 'testBale']);
        add_action('admin_post_osh_apply_pricing', [self::class, 'applyPricing']);
        add_action('admin_post_osh_undo_pricing', [self::class, 'undoPricing']);
        add_action('admin_post_osh_preview_telegram', [self::class, 'previewTelegram']);
        add_action('admin_post_osh_save_channel_rule', [self::class, 'saveChannelRule']);
        add_action('admin_post_osh_delete_channel_rule', [self::class, 'deleteChannelRule']);
        add_action('admin_post_osh_apply_channel_rules', [self::class, 'applyChannelRulesHandler']);
        add_action('admin_post_osh_preview_channel_rules', [self::class, 'previewChannelRulesHandler']);
        add_action('admin_post_osh_batch_action', [self::class, 'batchAction']);
        add_action('admin_post_osh_undo_batch', [self::class, 'undoBatchHandler']);
        add_action('admin_post_osh_batch_retry', [self::class, 'batchRetryHandler']);
        add_action('admin_post_osh_retry_job', [self::class, 'retryJobHandler']);
        add_action('admin_post_osh_reconcile_job', [self::class, 'reconcileJobHandler']);
        add_action('admin_post_osh_export_price_history', [self::class, 'exportPriceHistory']);
        add_action('osh_process_batch', static function ($id): void {
            OSH_Batches::process((string) $id);
        });
        add_action('osh_process_task', [self::class, 'processTaskHook']);
        add_action('osh_automation_notifications', static function (): void {
            OSH_Automation::drainNotificationQueue();
        });
        add_action('admin_post_osh_undo_channel_prices', [self::class, 'undoChannelPricesHandler']);
        add_action('admin_post_osh_save_campaign', [self::class, 'saveCampaign']);
        add_action('admin_post_osh_apply_campaign', [self::class, 'applyCampaignHandler']);
        add_action('admin_post_osh_end_campaign', [self::class, 'endCampaignHandler']);
        add_action('admin_post_osh_delete_campaign', [self::class, 'deleteCampaignHandler']);
        add_action('osh_campaign_start', [self::class, 'campaignStart']);
        add_action('osh_campaign_end', [self::class, 'campaignEnd']);
        add_action('woocommerce_before_shop_loop_item_title', [self::class, 'campaignBadge'], 8);
        add_action('woocommerce_single_product_summary', [self::class, 'campaignBadge'], 6);
        add_action('wp_enqueue_scripts', [self::class, 'frontAssets']);
        add_filter('woocommerce_format_sale_price', [self::class, 'campaignSalePrice'], 10, 3);
        add_action('admin_post_osh_save_rule', [self::class, 'saveRule']);
        add_action('admin_post_osh_delete_rule', [self::class, 'deleteRule']);
        add_action('admin_post_osh_toggle_rule', [self::class, 'toggleRule']);
        add_action('admin_post_osh_run_rules', [self::class, 'runRules']);
        add_action('admin_post_osh_update_order', [self::class, 'updateOrder']);
        add_action('admin_post_osh_save_automation_schedule', [self::class, 'saveAutomationSchedule']);
        add_action('osh_run_automation', static function (): void {
            OSH_Automation::run();
        });
        add_action('woocommerce_product_set_stock', [OSH_Inventory::class, 'stockChanged']);
        add_action('woocommerce_variation_set_stock', [OSH_Inventory::class, 'stockChanged']);
        add_action('woocommerce_reduce_order_stock', [self::class, 'settleOrder'], 20);
        add_action('woocommerce_order_status_completed', [self::class, 'settleOrder'], 20);
        add_action('woocommerce_order_status_cancelled', [self::class, 'releaseOrder']);
        add_action('woocommerce_order_status_failed', [self::class, 'releaseOrder']);
        add_action('woocommerce_restore_order_stock', [self::class, 'releaseOrderStock'], 20);
        add_action('woocommerce_checkout_create_order', [OSH_Orders::class, 'tagCheckout']);
        add_action('woocommerce_checkout_order_processed', [self::class, 'attributeOrder'], 10, 1);
        add_action('woocommerce_store_api_checkout_update_order_meta', [self::class, 'attributeOrder'], 10, 1);
        add_action('woocommerce_store_api_checkout_order_processed', [self::class, 'attributeOrder'], 10, 1);
        add_action('admin_post_osh_create_manual_order', [self::class, 'createManualOrderHandler']);
        add_action('woocommerce_update_product', [self::class, 'queueChannelSync'], 30, 1);
        add_action('woocommerce_update_product_variation', [self::class, 'queueChannelSync'], 30, 1);
        add_action('before_delete_post', [self::class, 'forgetProductOperations']);
        add_action('woocommerce_order_refunded', [self::class, 'refundOrder'], 20, 2);
        add_action('admin_post_osh_reconcile_order', [self::class, 'reconcileOrderHandler']);
        add_action('admin_post_osh_sync_inventory', [self::class, 'syncInventory']);
        add_action('admin_post_osh_adjust_inventory', [self::class, 'adjustInventory']);
        add_action('admin_post_osh_set_allocation', [self::class, 'setAllocationHandler']);
        add_action('admin_post_osh_delete_allocation', [self::class, 'deleteAllocationHandler']);
        add_action('admin_post_osh_sync_repair', [self::class, 'syncRepairHandler']);
        add_action('admin_post_osh_sync_retry_jobs', [self::class, 'syncRetryJobsHandler']);
        add_action('admin_post_osh_sync_recover', [self::class, 'syncRecoverHandler']);
        add_action('wp_ajax_osh_batch_status', [self::class, 'ajaxBatchStatus']);
        add_action('wp_ajax_osh_product_search', [self::class, 'ajaxProductSearch']);
        add_action('admin_post_osh_preview_bale', [self::class, 'previewBale']);
        add_action('admin_post_osh_publish_telegram', [self::class, 'publishTelegram']);
        add_action('admin_post_osh_publish_bale', [self::class, 'publishBale']);
        add_action('admin_post_osh_save_template', [self::class, 'saveTemplateHandler']);
        add_action('admin_post_osh_delete_template', [self::class, 'deleteTemplateHandler']);
        add_action('admin_post_osh_duplicate_template', [self::class, 'duplicateTemplateHandler']);
        add_action('admin_post_osh_set_template_default', [self::class, 'setTemplateDefaultHandler']);
        add_action('admin_post_osh_restore_templates', [self::class, 'restoreTemplatesHandler']);
        add_action('admin_post_osh_preview_template', [self::class, 'previewTemplateHandler']);
        add_action('admin_post_osh_save_template_settings', [self::class, 'saveTemplateSettings']);
        add_action('admin_post_osh_save_product_media', [self::class, 'saveProductMedia']);
        add_action('admin_init', [self::class, 'adminCatchUpCampaigns']);
        add_action('osh_campaign_catchup', [self::class, 'campaignCron']);
        add_action('admin_init', static function (): void {
            OSH_Batches::recover();
        });
        add_action('admin_init', static function (): void {
            OSH_Tasks::recover();
        });
        add_action('admin_init', static function (): void {
            self::recoverJobs();
        });
        add_action('admin_post_osh_save_general', [self::class, 'saveGeneral']);
        add_action('admin_notices', [self::class, 'wooNotice']);
        add_action('osh_process_job', [self::class, 'processJob']);
    }

    /** Selected plugin interface language; independent from the site locale. */
    public static function pluginLocale(): string
    {
        $locale = (string) get_option('osh_locale', 'fa_IR');
        $locale = (string) apply_filters('osh_plugin_locale', $locale);
        return in_array($locale, ['fa_IR', 'en_US'], true) ? $locale : 'fa_IR';
    }

    /** Whether the plugin interface should use RTL direction for its selected locale. */
    public static function isPluginRtl(): bool
    {
        $locale = self::pluginLocale();
        return str_starts_with($locale, 'fa') || str_starts_with($locale, 'ar') || str_starts_with($locale, 'he') || str_starts_with($locale, 'ur');
    }

    /**
     * Loads the plugin textdomain while keeping the plugin language independent
     * from the site/user locale. Persian is the source language; English uses the
     * bundled en_US catalog. External WordPress language packs remain supported.
     */
    public static function loadTranslations(): void
    {
        global $l10n;
        $locale = self::pluginLocale();
        if ($locale === 'fa_IR') {
            // Source strings are Persian; override any auto-loaded catalog so an
            // English site locale cannot switch the plugin language unexpectedly.
            if (class_exists('NOOP_Translations')) {
                // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Plugin-scoped source override keeps plugin language independent from the site locale.
                $l10n['omniseller-hub'] = new NOOP_Translations();
            }
            return;
        }
        load_plugin_textdomain('omniseller-hub', false, dirname(plugin_basename(OSH_FILE)) . '/languages');
        $mofile = OSH_DIR . 'languages/omniseller-hub-' . $locale . '.mo';
        if (!is_readable($mofile)) {
            return;
        }
        $mo = new MO();
        if ($mo->import_from_file($mofile)) {
            // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Plugin-scoped MO keeps plugin language independent from the site locale.
            $l10n['omniseller-hub'] = $mo;
        }
    }

    /* ---------- install ---------- */

    public static function activate(): void
    {
        if (!OSH_Upgrades::ensure(true)) {
            wp_die(esc_html(OSH_Upgrades::message()));
        }
    }

    /** Plugin Action Scheduler hooks registered by this plugin. @return string[] */
    public static function scheduledActions(): array
    {
        return ['osh_process_batch', 'osh_process_task', 'osh_campaign_start', 'osh_campaign_end', 'osh_campaign_catchup', 'osh_run_automation', 'osh_process_job', 'osh_automation_notifications'];
    }

    /** Cancels plugin scheduled actions without touching stored store data. */
    public static function unscheduleScheduledActions(): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            // Empty hook + plugin group cancels every action in the group regardless of args.
            as_unschedule_all_actions('', [], 'omniseller-hub');
        }
    }

    /** Clears plugin-created transients (previews, cooldowns, feed cache) and cooldown options. */
    public static function clearPluginTransients(): void
    {
        global $wpdb;
        foreach (['osh_batch_recover', 'osh_job_recover', 'osh_campaign_admin_catchup', 'osh_blocked_campaign_retry'] as $transient) {
            delete_transient($transient);
        }
        $prefixes = ['_transient_timeout_osh_', '_transient_osh_', '_site_transient_timeout_osh_', '_site_transient_osh_'];
        $where = [];
        $args = [];
        foreach ($prefixes as $prefix) {
            $where[] = 'option_name LIKE %s';
            $args[] = $wpdb->esc_like($prefix) . '%';
        }
        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE " . implode(' OR ', $where), ...$args));
        foreach ((array) $names as $name) {
            $name = (string) $name;
            if (str_starts_with($name, '_transient_timeout_osh_')) {
                delete_transient(substr($name, strlen('_transient_timeout_')));
            } elseif (str_starts_with($name, '_transient_osh_')) {
                delete_transient(substr($name, strlen('_transient_')));
            } elseif (str_starts_with($name, '_site_transient_timeout_osh_')) {
                delete_site_transient(substr($name, strlen('_site_transient_timeout_')));
            } elseif (str_starts_with($name, '_site_transient_osh_')) {
                delete_site_transient(substr($name, strlen('_site_transient_')));
            }
        }
        foreach ($prefixes as $prefix) {
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($prefix) . '%'));
        }
    }

    /** Deactivation keeps all store data but removes orphaned plugin schedules/transients. */
    public static function deactivate(): void
    {
        self::unscheduleScheduledActions();
        self::clearPluginTransients();
    }

    public static function installBase(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix . 'osh_';
        $schema = "CREATE TABLE {$p}channels (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            channel_key varchar(64) NOT NULL,
            label varchar(190) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'inactive',
            settings longtext NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY channel_key (channel_key)
        ) $charset;
        CREATE TABLE {$p}audit (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            action varchar(64) NOT NULL,
            object_type varchar(64) NOT NULL,
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            details longtext NULL,
            PRIMARY KEY (id), KEY created_at (created_at), KEY action (action), KEY campaign_lookup (object_type, action, object_id)
        ) $charset;
        CREATE TABLE {$p}jobs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL,
            channel_key varchar(64) NOT NULL,
            action varchar(64) NOT NULL,
            payload longtext NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempts int(11) NOT NULL DEFAULT 0,
            error text NULL,
            external_id varchar(190) NOT NULL DEFAULT '',
            next_attempt_at datetime NULL,
            updated_at datetime NULL,
            correlation_id varchar(64) NOT NULL DEFAULT '',
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            dedupe_key varchar(191) NOT NULL DEFAULT '',
            active_dedupe_key varchar(191) NULL DEFAULT NULL,
            PRIMARY KEY (id), KEY status (status), KEY channel_key (channel_key), KEY correlation_id (correlation_id), KEY dedupe_key (dedupe_key), KEY created_at (created_at), UNIQUE KEY active_dedupe (active_dedupe_key)
        ) $charset;
        CREATE TABLE {$p}inventory (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            warehouse varchar(64) NOT NULL DEFAULT 'main',
            qty int(11) NOT NULL DEFAULT 0,
            reserved int(11) NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY product_variation_warehouse (product_id, variation_id, warehouse)
        ) $charset;
        CREATE TABLE {$p}channel_allocations (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            channel_key varchar(64) NOT NULL,
            allocated int(11) NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY product_variation_channel (product_id, variation_id, channel_key)
        ) $charset;
        CREATE TABLE {$p}channel_product_state (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            channel_key varchar(64) NOT NULL,
            remote_id varchar(190) NOT NULL DEFAULT '',
            state varchar(20) NOT NULL DEFAULT 'draft',
            fingerprint varchar(32) NOT NULL DEFAULT '',
            remote_kind varchar(20) NOT NULL DEFAULT '',
            error text NULL,
            last_confirmed_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY product_variation_channel (product_id, variation_id, channel_key), KEY channel_state (channel_key, state)
        ) $charset;
        CREATE TABLE {$p}campaigns (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(190) NOT NULL,
            description text NULL,
            start_at datetime NOT NULL,
            end_at datetime NOT NULL,
            type varchar(20) NOT NULL DEFAULT 'percent',
            amount decimal(18,2) NOT NULL DEFAULT 0,
            round_to int(11) NOT NULL DEFAULT 1000,
            channels varchar(190) NOT NULL DEFAULT 'woocommerce',
            category_id bigint(20) unsigned NOT NULL DEFAULT 0,
            show_label tinyint(1) NOT NULL DEFAULT 1,
            show_strikethrough tinyint(1) NOT NULL DEFAULT 1,
            status varchar(20) NOT NULL DEFAULT 'draft',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), KEY status (status)
        ) $charset;
        CREATE TABLE {$p}campaign_products (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            campaign_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id), UNIQUE KEY campaign_item (campaign_id, product_id, variation_id), KEY product_id (product_id)
        ) $charset;
        CREATE TABLE {$p}batches (
            id varchar(40) NOT NULL,
            type varchar(40) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            total int(11) NOT NULL DEFAULT 0,
            success int(11) NOT NULL DEFAULT 0,
            failed int(11) NOT NULL DEFAULT 0,
            message text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            correlation_id varchar(64) NOT NULL DEFAULT '',
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (id), KEY status (status), KEY correlation_id (correlation_id), KEY created_at (created_at)
        ) $charset;
        CREATE TABLE {$p}batch_items (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            batch_id varchar(40) NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            new_price decimal(18,2) NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'pending',
            error text NULL,
            attempts int(11) NOT NULL DEFAULT 0,
            next_attempt_at datetime NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY batch_item (batch_id, product_id, variation_id), KEY batch_status (batch_id, status)
        ) $charset;
        CREATE TABLE {$p}tasks (
            id varchar(40) NOT NULL,
            type varchar(40) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            cursor_pos bigint(20) unsigned NOT NULL DEFAULT 0,
            payload longtext NULL,
            total int(11) NOT NULL DEFAULT 0,
            processed int(11) NOT NULL DEFAULT 0,
            success int(11) NOT NULL DEFAULT 0,
            failed int(11) NOT NULL DEFAULT 0,
            attempts int(11) NOT NULL DEFAULT 0,
            next_attempt_at datetime NULL,
            error text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), KEY status (status), KEY type_status (type, status)
        ) $charset;
        CREATE TABLE {$p}notifications (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            rule_id bigint(20) unsigned NOT NULL DEFAULT 0,
            product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            channel_key varchar(64) NOT NULL DEFAULT '',
            recipient varchar(190) NOT NULL DEFAULT '',
            subject varchar(255) NOT NULL DEFAULT '',
            message text NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempts int(11) NOT NULL DEFAULT 0,
            next_attempt_at datetime NULL,
            error text NULL,
            active_dedupe_key varchar(191) NULL DEFAULT NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), KEY status (status), KEY rule_product (rule_id, product_id), UNIQUE KEY active_dedupe (active_dedupe_key)
        ) $charset;
        CREATE TABLE {$p}market_rates (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            indicator varchar(20) NOT NULL,
            rate decimal(18,4) NOT NULL DEFAULT 0,
            unit varchar(20) NOT NULL DEFAULT 'toman',
            source varchar(64) NOT NULL DEFAULT 'manual',
            fetched_at datetime NOT NULL,
            entered_by bigint(20) unsigned NOT NULL DEFAULT 0,
            note text NULL,
            PRIMARY KEY (id), KEY indicator (indicator), KEY fetched_at (fetched_at)
        ) $charset;
        CREATE TABLE {$p}product_market (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            indicator varchar(20) NOT NULL DEFAULT 'none',
            dependency_percent int(11) NOT NULL DEFAULT 100,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY product_id (product_id)
        ) $charset;
        CREATE TABLE {$p}price_history (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            batch_id varchar(48) NOT NULL,
            created_at datetime NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            channel_key varchar(64) NOT NULL DEFAULT 'woocommerce',
            rule_id bigint(20) unsigned NOT NULL DEFAULT 0,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            old_price decimal(18,2) NOT NULL DEFAULT 0,
            new_price decimal(18,2) NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'applied',
            PRIMARY KEY (id), KEY batch_id (batch_id), KEY product_id (product_id), KEY campaign_lookup (rule_id, batch_id, status), KEY created_at (created_at)
        ) $charset;
        CREATE TABLE {$p}reservations (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            warehouse varchar(64) NOT NULL DEFAULT 'main',
            qty int(11) NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'reserved',
            created_at datetime NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY order_product_variation_warehouse (order_id, product_id, variation_id, warehouse)
        ) $charset;
        CREATE TABLE {$p}price_rules (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            channel_key varchar(64) NOT NULL,
            category_id bigint(20) unsigned NOT NULL DEFAULT 0,
            product_id bigint(20) unsigned NOT NULL DEFAULT 0,
            priority int(11) NOT NULL DEFAULT 10,
            mode varchar(20) NOT NULL DEFAULT 'percent',
            amount decimal(18,2) NOT NULL DEFAULT 0,
            round_to int(11) NOT NULL DEFAULT 1000,
            active tinyint(1) NOT NULL DEFAULT 1,
            created_at datetime NOT NULL,
            PRIMARY KEY (id), KEY channel_key (channel_key)
        ) $charset;
        CREATE TABLE {$p}channel_prices (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            channel_key varchar(64) NOT NULL,
            price decimal(18,2) NOT NULL DEFAULT 0,
            rule_id bigint(20) unsigned NOT NULL DEFAULT 0,
            owner_type varchar(20) NOT NULL DEFAULT '',
            owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY product_variation_channel (product_id, variation_id, channel_key), KEY owner (owner_type, owner_id)
        ) $charset;
        CREATE TABLE {$p}rules (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            name varchar(190) NOT NULL,
            channel_key varchar(64) NOT NULL,
            category_id bigint(20) unsigned NOT NULL DEFAULT 0,
            operator varchar(10) NOT NULL DEFAULT 'lte',
            threshold int(11) NOT NULL DEFAULT 0,
            action varchar(32) NOT NULL DEFAULT 'notify',
            active tinyint(1) NOT NULL DEFAULT 1,
            last_run datetime NULL,
            last_actions int(11) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY (id)
        ) $charset;
        CREATE TABLE {$p}templates (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            slug varchar(64) NOT NULL,
            name varchar(190) NOT NULL,
            channel_key varchar(32) NOT NULL DEFAULT '',
            body longtext NULL,
            is_system tinyint(1) NOT NULL DEFAULT 0,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            options longtext NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY (id), UNIQUE KEY slug_channel (slug, channel_key), KEY active (is_active)
        ) $charset;";
        // dbDelta parses exactly one index per line.
        OSH_Upgrades::applySchema(str_replace([', UNIQUE KEY ', ', KEY '], [",\n UNIQUE KEY ", ",\n KEY "], $schema));
        OSH_Upgrades::verifyKeys();
        self::seedChannels();
        self::purgeRetiredChannelData();
        if (class_exists('OSH_Templates')) {
            OSH_Templates::ensureDefaults();
        }
    }

    private static function seedChannels(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'osh_channels';
        $now = current_time('mysql');
        foreach (['woocommerce' => __('ووکامرس (بومی)', 'omniseller-hub'), 'telegram' => __('تلگرام', 'omniseller-hub'), 'bale' => __('بله', 'omniseller-hub')] as $key => $label) {
            $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE channel_key = %s", $key));
            if ($exists) {
                continue;
            }
            if (!$wpdb->insert($table, ['channel_key' => $key, 'label' => $label, 'status' => $key === 'woocommerce' ? 'active' : 'inactive', 'created_at' => $now, 'updated_at' => $now], ['%s', '%s', '%s', '%s', '%s'])) {
                throw new RuntimeException('channels');
            }
        }
    }

    /**
     * Removes retired channel configuration and target-picker entries.
     * Historical price/allocation/state/audit rows are kept.
     */
    public static function purgeRetiredChannelData(): void
    {
        global $wpdb;
        $wpdb->delete(self::table('channels'), ['channel_key' => 'torob']);
        $wpdb->delete(self::table('price_rules'), ['channel_key' => 'torob']);
        $wpdb->delete(self::table('rules'), ['channel_key' => 'torob']);
        foreach ($wpdb->get_results('SELECT id, channels FROM ' . self::table('campaigns')) as $campaign) {
            $channels = array_values(array_filter(array_map('trim', explode(',', (string) $campaign->channels))));
            if (in_array('torob', $channels, true)) {
                $channels = array_values(array_diff($channels, ['torob']));
                $wpdb->update(
                    self::table('campaigns'),
                    ['channels' => $channels ? implode(',', $channels) : 'woocommerce', 'updated_at' => current_time('mysql')],
                    ['id' => (int) $campaign->id],
                    ['%s', '%s'],
                    ['%d']
                );
            }
        }
        foreach (['osh_torob_feed_enabled', 'osh_feed_key', 'osh_feed_last_build', 'osh_feed_last_pages', 'osh_feed_last_items'] as $option) {
            delete_option($option);
        }
        delete_transient('osh_torob_feed_last');
        foreach (['osh_tfc_', 'osh_tr_'] as $prefix) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                '_transient_' . $wpdb->esc_like($prefix) . '%',
                '_transient_timeout_' . $wpdb->esc_like($prefix) . '%'
            ));
        }
    }

    /* ---------- helpers ---------- */

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'osh_' . $name;
    }

    /** Reads a scalar request value with WordPress slashes removed; array-shaped input never leaks through. */
    private static function scalarInput(array $source, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $source) || !is_scalar($source[$key])) {
            return $default;
        }
        return (string) wp_unslash((string) $source[$key]);
    }

    private static function arrayInput(array $source, string $key): array
    {
        return array_key_exists($key, $source) && is_array($source[$key]) ? $source[$key] : [];
    }

    private static function hasInput(array $source, string $key): bool
    {
        return array_key_exists($key, $source) && is_scalar($source[$key]);
    }

    private static function getInput(string $key, string $default = ''): string
    {
        return self::scalarInput($_GET, $key, $default);
    }

    private static function postInput(string $key, string $default = ''): string
    {
        return self::scalarInput($_POST, $key, $default);
    }

    private static function getText(string $key, string $default = ''): string
    {
        return sanitize_text_field(self::getInput($key, $default));
    }

    private static function postText(string $key, string $default = ''): string
    {
        return sanitize_text_field(self::postInput($key, $default));
    }

    private static function getKey(string $key, string $default = ''): string
    {
        return sanitize_key(self::getInput($key, $default));
    }

    private static function postKey(string $key, string $default = ''): string
    {
        return sanitize_key(self::postInput($key, $default));
    }

    private static function getInt(string $key, int $default = 0): int
    {
        return (int) self::getInput($key, (string) $default);
    }

    private static function postInt(string $key, int $default = 0): int
    {
        return (int) self::postInput($key, (string) $default);
    }

    /** Rejects array-shaped numeric input instead of silently substituting a valid default. */
    private static function postFiniteNumber(string $key, float $default = 0.0): ?float
    {
        if (!array_key_exists($key, $_POST)) {
            return is_finite($default) ? $default : null;
        }
        return self::parseFiniteNumber(self::postInput($key));
    }

    private static function getAbsint(string $key, int $default = 0): int
    {
        return absint(self::getInput($key, (string) $default));
    }

    private static function postAbsint(string $key, int $default = 0): int
    {
        return absint(self::postInput($key, (string) $default));
    }

    private static function postArray(string $key): array
    {
        return self::arrayInput($_POST, $key);
    }

    private static function postHas(string $key): bool
    {
        return self::hasInput($_POST, $key);
    }

    private static function postBool(string $key): bool
    {
        return (bool) self::postInput($key);
    }

    private static function hasUpload(string $field): bool
    {
        $files = $_FILES;
        if (!isset($files[$field]) || !is_array($files[$field])) {
            return false;
        }
        $upload = wp_unslash($files[$field]);
        $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
        if (!is_scalar($error)) {
            return true;
        }
        return (int) $error !== UPLOAD_ERR_NO_FILE;
    }

    /** @return int[] */
    private static function postIdList(string $key): array
    {
        $ids = [];
        foreach (self::postArray($key) as $raw) {
            if (is_scalar($raw)) {
                $ids[] = (int) $raw;
            }
        }
        return $ids;
    }

    /** @return string[] */
    private static function postKeyList(string $key): array
    {
        $keys = [];
        foreach (self::postArray($key) as $raw) {
            if (is_scalar($raw)) {
                $keys[] = sanitize_key((string) $raw);
            }
        }
        return $keys;
    }

    public static function audit(string $action, string $objectType = '', int $objectId = 0, array $details = []): void
    {
        global $wpdb;
        $wpdb->insert(self::table('audit'), [
            'created_at' => current_time('mysql'),
            'user_id' => get_current_user_id(),
            'action' => $action,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'details' => wp_json_encode($details, JSON_UNESCAPED_UNICODE),
        ]);
    }

    private static function key(): string
    {
        $secret = defined('AUTH_KEY') ? (string) AUTH_KEY : '';
        if (strlen($secret) < 16) {
            return ''; // fail closed: never derive a key from a guessable constant
        }
        return hash('sha256', 'omniseller-hub|' . $secret, true);
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '') {
            return '';
        }
        if (!function_exists('sodium_crypto_secretbox') || self::key() === '') {
            return ''; // fail closed instead of storing a reversible secret
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'enc:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
    }

    public static function decrypt(string $stored): string
    {
        if (str_starts_with($stored, 'plain:') || !str_starts_with($stored, 'enc:') || !function_exists('sodium_crypto_secretbox_open') || self::key() === '') {
            return ''; // legacy plaintext tokens are rejected and must be re-entered
        }
        $raw = (string) base64_decode(substr($stored, 4));
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = sodium_crypto_secretbox_open($box, $nonce, self::key());
        return $plain === false ? '' : $plain;
    }

    public static function channelToken(string $key): string
    {
        $channel = self::channel($key);
        $settings = $channel ? json_decode((string) $channel->settings, true) : [];
        return self::decrypt((string) ($settings['token'] ?? ''));
    }

    public static function telegramToken(): string
    {
        return self::channelToken('telegram');
    }

    public static function channel(string $key): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('channels') . ' WHERE channel_key = %s', $key)) ?: null;
    }

    public static function updateChannel(string $key, array $settings, string $status): void
    {
        global $wpdb;
        $wpdb->update(
            self::table('channels'),
            ['settings' => wp_json_encode($settings, JSON_UNESCAPED_UNICODE), 'status' => $status, 'updated_at' => current_time('mysql')],
            ['channel_key' => $key],
            ['%s', '%s', '%s'],
            ['%s']
        );
    }

    public static function wooActive(): bool
    {
        return class_exists('WooCommerce');
    }

    public static function guard(string $nonce, string $action): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('دسترسی مجاز نیست.', 'omniseller-hub'), '', ['response' => 403]);
        }
        check_admin_referer($action, $nonce);
    }

    public static function redirect(string $page, string $notice = '', string $type = 'success', array $extra = []): void
    {
        $args = array_merge(['page' => $page, 'osh_notice' => rawurlencode($notice), 'osh_type' => $type], $extra);
        $url = add_query_arg($args, admin_url('admin.php'));
        wp_safe_redirect($url);
        exit;
    }

    public static function declareHpos(): void
    {
        if (class_exists('\Automattic\WooCommerce\Utilities\FeaturesUtil')) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', OSH_FILE, true);
        }
    }

    public static function saveGeneral(): void
    {
        self::guard('osh_nonce', 'osh_save_general');
        update_option('osh_delete_data_on_uninstall', self::postHas('delete_data') ? 'yes' : 'no', false);
        $locale = self::postKey('osh_locale');
        if (in_array($locale, ['fa_IR', 'en_US'], true)) {
            update_option('osh_locale', $locale, false);
        }
        self::audit('general_saved', 'settings', 0, ['delete_data_on_uninstall' => get_option('osh_delete_data_on_uninstall'), 'plugin_locale' => self::pluginLocale()]);
        self::redirect('osh-settings', __('تنظیمات عمومی ذخیره شد.', 'omniseller-hub'));
    }

    /** Persian label for a channel key shown anywhere in the admin UI. */
    public static function channelLabel(string $key): string
    {
        return [
            'telegram' => __('تلگرام', 'omniseller-hub'),
            'bale' => __('بله', 'omniseller-hub'),
            'woocommerce' => __('وب‌سایت', 'omniseller-hub'),
            'market' => __('قیمت بازار (حذف‌شده)', 'omniseller-hub'),
        ][$key] ?? $key;
    }

    /** Persian label for an internal activity/audit action. */
    public static function auditLabel(string $action): string
    {
        $labels = [
            'automation_schedule_saved' => __('ذخیره زمان‌بندی اتوماسیون', 'omniseller-hub'),
            'batch_action' => __('اقدام عملیات گروهی', 'omniseller-hub'),
            'batch_retry' => __('تلاش مجدد عملیات گروهی', 'omniseller-hub'),
            'campaign_blocked_retry' => __('تلاش مجدد کمپین مسدود', 'omniseller-hub'),
            'campaign_catchup_applied' => __('اعمال کمپین جامانده', 'omniseller-hub'),
            'campaign_catchup_ended' => __('پایان کمپین جامانده', 'omniseller-hub'),
            'campaign_catchup_expired' => __('انقضای کمپین جامانده', 'omniseller-hub'),
            'campaign_deleted' => __('حذف کمپین', 'omniseller-hub'),
            'campaign_end_ignored' => __('نادیده‌گرفتن پایان کمپین', 'omniseller-hub'),
            'campaign_ended_scheduled' => __('زمان‌بندی پایان کمپین', 'omniseller-hub'),
            'campaign_failed' => __('خطای کمپین', 'omniseller-hub'),
            'campaign_saved' => __('ذخیره کمپین', 'omniseller-hub'),
            'campaign_start_ignored' => __('نادیده‌گرفتن شروع کمپین', 'omniseller-hub'),
            'campaign_started_scheduled' => __('شروع کمپین زمان‌بندی‌شده', 'omniseller-hub'),
            'channel_prices_undone' => __('بازگردانی قیمت کانال', 'omniseller-hub'),
            'channel_rule_deleted' => __('حذف قاعده قیمت کانال', 'omniseller-hub'),
            'channel_rule_saved' => __('ذخیره قاعده قیمت کانال', 'omniseller-hub'),
            'channel_rules_applied' => __('اعمال قواعد قیمت کانال', 'omniseller-hub'),
            'general_saved' => __('ذخیره تنظیمات عمومی', 'omniseller-hub'),
            'history_batch_undone' => __('بازگردانی دسته قیمت', 'omniseller-hub'),
            'inventory_adjusted' => __('تعدیل موجودی', 'omniseller-hub'),
            'inventory_synced' => __('همگام‌سازی موجودی', 'omniseller-hub'),
            'job_processed' => __('پردازش ارسال', 'omniseller-hub'),
            'job_reconciled' => __('تطبیق ارسال', 'omniseller-hub'),
            'job_retried' => __('تلاش مجدد ارسال', 'omniseller-hub'),
            'manual_order_created' => __('ثبت سفارش دستی', 'omniseller-hub'),
            'order_reconciled' => __('هم‌ترازی موجودی سفارش', 'omniseller-hub'),
            'order_refunded' => __('بازپرداخت سفارش', 'omniseller-hub'),
            'order_released' => __('آزادسازی رزرو سفارش', 'omniseller-hub'),
            'order_settled' => __('تسویه موجودی سفارش', 'omniseller-hub'),
            'order_status_changed' => __('تغییر وضعیت سفارش', 'omniseller-hub'),
            'order_stock_restored' => __('بازگردانی موجودی سفارش', 'omniseller-hub'),
            'price_history_exported' => __('خروجی تاریخچه قیمت', 'omniseller-hub'),
            'pricing_applied' => __('اعمال قیمت گروهی', 'omniseller-hub'),
            'pricing_undone' => __('بازگردانی قیمت گروهی', 'omniseller-hub'),
            'rule_deleted' => __('حذف قاعده خودکار', 'omniseller-hub'),
            'rule_saved' => __('ذخیره قاعده خودکار', 'omniseller-hub'),
            'rule_toggled' => __('فعال یا غیرفعال کردن قاعده', 'omniseller-hub'),
            'sync_jobs_retried' => __('تلاش مجدد ارسال‌های ناموفق', 'omniseller-hub'),
            'sync_recovered' => __('بازیابی عملیات متوقف', 'omniseller-hub'),
            'sync_repaired' => __('اصلاح مغایرت داده', 'omniseller-hub'),
            'template_default_set' => __('تعیین قالب پیش‌فرض', 'omniseller-hub'),
            'template_deleted' => __('حذف قالب', 'omniseller-hub'),
            'template_duplicated' => __('کپی قالب', 'omniseller-hub'),
            'template_saved' => __('ذخیره قالب', 'omniseller-hub'),
            'template_settings_saved' => __('ذخیره متن دعوت به خرید', 'omniseller-hub'),
            'templates_restored' => __('بازیابی قالب‌های پیش‌فرض', 'omniseller-hub'),
            'allocation_removed' => __('حذف سهم کانال', 'omniseller-hub'),
            'allocation_set' => __('ثبت سهم کانال', 'omniseller-hub'),
            'automation_blocked' => __('مسدودسازی خودکار', 'omniseller-hub'),
            'automation_notify' => __('اعلان ایمیل خودکار', 'omniseller-hub'),
            'automation_run' => __('اجرای قواعد خودکار', 'omniseller-hub'),
            'automation_unblocked' => __('رفع مسدودی خودکار', 'omniseller-hub'),
            'campaign_applied' => __('اعمال کمپین', 'omniseller-hub'),
            'campaign_ended' => __('پایان کمپین', 'omniseller-hub'),
            'stock_sync_failed' => __('خطای همگام‌سازی موجودی', 'omniseller-hub'),
        ];
        return $labels[$action] ?? __('فعالیت سیستم', 'omniseller-hub');
    }

    /** Persian label for a job status value. */
    public static function jobStatusLabel(string $status): string
    {
        return [
            'pending' => __('در صف', 'omniseller-hub'),
            'running' => __('در حال ارسال', 'omniseller-hub'),
            'done' => __('موفق', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
            'unknown' => __('نامشخص', 'omniseller-hub'),
            'cancelled' => __('لغوشده', 'omniseller-hub'),
        ][$status] ?? $status;
    }

    /** Persian label for a batch status value. */
    public static function batchStatusLabel(string $status): string
    {
        return [
            'pending' => __('در صف', 'omniseller-hub'),
            'running' => __('در حال اجرا', 'omniseller-hub'),
            'paused' => __('متوقف', 'omniseller-hub'),
            'done' => __('کامل', 'omniseller-hub'),
            'cancelled' => __('لغوشده', 'omniseller-hub'),
            'failed' => __('ناموفق', 'omniseller-hub'),
        ][$status] ?? $status;
    }

    /** Persian label for a queued channel job action. */
    public static function jobActionLabel(string $action): string
    {
        return [
            'publish_product' => __('انتشار محصول', 'omniseller-hub'),
            'unpublish_product' => __('برداشتن پیام', 'omniseller-hub'),
            'sync_product' => __('به‌روزرسانی محصول', 'omniseller-hub'),
            'sync_price' => __('ارسال قیمت', 'omniseller-hub'),
            'push_price' => __('ارسال قیمت', 'omniseller-hub'),
            'sync_stock' => __('ارسال موجودی', 'omniseller-hub'),
            'push_stock' => __('ارسال موجودی', 'omniseller-hub'),
            'sync_inventory' => __('همگام‌سازی موجودی', 'omniseller-hub'),
            'noop' => __('آزمایشی', 'omniseller-hub'),
        ][$action] ?? $action;
    }

    /** Persian label for an internal batch type. */
    public static function batchTypeLabel(string $type): string
    {
        return ['price' => __('قیمت گروهی', 'omniseller-hub'), 'inventory' => __('موجودی گروهی', 'omniseller-hub')][$type] ?? __('عملیات گروهی', 'omniseller-hub');
    }

    /** Six top-level sections; each can contain tabs for related tools. */
    private static function navGroups(): array
    {
        return [
            'omniseller-hub' => ['label' => __('خانه', 'omniseller-hub'), 'icon' => 'dashicons-dashboard', 'pages' => ['omniseller-hub' => __('خانه', 'omniseller-hub')]],
            'osh-pricing' => ['label' => __('محصولات', 'omniseller-hub'), 'icon' => 'dashicons-tag', 'pages' => ['osh-pricing' => __('محصولات و قیمت', 'omniseller-hub'), 'osh-campaigns' => __('تخفیف‌ها', 'omniseller-hub'), 'osh-inventory' => __('موجودی', 'omniseller-hub')]],
            'osh-orders' => ['label' => __('سفارش‌ها', 'omniseller-hub'), 'icon' => 'dashicons-list-view', 'pages' => ['osh-orders' => __('سفارش‌ها', 'omniseller-hub')]],
            'osh-channels' => ['label' => __('کانال‌ها', 'omniseller-hub'), 'icon' => 'dashicons-share', 'pages' => ['osh-channels' => __('اتصال و انتشار', 'omniseller-hub'), 'osh-templates' => __('قالب پیام‌ها', 'omniseller-hub')]],
            'osh-reports' => ['label' => __('گزارش‌ها', 'omniseller-hub'), 'icon' => 'dashicons-chart-area', 'pages' => ['osh-reports' => __('فروش و منبع', 'omniseller-hub'), 'osh-history' => __('تاریخچه قیمت', 'omniseller-hub')]],
            'osh-settings' => ['label' => __('تنظیمات', 'omniseller-hub'), 'icon' => 'dashicons-admin-generic', 'pages' => ['osh-settings' => __('عمومی', 'omniseller-hub'), 'osh-automation' => __('اتوماسیون', 'omniseller-hub'), 'osh-sync' => __('بررسی و تعمیر', 'omniseller-hub')]],
        ];
    }

    /* ---------- admin shell ---------- */

    public static function adminBodyClass($classes)
    {
        $page = self::getKey('page');
        if ($page === 'omniseller-hub' || str_starts_with($page, 'osh-')) {
            $classes = trim((string) $classes . ' osh-admin-page');
        }
        return $classes;
    }

    public static function menuParent($parentFile)
    {
        $page = self::getKey('page');
        foreach (self::navGroups() as $group) {
            if (isset($group['pages'][$page])) {
                return 'omniseller-hub';
            }
        }
        return $parentFile;
    }

    public static function menuSubmenu($submenuFile)
    {
        $page = self::getKey('page');
        foreach (self::navGroups() as $group) {
            if (isset($group['pages'][$page])) {
                return (string) array_key_first($group['pages']);
            }
        }
        return $submenuFile;
    }

    public static function menu(): void
    {
        add_menu_page('OmniSeller Hub', 'OmniSeller Hub', self::CAP, 'omniseller-hub', [self::class, 'pageDashboard'], 'dashicons-networking', 56);
        add_submenu_page('omniseller-hub', __('خانه', 'omniseller-hub'), __('خانه', 'omniseller-hub'), self::CAP, 'omniseller-hub', [self::class, 'pageDashboard']);
        add_submenu_page('omniseller-hub', __('محصولات', 'omniseller-hub'), __('محصولات', 'omniseller-hub'), self::CAP, 'osh-pricing', [self::class, 'pagePricing']);
        add_submenu_page('omniseller-hub', __('سفارش‌ها', 'omniseller-hub'), __('سفارش‌ها', 'omniseller-hub'), self::CAP, 'osh-orders', [self::class, 'pageOrders']);
        add_submenu_page('omniseller-hub', __('کانال‌ها', 'omniseller-hub'), __('کانال‌ها', 'omniseller-hub'), self::CAP, 'osh-channels', [self::class, 'pageChannels']);
        add_submenu_page('omniseller-hub', __('گزارش‌ها', 'omniseller-hub'), __('گزارش‌ها', 'omniseller-hub'), self::CAP, 'osh-reports', [self::class, 'pageReports']);
        add_submenu_page('omniseller-hub', __('تنظیمات', 'omniseller-hub'), __('تنظیمات', 'omniseller-hub'), self::CAP, 'osh-settings', [self::class, 'pageSettings']);
        $hidden = [
            'osh-inventory' => [self::class, 'pageInventory'],
            'osh-campaigns' => [self::class, 'pageCampaigns'],
            'osh-templates' => [self::class, 'pageTemplates'],
            'osh-history' => [self::class, 'pageHistory'],
            'osh-automation' => [self::class, 'pageAutomation'],
            'osh-sync' => [self::class, 'pageSync'],
            'osh-guide' => [self::class, 'pageGuide'],
        ];
        foreach ($hidden as $slug => $callback) {
            add_submenu_page('', $slug, $slug, self::CAP, $slug, $callback);
            remove_submenu_page('', $slug);
        }
    }

    public static function assets(string $hook): void
    {
        if (!str_contains($hook, 'omniseller-hub') && !str_contains($hook, 'osh-')) {
            return;
        }
        wp_enqueue_style('osh-admin', OSH_URL . 'assets/admin.css', [], OSH_VERSION);
        wp_enqueue_style('dashicons');
        wp_enqueue_script('osh-admin-js', OSH_URL . 'assets/admin.js', [], OSH_VERSION, true);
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
        ]);
    }

    public static function wooNotice(): void
    {
        if (self::wooActive() || !current_user_can(self::CAP)) {
            return;
        }
        echo wp_kses_post(__('<div class="notice notice-error"><p><strong>OmniSeller Hub:</strong> ووکامرس فعال نیست. مدیریت محصول، قیمت، موجودی و سفارش نیازمند نصب و فعال‌سازی WooCommerce است.</p></div>', 'omniseller-hub'));
    }

    public static function notice(): void
    {
        $rawNotice = self::getInput('osh_notice');
        if ($rawNotice === '') {
            return;
        }
        $type = self::getInput('osh_type', 'success') === 'error' ? 'error' : 'success';
        $notice = sanitize_text_field(rawurldecode($rawNotice));
        $role = $type === 'error' ? 'alert' : 'status';
        $live = $type === 'error' ? 'assertive' : 'polite';
        printf('<div class="osh-notice %s" role="%s" aria-live="%s">%s</div>', esc_attr($type), esc_attr($role), esc_attr($live), esc_html($notice));
    }

    public static function shell(string $title, string $subtitle, callable $render): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('دسترسی مجاز نیست.', 'omniseller-hub'), 403);
        }
        $groups = self::navGroups();
        $current = self::getKey('page', 'omniseller-hub');
        $groupKey = '';
        foreach ($groups as $key => $group) {
            if (isset($group['pages'][$current])) {
                $groupKey = $key;
                break;
            }
        }
        echo '<a class="osh-skip-link" href="#osh-main-content">' . esc_html__('پرش به محتوای اصلی', 'omniseller-hub') . '</a>';
        $pluginLocale = self::pluginLocale();
        echo '<div class="wrap osh-wrap osh-app" dir="' . (self::isPluginRtl() ? 'rtl' : 'ltr') . '" lang="' . esc_attr(str_replace('_', '-', $pluginLocale)) . '">';
        echo '<main id="osh-main-content" class="osh-main" tabindex="-1">';
        echo '<div class="osh-page-head">';
        echo '<div class="osh-page-title"><span class="osh-logo-mark" aria-hidden="true"><span class="dashicons dashicons-store"></span></span><div><h1>' . esc_html($title) . '</h1><p class="osh-sub">' . esc_html($subtitle) . '</p></div></div>';
        echo '<div class="osh-page-tools"><span class="osh-collapse-tools" data-osh-collapse-tools hidden><button type="button" class="button button-small" data-osh-collapse-all>' . esc_html__('جمع‌کردن همه', 'omniseller-hub') . '</button><button type="button" class="button button-small" data-osh-expand-all>' . esc_html__('بازکردن همه', 'omniseller-hub') . '</button></span><button type="button" class="button button-small" data-osh-theme-toggle aria-pressed="false" aria-label="' . esc_attr__('تغییر حالت روشن و تیره', 'omniseller-hub') . '">' . esc_html__('حالت تیره', 'omniseller-hub') . '</button><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=osh-guide')) . '">' . esc_html__('راهنما', 'omniseller-hub') . '</a><span class="osh-pill muted">' . esc_html__('نسخه ', 'omniseller-hub') . esc_html(OSH_VERSION) . '</span></div>';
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

    /* ---------- pages ---------- */

    public static function pageDashboard(): void
    {
        self::shell(__('خانه', 'omniseller-hub'), __('خلاصه وضعیت فروشگاه و قدم‌های بعدی', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!self::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><h2>ووکامرس فعال نیست</h2><p class="osh-help">برای استفاده از افزونه، ابتدا ووکامرس را نصب و فعال کنید.</p></div>', 'omniseller-hub'));
                return;
            }
            $published = (int) wp_count_posts('product')->publish;
            $channels = $wpdb->get_results('SELECT * FROM ' . self::table('channels') . ' ORDER BY id');
            $channelStatus = [];
            $activeChannels = 0;
            foreach ($channels as $channelRow) {
                $connector = OSH_Connector_Registry::get($channelRow->channel_key);
                $status = $connector ? $connector->status() : ['verified' => false, 'detail' => ''];
                $channelStatus[$channelRow->channel_key] = $status;
                $activeChannels += !empty($status['verified']) ? 1 : 0;
            }
            $pendingJobs = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('jobs') . " WHERE status IN ('pending','running')");
            $failedJobs = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('jobs') . " WHERE status IN ('failed','unknown')");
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
            $invMismatch = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('inventory') . " i LEFT JOIN {$wpdb->postmeta} m ON m.post_id = IF(i.variation_id > 0, i.variation_id, i.product_id) AND m.meta_key = '_stock' WHERE i.warehouse = 'main' AND m.meta_value IS NOT NULL AND i.qty <> CAST(m.meta_value AS SIGNED)");
            $blockedCampaigns = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('campaigns') . " WHERE status = 'blocked'");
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
            $templateCount = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('templates') . ' WHERE is_active = 1');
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
            $woo = self::wooActive();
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
                        <li><?php echo esc_html(self::channelLabel($key)); ?>: <strong><?php echo esc_html(!empty($status['verified']) ? esc_html__('آماده', 'omniseller-hub') : (!empty($status['detail']) ? $status['detail'] : esc_html__('تنظیم نشده', 'omniseller-hub'))); ?></strong></li>
                    <?php endforeach; ?>
                </ul>
                <div class="osh-quick">
                    <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-automation')); ?>"><span class="dashicons dashicons-controls-repeat" aria-hidden="true"></span><?php echo esc_html__('اتوماسیون', 'omniseller-hub'); ?></a>
                    <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-sync')); ?>"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php echo esc_html__('بررسی و تعمیر', 'omniseller-hub'); ?></a>
                    <a class="osh-quick-item" href="<?php echo esc_url(admin_url('admin.php?page=osh-guide')); ?>"><span class="dashicons dashicons-editor-help" aria-hidden="true"></span><?php echo esc_html__('راهنما', 'omniseller-hub'); ?></a>
                </div>
            </section>
            <section class="osh-panel">
                <h2><?php echo esc_html__('حذف داده هنگام حذف افزونه', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('غیرفعال‌سازی افزونه داده‌های فروشگاه را حذف نمی‌کند. حذف کامل جدول‌ها و تنظیمات فقط هنگام حذف افزونه و تنها اگر گزینه زیر را صریحاً فعال کنید انجام می‌شود. پیش از فعال‌کردن این گزینه از پایگاه داده پشتیبان کامل بگیرید.', 'omniseller-hub'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php wp_nonce_field('osh_save_general', 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_save_general">
                    <label for="osh_locale"><?php echo esc_html__('زبان رابط افزونه', 'omniseller-hub'); ?></label>
                    <select name="osh_locale" id="osh_locale">
                        <option value="fa_IR" <?php selected(self::pluginLocale(), 'fa_IR'); ?>><?php echo esc_html__('فارسی', 'omniseller-hub'); ?></option>
                        <option value="en_US" <?php selected(self::pluginLocale(), 'en_US'); ?>>English</option>
                    </select>
                    <p class="osh-help"><?php echo esc_html__('زبان رابط افزونه مستقل از زبان پیش‌فرض سایت است و فقط بر متن‌های خود افزونه اثر می‌گذارد.', 'omniseller-hub'); ?></p>
                    <label class="osh-check"><input type="checkbox" name="delete_data" value="1" <?php checked(get_option('osh_delete_data_on_uninstall', 'no'), 'yes'); ?>> <?php echo esc_html__('حذف کامل داده‌های افزونه هنگام حذف افزونه (غیرقابل بازگشت)', 'omniseller-hub'); ?></label>
                    <div class="osh-inline">
                        <button class="button button-primary"><?php echo esc_html__('ذخیره تنظیمات عمومی', 'omniseller-hub'); ?></button>
                    </div>
                </form>
            </section>
            <?php
        });
    }

    public static function pagePricing(): void
    {
        self::shell(__('محصولات و قیمت', 'omniseller-hub'), __('قیمت‌گذاری گروهی با پیش‌نمایش و تاریخچه', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!self::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            if (self::getInput('product_id') !== '' && self::getInput('product_id') !== '0') {
                wp_enqueue_media();
            }
            $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
            $preview = get_transient('osh_price_preview_' . get_current_user_id());
            ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('قیمت‌گذاری گروهی', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('دسته‌بندی را انتخاب کن یا از جدول پایین چند محصول را تیک بزن. هیچ قیمتی تا گرفتن پیش‌نمایش و تأیید نهایی تغییر نمی‌کند.', 'omniseller-hub'); ?></p>
                <form id="osh-bulk-price" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php wp_nonce_field('osh_apply_pricing', 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_apply_pricing">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('دسته‌بندی', 'omniseller-hub'); ?><select name="category"><option value="0"><?php echo esc_html__('همه محصولات', 'omniseller-hub'); ?></option><?php foreach ($categories as $cat) : ?><option value="<?php echo esc_attr($cat->term_id); ?>"><?php echo esc_html($cat->name); ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('نوع تغییر', 'omniseller-hub'); ?><select name="mode"><option value="percent"><?php echo esc_html__('درصدی (+/-)', 'omniseller-hub'); ?></option><option value="fixed"><?php echo esc_html__('مبلغ ثابت (+/-)', 'omniseller-hub'); ?></option><option value="set"><?php echo esc_html__('تعیین مستقیم قیمت', 'omniseller-hub'); ?></option></select></label>
                        <label><?php echo esc_html__('مقدار', 'omniseller-hub'); ?><input type="number" name="amount" step="0.01" value="10" required></label>
                        <label><?php echo esc_html__('گردکردن به', 'omniseller-hub'); ?><input type="number" name="round" step="1" min="1" value="1000"></label>
                    </div>
                    <div class="osh-inline">
                        <button class="button button-secondary" name="phase" value="preview"><?php echo esc_html__('پیش‌نمایش', 'omniseller-hub'); ?></button>
                        <button class="button button-primary" name="phase" value="apply" data-osh-confirm="<?php echo esc_attr__('تغییر قیمت‌ها اعمال شود؟', 'omniseller-hub'); ?>"><?php echo esc_html__('اعمال تغییرات', 'omniseller-hub'); ?></button>
                        <span id="osh-selection-count" class="osh-help"></span>
                        <button type="button" class="button" data-osh-clear-selection><?php echo esc_html__('پاک کردن انتخاب', 'omniseller-hub'); ?></button>
                    </div>
                    <p class="osh-help"><?php echo esc_html__('اگر محصولی را تیک بزنی، فقط همان محصولات تغییر می‌کنند و انتخاب دسته نادیده گرفته می‌شود.', 'omniseller-hub'); ?></p>
                </form>
            </section>
            <?php if ($preview) : ?>
                <?php $previewParams = $preview['params'] ?? null; $previewRows = $preview['rows'] ?? $preview; ?>
                <section class="osh-panel"><h2><?php echo esc_html__('پیش‌نمایش (', 'omniseller-hub'); ?><?php echo esc_html(count($previewRows)); ?> <?php echo esc_html__('محصول)', 'omniseller-hub'); ?></h2>
                <?php if ($previewParams) : ?>
                    <p class="osh-help"><?php echo esc_html__('این پیش‌نمایش با این تنظیمات ساخته شده:', 'omniseller-hub'); ?> <strong><?php echo esc_html(($previewParams['mode'] === 'percent' ? esc_html__('درصدی', 'omniseller-hub') : esc_html__('مبلغ ثابت', 'omniseller-hub')) . ' ' . $previewParams['amount'] . esc_html__(' · گردکردن ', 'omniseller-hub') . $previewParams['round'] . ' · ' . $previewParams['at']); ?></strong><?php echo esc_html__('. اگر مقدار فرم را تغییر دادی، دوباره پیش‌نمایش بگیر.', 'omniseller-hub'); ?></p>
                <?php endif; ?>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت فعلی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت جدید', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php foreach (array_slice($previewRows, 0, 25) as $row) : ?><tr><td><?php echo esc_html($row['name']); ?></td><td><?php echo wp_kses_post(wc_price($row['old'])); ?></td><td><?php echo wp_kses_post(wc_price($row['new'])); ?></td></tr><?php endforeach; ?>
                </tbody></table></section>
            <?php endif; ?>
            <?php if (get_option('osh_last_batch_id')) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                    <?php wp_nonce_field('osh_undo_pricing', 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_undo_pricing">
                    <button class="button"><?php echo esc_html__('↩ بازگردانی آخرین تغییر قیمت', 'omniseller-hub'); ?></button>
                </form>
            <?php endif; ?>

            <?php
            $workspaceId = self::getInt('product_id', 0);
            if ($workspaceId) :
                $workspaceProduct = wc_get_product($workspaceId);
                if (!$workspaceProduct) : ?>
                    <section class="osh-panel"><div class="osh-empty"><strong><?php echo esc_html__('محصول پیدا نشد.', 'omniseller-hub'); ?></strong></div></section>
                <?php else :
                    $workspaceVariations = $workspaceProduct->is_type('variable') ? array_map('intval', $workspaceProduct->get_children()) : [];
                    $workspacePrices = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table('channel_prices') . ' WHERE product_id = %d ORDER BY channel_key, variation_id', $workspaceId));
                    $workspaceStates = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table('channel_product_state') . ' WHERE product_id = %d ORDER BY channel_key', $workspaceId));
                    $workspaceOps = OSH_Operations::forProduct($workspaceId, 8);
                    $workspacePrefixes = array_merge([$workspaceId . ':0'], array_map(static fn ($vid) => $workspaceId . ':' . (int) $vid, $workspaceVariations));
                    $workspaceCampaigns = [];
                    foreach ($wpdb->get_results("SELECT * FROM " . self::table('campaigns') . " WHERE status = 'running'") as $runningCampaign) {
                        if (array_intersect(array_keys(OSH_Campaigns::targetKeys($runningCampaign)), $workspacePrefixes)) {
                            $workspaceCampaigns[] = $runningCampaign;
                        }
                    }
                    $workspaceStateLabels = ['draft' => __('پیش‌نویس', 'omniseller-hub'), 'queued' => __('در صف', 'omniseller-hub'), 'published' => __('منتشرشده', 'omniseller-hub'), 'unpublished' => __('برداشته‌شده', 'omniseller-hub'), 'blocked' => __('مسدود (قاعده خودکار)', 'omniseller-hub'), 'failed' => __('ناموفق', 'omniseller-hub'), 'unknown' => __('نامشخص', 'omniseller-hub')];
                    $workspaceOpsRows = [];
                    foreach ($workspaceOps['jobs'] as $jobRow) {
                        $workspaceOpsRows[] = ['kind' => __('ارسال', 'omniseller-hub'), 'ref' => 'J#' . $jobRow->id, 'status' => OSH_Operations::normalizeJob((string) $jobRow->status), 'attempts' => (int) $jobRow->attempts, 'at' => $jobRow->updated_at ?: $jobRow->created_at, 'error' => (string) $jobRow->error];
                    }
                    foreach ($workspaceOps['batches'] as $batchRow) {
                        $workspaceOpsRows[] = ['kind' => __('گروهی', 'omniseller-hub'), 'ref' => 'B#' . $batchRow->id, 'status' => OSH_Operations::normalizeBatch($batchRow), 'attempts' => 0, 'at' => $batchRow->updated_at, 'error' => (string) $batchRow->message];
                    }
                    array_multisort(array_column($workspaceOpsRows, 'at'), SORT_DESC, SORT_STRING, $workspaceOpsRows);
                    ?>
                    <section class="osh-panel">
                        <div class="osh-page-head">
                            <div><h2><?php echo esc_html__('جزئیات محصول:', 'omniseller-hub'); ?> <?php echo esc_html($workspaceProduct->get_name()); ?></h2><p class="osh-sub">#<?php echo esc_html($workspaceId); ?><?php echo $workspaceProduct->get_sku() ? ' · ' . esc_html($workspaceProduct->get_sku()) : ''; ?></p></div>
                            <div class="osh-inline"><a class="button" href="<?php echo esc_url(get_edit_post_link($workspaceId)); ?>"><?php echo esc_html__('ویرایش در ووکامرس', 'omniseller-hub'); ?></a><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=osh-pricing')); ?>"><?php echo esc_html__('بستن', 'omniseller-hub'); ?></a></div>
                        </div>
                        <div class="osh-grid two">
                            <div>
                                <h3><?php echo esc_html__('قیمت پایه و موجودی', 'omniseller-hub'); ?></h3>
                                <ul class="osh-list">
                                    <li><?php echo esc_html__('قیمت عادی:', 'omniseller-hub'); ?> <strong><?php echo wp_kses_post(wc_price((float) $workspaceProduct->get_regular_price())); ?></strong></li>
                                    <li><?php echo esc_html__('قیمت حراج:', 'omniseller-hub'); ?> <strong><?php echo $workspaceProduct->get_sale_price() !== '' ? wp_kses_post(wc_price((float) $workspaceProduct->get_sale_price())) : '—'; ?></strong></li>
                                    <li><?php echo esc_html__('موجودی:', 'omniseller-hub'); ?> <strong><?php echo esc_html($workspaceProduct->managing_stock() ? ($workspaceProduct->get_stock_quantity() ?? '—') : $workspaceProduct->get_stock_status()); ?></strong></li>
                                    <li><?php echo esc_html__('وضعیت:', 'omniseller-hub'); ?> <strong><?php echo esc_html($workspaceProduct->get_status()); ?></strong></li>
                                </ul>
                                <h3><?php echo esc_html__('کمپین فعال', 'omniseller-hub'); ?></h3>
                                <div class="osh-inline"><?php if (!$workspaceCampaigns) : ?><span class="muted"><?php echo esc_html__('کمپین فعالی این محصول را پوشش نمی‌دهد.', 'omniseller-hub'); ?></span><?php endif; ?><?php foreach ($workspaceCampaigns as $workspaceCampaign) : ?><span class="osh-pill ok"><?php echo esc_html($workspaceCampaign->name); ?></span><?php endforeach; ?></div>
                            </div>
                            <div>
                                <h3><?php echo esc_html__('وضعیت انتشار کانال', 'omniseller-hub'); ?></h3>
                                <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شناسه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین تأیید', 'omniseller-hub'); ?></th></tr></thead><tbody>
                                <?php if (!$workspaceStates) : ?><tr class="osh-empty-row"><td colspan="4"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز در کانالی منتشر نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                                <?php foreach ($workspaceStates as $workspaceState) : ?><tr><td><?php echo esc_html(self::channelLabel((string) $workspaceState->channel_key)); ?></td><td><span class="osh-pill <?php echo $workspaceState->state === 'published' ? 'ok' : ($workspaceState->state === 'failed' ? 'danger' : 'muted'); ?>"><?php echo esc_html($workspaceStateLabels[$workspaceState->state] ?? $workspaceState->state); ?></span></td><td><?php echo esc_html($workspaceState->remote_id ?: '—'); ?></td><td><?php echo esc_html($workspaceState->last_confirmed_at ? OSH_Utils::jdate($workspaceState->last_confirmed_at) : '—'); ?></td></tr><?php endforeach; ?>
                                </tbody></table>
                            </div>
                        </div>
                        <?php self::productMediaPanel($workspaceProduct); ?>
                        <h3><?php echo esc_html__('قیمت کانال‌ها', 'omniseller-hub'); ?></h3>
                        <?php $workspaceOwnerLabels = ['campaign' => __('کمپین', 'omniseller-hub'), 'rule' => __('قاعده', 'omniseller-hub'), 'manual' => __('دستی', 'omniseller-hub')]; ?>
                        <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مالکیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین به‌روزرسانی', 'omniseller-hub'); ?></th></tr></thead><tbody>
                        <?php if (!$workspacePrices) : ?><tr class="osh-empty-row"><td colspan="5"><div class="osh-empty is-compact"><?php echo esc_html__('قیمت کانالی ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                        <?php foreach ($workspacePrices as $workspacePrice) : $workspaceOwnerRef = in_array($workspacePrice->owner_type, ['campaign', 'rule'], true) ? (int) ($workspacePrice->owner_id ?: $workspacePrice->rule_id) : 0; ?><tr><td><?php echo esc_html(self::channelLabel((string) $workspacePrice->channel_key)); ?></td><td><?php echo esc_html($workspacePrice->variation_id ?: '—'); ?></td><td><?php echo wp_kses_post(wc_price((float) $workspacePrice->price)); ?></td><td><?php echo esc_html(($workspaceOwnerLabels[$workspacePrice->owner_type] ?? ($workspacePrice->owner_type ?: esc_html__('نامشخص', 'omniseller-hub'))) . ($workspaceOwnerRef ? ' #' . $workspaceOwnerRef : '')); ?></td><td><?php echo esc_html(OSH_Utils::jdate($workspacePrice->updated_at)); ?></td></tr><?php endforeach; ?>
                        </tbody></table>
                        <h3><?php echo esc_html__('عملیات این محصول', 'omniseller-hub'); ?></h3>
                        <table class="osh-table"><thead><tr><th><?php echo esc_html__('نوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شناسه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تلاش', 'omniseller-hub'); ?></th><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('خطا', 'omniseller-hub'); ?></th></tr></thead><tbody>
                        <?php if (!$workspaceOpsRows) : ?><tr class="osh-empty-row"><td colspan="6"><div class="osh-empty is-compact"><?php echo esc_html__('عملیاتی برای این محصول ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                        <?php foreach ($workspaceOpsRows as $workspaceOp) : ?><tr><td><?php echo esc_html($workspaceOp['kind']); ?></td><td><?php echo esc_html($workspaceOp['ref']); ?></td><td><?php $opLabels = OSH_Operations::statuses(); echo esc_html($opLabels[$workspaceOp['status']] ?? $workspaceOp['status']); ?></td><td><?php echo esc_html($workspaceOp['attempts']); ?></td><td><?php echo esc_html(OSH_Utils::jdate($workspaceOp['at'])); ?></td><td><?php echo esc_html(mb_substr($workspaceOp['error'], 0, 80)); ?></td></tr><?php endforeach; ?>
                        </tbody></table>
                    </section>
                <?php endif;
            endif;
            ?>

            <?php
            $catalogQ = self::getText('catalog_q');
            $catalogCat = self::getInt('catalog_cat', 0);
            $catalogStock = self::getKey('catalog_stock');
            $catalogType = self::getKey('catalog_type');
            $catalogPage = max(1, self::getInt('catalog_page', 1));
            $catalogArgs = ['limit' => 20, 'page' => $catalogPage, 'return' => 'objects', 'status' => 'publish', 'paginate' => true, 'orderby' => 'ID', 'order' => 'DESC'];
            if ($catalogQ !== '') {
                $catalogArgs['s'] = $catalogQ;
                $skuMatches = wc_get_products(['limit' => 10, 'return' => 'ids', 'sku' => $catalogQ]);
                // Partial SKU search is a bounded meta lookup, not a full catalog load.
                $skuLike = $wpdb->get_col($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_sku' AND meta_value LIKE %s LIMIT 100", '%' . $wpdb->esc_like($catalogQ) . '%'));
                $skuMatches = array_values(array_unique(array_merge(array_map('intval', $skuMatches), array_map('intval', $skuLike))));
                if ($skuMatches) {
                    unset($catalogArgs['s']);
                    $catalogArgs['include'] = $skuMatches;
                }
            }
            if ($catalogCat) {
                $catalogTerm = get_term($catalogCat, 'product_cat');
                if ($catalogTerm && !is_wp_error($catalogTerm)) {
                    $catalogArgs['category'] = [$catalogTerm->slug];
                }
            }
            if (in_array($catalogStock, ['instock', 'outofstock', 'onbackorder'], true)) {
                $catalogArgs['stock_status'] = $catalogStock;
            }
            if (in_array($catalogType, ['simple', 'variable'], true)) {
                $catalogArgs['type'] = $catalogType;
            }
            $catalog = wc_get_products($catalogArgs);
            $catalogChannelCounts = [];
            $catalogVariationCounts = [];
            $catalogCategoryNames = [];
            if ($catalog->products) {
                $catalogIds = array_map(static fn ($catalogItem) => (int) $catalogItem->get_id(), $catalog->products);
                foreach ($wpdb->get_results('SELECT product_id, COUNT(*) n FROM ' . self::table('channel_prices') . ' WHERE product_id IN (' . implode(',', $catalogIds) . ') GROUP BY product_id') as $priceCountRow) {
                    $catalogChannelCounts[(int) $priceCountRow->product_id] = (int) $priceCountRow->n;
                }
                $catalogVariationCounts = array_map('count', OSH_Utils::variationChildren($catalogIds));
                update_object_term_cache($catalogIds, 'product');
                foreach ($catalogIds as $catalogId) {
                    $terms = get_the_terms($catalogId, 'product_cat');
                    $catalogCategoryNames[$catalogId] = is_array($terms) ? array_values(array_filter(array_map(static fn ($term) => (string) $term->name, $terms))) : [];
                }
            }
            $catalogBase = add_query_arg(array_filter(['page' => 'osh-pricing', 'catalog_q' => $catalogQ, 'catalog_cat' => $catalogCat ?: null, 'catalog_stock' => $catalogStock, 'catalog_type' => $catalogType]), admin_url('admin.php'));
            ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('کاتالوگ محصولات', 'omniseller-hub'); ?></h2>
                <form method="get" class="osh-filters">
                    <input type="hidden" name="page" value="osh-pricing">
                    <label><?php echo esc_html__('جستجوی نام یا SKU', 'omniseller-hub'); ?><input type="search" name="catalog_q" value="<?php echo esc_attr($catalogQ); ?>" placeholder="<?php echo esc_attr__('نام محصول یا SKU دقیق', 'omniseller-hub'); ?>"></label>
                    <label><?php echo esc_html__('دسته‌بندی', 'omniseller-hub'); ?><select name="catalog_cat"><option value="0"><?php echo esc_html__('همه دسته‌ها', 'omniseller-hub'); ?></option><?php foreach ($categories as $cat) : ?><option value="<?php echo esc_attr($cat->term_id); ?>" <?php selected($catalogCat, (int) $cat->term_id); ?>><?php echo esc_html($cat->name); ?></option><?php endforeach; ?></select></label>
                    <label><?php echo esc_html__('موجودی', 'omniseller-hub'); ?><select name="catalog_stock"><option value=""><?php echo esc_html__('همه', 'omniseller-hub'); ?></option><option value="instock" <?php selected($catalogStock, 'instock'); ?>><?php echo esc_html__('موجود', 'omniseller-hub'); ?></option><option value="outofstock" <?php selected($catalogStock, 'outofstock'); ?>><?php echo esc_html__('ناموجود', 'omniseller-hub'); ?></option><option value="onbackorder" <?php selected($catalogStock, 'onbackorder'); ?>><?php echo esc_html__('پیش‌سفارش', 'omniseller-hub'); ?></option></select></label>
                    <label><?php echo esc_html__('نوع', 'omniseller-hub'); ?><select name="catalog_type"><option value=""><?php echo esc_html__('همه', 'omniseller-hub'); ?></option><option value="simple" <?php selected($catalogType, 'simple'); ?>><?php echo esc_html__('ساده', 'omniseller-hub'); ?></option><option value="variable" <?php selected($catalogType, 'variable'); ?>><?php echo esc_html__('متغیر', 'omniseller-hub'); ?></option></select></label>
                    <button class="button"><?php echo esc_html__('اعمال', 'omniseller-hub'); ?></button>
                    <?php if ($catalogQ !== '' || $catalogCat || $catalogStock !== '' || $catalogType !== '') : ?><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=osh-pricing')); ?>"><?php echo esc_html__('پاک کردن', 'omniseller-hub'); ?></a><?php endif; ?>
                </form>
                <table class="osh-table">
                    <thead><tr><th><input type="checkbox" data-osh-select-all="osh-bulk-price" aria-label="<?php echo esc_attr__('انتخاب همه', 'omniseller-hub'); ?>"></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th>SKU</th><th><?php echo esc_html__('دسته‌ها', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال‌ها', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدام', 'omniseller-hub'); ?></th></tr></thead>
                    <tbody>
                    <?php if (!$catalog->products) : ?><tr class="osh-empty-row"><td colspan="9"><div class="osh-empty is-compact"><?php echo esc_html__('محصولی با این فیلتر پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($catalog->products as $catalogProduct) : $catalogCats = $catalogCategoryNames[$catalogProduct->get_id()] ?? []; ?>
                        <tr>
                            <td><input type="checkbox" name="products[]" value="<?php echo esc_attr($catalogProduct->get_id()); ?>" form="osh-bulk-price" aria-label="<?php echo esc_attr(esc_html__('انتخاب ', 'omniseller-hub') . $catalogProduct->get_name()); ?>"></td>
                            <td><a href="<?php echo esc_url(get_edit_post_link($catalogProduct->get_id())); ?>"><?php echo esc_html($catalogProduct->get_name()); ?></a><small class="muted">#<?php echo esc_html($catalogProduct->get_id()); ?><?php echo $catalogProduct->is_type('variable') ? ' · ' . esc_html((int) ($catalogVariationCounts[$catalogProduct->get_id()] ?? 0)) . esc_html__(' تنوع', 'omniseller-hub') : ''; ?></small></td>
                            <td><?php echo esc_html($catalogProduct->get_sku() ?: '—'); ?></td>
                            <td><?php echo esc_html($catalogCats ? implode(esc_html__('، ', 'omniseller-hub'), array_slice($catalogCats, 0, 3)) : '—'); ?></td>
                            <td><?php echo wp_kses_post($catalogProduct->get_price_html()); ?></td>
                            <td><?php echo esc_html($catalogProduct->managing_stock() ? ($catalogProduct->get_stock_quantity() ?? '—') : (['instock' => esc_html__('موجود', 'omniseller-hub'), 'outofstock' => esc_html__('ناموجود', 'omniseller-hub'), 'onbackorder' => esc_html__('پیش‌سفارش', 'omniseller-hub')][$catalogProduct->get_stock_status()] ?? $catalogProduct->get_stock_status())); ?></td>
                            <td><?php echo esc_html($catalogChannelCounts[$catalogProduct->get_id()] ?? 0); ?></td>
                            <td><span class="osh-pill <?php echo $catalogProduct->get_status() === 'publish' ? 'ok' : 'muted'; ?>"><?php echo esc_html(['publish' => esc_html__('منتشرشده', 'omniseller-hub'), 'draft' => esc_html__('پیش‌نویس', 'omniseller-hub'), 'pending' => esc_html__('در انتظار', 'omniseller-hub'), 'private' => esc_html__('خصوصی', 'omniseller-hub')][$catalogProduct->get_status()] ?? $catalogProduct->get_status()); ?></span></td>
                            <td><a class="button" href="<?php echo esc_url(get_edit_post_link($catalogProduct->get_id())); ?>"><?php echo esc_html__('ویرایش', 'omniseller-hub'); ?></a> <a class="button" href="<?php echo esc_url(add_query_arg(['page' => 'osh-pricing', 'product_id' => $catalogProduct->get_id()], admin_url('admin.php'))); ?>"><?php echo esc_html__('جزئیات', 'omniseller-hub'); ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $catalogPages = (int) $catalog->max_num_pages; if ($catalogPages > 1) : ?>
                    <div class="osh-pagination">
                        <span><?php echo esc_html(number_format_i18n($catalog->total)); ?> <?php echo esc_html__('محصول · صفحه', 'omniseller-hub'); ?> <?php echo esc_html($catalogPage); ?> <?php echo esc_html__('از', 'omniseller-hub'); ?> <?php echo esc_html($catalogPages); ?></span>
                        <?php if ($catalogPage > 1) : ?><a class="button" href="<?php echo esc_url(add_query_arg('catalog_page', $catalogPage - 1, $catalogBase)); ?>"><?php echo esc_html__('قبلی', 'omniseller-hub'); ?></a><?php endif; ?>
                        <?php if ($catalogPage < $catalogPages) : ?><a class="button" href="<?php echo esc_url(add_query_arg('catalog_page', $catalogPage + 1, $catalogBase)); ?>"><?php echo esc_html__('بعدی', 'omniseller-hub'); ?></a><?php endif; ?>
                    </div>
                <?php endif; ?>
            </section>

            <?php $rules = $wpdb->get_results('SELECT * FROM ' . OSH_Plugin::table('price_rules') . ' ORDER BY id DESC'); ?>
            <details class="osh-advanced">
            <summary><?php echo esc_html__('ابزار پیشرفته: قیمت اختصاصی هر کانال', 'omniseller-hub'); ?></summary>
            <section class="osh-panel">
                <h2><?php echo esc_html__('قیمت اختصاصی هر کانال', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('مثلاً تلگرام ۵٪ گران‌تر از سایت. پس از ذخیره قاعده، «اعمال همه قواعد» را بزن.', 'omniseller-hub'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php wp_nonce_field('osh_save_channel_rule', 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_save_channel_rule">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('کانال', 'omniseller-hub'); ?><select name="channel"><option value="telegram"><?php echo esc_html__('تلگرام', 'omniseller-hub'); ?></option><option value="bale"><?php echo esc_html__('بله', 'omniseller-hub'); ?></option><option value="woocommerce"><?php echo esc_html__('ووکامرس', 'omniseller-hub'); ?></option></select></label>
                        <label><?php echo esc_html__('دسته‌بندی', 'omniseller-hub'); ?><select name="category"><option value="0"><?php echo esc_html__('همه محصولات', 'omniseller-hub'); ?></option><?php foreach ($categories as $cat) : ?><option value="<?php echo esc_attr($cat->term_id); ?>"><?php echo esc_html($cat->name); ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('نوع', 'omniseller-hub'); ?><select name="mode"><option value="percent"><?php echo esc_html__('درصدی (+/-)', 'omniseller-hub'); ?></option><option value="fixed"><?php echo esc_html__('مبلغ ثابت (+/-)', 'omniseller-hub'); ?></option><option value="set"><?php echo esc_html__('تعیین قیمت مستقیم', 'omniseller-hub'); ?></option></select></label>
                        <label><?php echo esc_html__('مقدار', 'omniseller-hub'); ?><input type="number" name="amount" step="0.01" value="5" required></label>
                        <label><?php echo esc_html__('گردکردن به', 'omniseller-hub'); ?><input type="number" name="round" step="1" min="1" value="1000"></label>
                        <label><?php echo esc_html__('محصول خاص (اختیاری)', 'omniseller-hub'); ?><input type="number" name="product" min="0" value="0"></label>
                        <label><?php echo esc_html__('اولویت', 'omniseller-hub'); ?><input type="number" name="priority" min="0" max="1000" value="10"></label>
                    </div>
                    <button class="button button-secondary"><?php echo esc_html__('ذخیره قاعده کانال', 'omniseller-hub'); ?></button>
                </form>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('دسته', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اولویت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('نوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مقدار', 'omniseller-hub'); ?></th><th><?php echo esc_html__('گرد', 'omniseller-hub'); ?></th><th></th></tr></thead><tbody>
                <?php if (!$rules) : ?><tr class="osh-empty-row"><td colspan="7"><div class="osh-empty is-compact"><?php echo esc_html__('قاعده‌ای ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($rules as $rule) : $ruleCat = (int) $rule->category_id ? get_term((int) $rule->category_id, 'product_cat') : null; ?>
                    <tr><td><?php echo esc_html(self::channelLabel((string) $rule->channel_key)); ?></td><td><?php echo esc_html($ruleCat && !is_wp_error($ruleCat) ? $ruleCat->name : esc_html__('همه', 'omniseller-hub')); ?></td><td><?php echo esc_html($rule->priority); ?></td><td><?php echo esc_html(['percent' => esc_html__('درصدی', 'omniseller-hub'), 'fixed' => esc_html__('ثابت', 'omniseller-hub'), 'set' => esc_html__('مستقیم', 'omniseller-hub')][$rule->mode] ?? $rule->mode); ?></td><td><?php echo esc_html($rule->amount); ?></td><td><?php echo esc_html($rule->round_to); ?></td>
                    <td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_delete_channel_rule', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_delete_channel_rule"><input type="hidden" name="rule_id" value="<?php echo esc_attr($rule->id); ?>"><button class="button"><?php echo esc_html__('حذف', 'omniseller-hub'); ?></button></form></td></tr>
                <?php endforeach; ?>
                </tbody></table>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                    <?php wp_nonce_field('osh_apply_channel_rules', 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_apply_channel_rules">
                    <button class="button button-primary"><?php echo esc_html__('اعمال همه قواعد روی قیمت کانال‌ها', 'omniseller-hub'); ?></button>
                </form>
                <?php if (get_option('osh_last_channel_batch_id')) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                        <?php wp_nonce_field('osh_undo_channel_prices', 'osh_nonce'); ?>
                        <input type="hidden" name="action" value="osh_undo_channel_prices">
                        <button class="button"><?php echo esc_html__('↩ بازگردانی آخرین تغییر قیمت کانال‌ها', 'omniseller-hub'); ?></button>
                    </form>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                    <?php wp_nonce_field('osh_preview_channel_rules', 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_preview_channel_rules">
                    <button class="button"><?php echo esc_html__('پیش‌نمایش قواعد کانال (با دلیل انتخاب)', 'omniseller-hub'); ?></button>
                </form>
                <?php $channelPreview = get_transient('osh_channel_preview_' . get_current_user_id()); ?>
                <?php if ($channelPreview) : ?>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('مورد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت پایه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت نهایی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قانون برنده', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php foreach ($channelPreview as $row) : ?><tr><td><?php echo esc_html($row['label']); ?></td><td><?php echo esc_html($row['channel']); ?></td><td><?php echo wp_kses_post(wc_price($row['base'])); ?></td><td><?php echo wp_kses_post(wc_price($row['price'])); ?></td><td><?php echo esc_html($row['reason']); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
            </section>
            </details>

            <?php
        });
    }

    /** Product workspace: change or remove the channel photo and video. */
    private static function productMediaPanel(WC_Product $product): void
    {
        global $wpdb;
        $productId = (int) $product->get_id();
        $media = OSH_Media::mediaFor($product);
        $photo = $media['photo'];
        $video = $media['video'];
        $rawVideoUrl = trim((string) get_post_meta($productId, OSH_Media::META_VIDEO_URL, true));
        $videoId = (int) get_post_meta($productId, OSH_Media::META_VIDEO_ID, true);
        $publishedStates = array_values(array_filter(
            $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table('channel_product_state') . " WHERE product_id = %d AND state = 'published' AND remote_id <> ''", $productId)) ?: [],
            static fn ($row) => in_array((string) $row->channel_key, self::messagingChannelKeys(), true)
        ));
        ?>
        <div class="osh-media-panel" id="osh-product-media">
            <h3><?php echo esc_html__('عکس و ویدیوی محصول', 'omniseller-hub'); ?></h3>
            <p class="osh-help">
                <?php echo esc_html__('هر پیام کانال یکی از این حالت‌ها را دارد:', 'omniseller-hub'); ?>
                <span class="osh-pill muted"><?php echo esc_html__('ویدیو + کپشن', 'omniseller-hub'); ?></span>
                <span class="osh-pill muted"><?php echo esc_html__('تصویر + کپشن', 'omniseller-hub'); ?></span>
                <span class="osh-pill muted"><?php echo esc_html__('فقط متن', 'omniseller-hub'); ?></span><?php echo esc_html__('.
                حالت فعلی این محصول:', 'omniseller-hub'); ?> <strong><?php echo esc_html(OSH_Media::modeLabel((string) $media['mode'])); ?></strong><?php echo esc_html__('.
                عکس فقط JPG، PNG یا WebP و ویدیو فقط MP4/M4V/MOV/WEBM یا لینک مستقیم فایل است؛ SVG و لینک صفحه (مثل یوتیوب) پذیرفته نمی‌شود.', 'omniseller-hub'); ?>
            </p>
            <?php if (!empty($media['warnings'])) : ?>
                <p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('هشدار رسانه', 'omniseller-hub'); ?></span> <?php echo esc_html(implode(' ', (array) $media['warnings'])); ?></p>
            <?php endif; ?>
            <p class="osh-help"><span class="osh-pill muted"><?php echo esc_html__('راهنما', 'omniseller-hub'); ?></span>
                <?php echo esc_html__('با ویرایش کپشن، عکس یا ویدیوی پیام قبلی عوض نمی‌شود؛ برای تغییر رسانه، اول پیام قبلی را از کانال بردار و بعد محصول را دوباره منتشر کن.', 'omniseller-hub'); ?>
                <?php if ($publishedStates) : ?>
                    <?php echo esc_html__('این محصول در', 'omniseller-hub'); ?>
                    <?php echo esc_html(implode(esc_html__('، ', 'omniseller-hub'), array_map(static fn ($row) => self::channelLabel((string) $row->channel_key), $publishedStates))); ?>
                    <?php echo esc_html__('منتشر شده است.', 'omniseller-hub'); ?>
                <?php endif; ?>
            </p>
            <div class="osh-grid two">
                <div>
                    <h4><?php echo esc_html__('عکس محصول', 'omniseller-hub'); ?></h4>
                    <?php if (!empty($photo['present']) && empty($photo['ok'])) : ?>
                        <p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('عکس فعلی قابل ارسال نیست', 'omniseller-hub'); ?></span> <?php echo esc_html((string) $photo['error']); ?></p>
                    <?php elseif (!empty($photo['ok'])) : ?>
                        <img class="osh-preview-img" src="<?php echo esc_url((string) $photo['url']); ?>" alt="" data-osh-photo-preview loading="lazy" decoding="async">
                    <?php else : ?>
                        <p class="muted"><?php echo esc_html__('این محصول عکس ندارد؛ پیام متنی ارسال می‌شود.', 'omniseller-hub'); ?></p>
                    <?php endif; ?>
                </div>
                <div>
                    <h4><?php echo esc_html__('ویدیو محصول', 'omniseller-hub'); ?></h4>
                    <?php if (!empty($video['present']) && empty($video['ok'])) : ?>
                        <p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('ویدیوی فعلی قابل ارسال نیست', 'omniseller-hub'); ?></span> <?php echo esc_html((string) $video['error']); ?></p>
                    <?php elseif (!empty($video['ok'])) : ?>
                        <video class="osh-preview-img" src="<?php echo esc_url((string) $video['url']); ?>" controls preload="metadata"></video>
                        <p class="osh-help"><?php echo esc_html__('ویدیو در پیام کانال بر عکس اولویت دارد؛ برای ارسال عکس، ابتدا ویدیو را حذف کن.', 'omniseller-hub'); ?></p>
                    <?php else : ?>
                        <p class="muted"><?php echo esc_html__('ویدیویی برای این محصول ثبت نشده است.', 'omniseller-hub'); ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data" class="osh-form">
                <?php wp_nonce_field('osh_save_product_media', 'osh_nonce'); ?>
                <input type="hidden" name="action" value="osh_save_product_media">
                <input type="hidden" name="product_id" value="<?php echo esc_attr($productId); ?>">
                <div class="osh-fields">
                    <label><?php echo esc_html__('بارگذاری عکس جدید (JPG، PNG یا WebP، حداکثر ۱۰ مگابایت)', 'omniseller-hub'); ?>
                        <input type="file" name="photo_upload" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp">
                    </label>
                    <label><?php echo esc_html__('یا انتخاب عکس از کتابخانه رسانه', 'omniseller-hub'); ?>
                        <span class="osh-inline">
                            <input type="hidden" id="osh-photo-id" name="photo_id" value="<?php echo esc_attr((int) ($photo['id'] ?? $product->get_image_id())); ?>">
                            <button type="button" class="button" data-osh-media-picker="osh-photo-id" data-osh-kind="image" data-osh-preview="osh-photo-preview"><?php echo esc_html__('انتخاب از کتابخانه رسانه', 'omniseller-hub'); ?></button>
                            <img id="osh-photo-preview" class="osh-media-thumb" src="<?php echo esc_url(!empty($photo['ok']) ? (string) $photo['url'] : ''); ?>" alt="" loading="lazy" decoding="async" <?php echo empty($photo['ok']) ? 'hidden' : ''; ?>>
                        </span>
                    </label>
                    <label><?php echo esc_html__('بارگذاری ویدیو جدید (MP4/M4V/MOV/WEBM، حداکثر ۵۰ مگابایت)', 'omniseller-hub'); ?>
                        <input type="file" name="video_upload" accept="video/mp4,video/quicktime,video/webm,.mp4,.m4v,.mov,.webm">
                    </label>
                    <label><?php echo esc_html__('یا لینک مستقیم فایل ویدیو', 'omniseller-hub'); ?>
                        <input type="url" name="video_url" value="<?php echo esc_attr($rawVideoUrl); ?>" placeholder="https://example.com/video.mp4" dir="ltr">
                    </label>
                    <label><?php echo esc_html__('یا انتخاب ویدیو از کتابخانه رسانه', 'omniseller-hub'); ?>
                        <span class="osh-inline">
                            <input type="hidden" id="osh-video-id" name="video_id" value="<?php echo esc_attr($videoId); ?>">
                            <button type="button" class="button" data-osh-media-picker="osh-video-id" data-osh-kind="video"><?php echo esc_html__('انتخاب از کتابخانه رسانه', 'omniseller-hub'); ?></button>
                        </span>
                    </label>
                </div>
                <div class="osh-inline">
                    <label class="osh-check"><input type="checkbox" name="remove_photo" value="1"> <?php echo esc_html__('حذف عکس محصول', 'omniseller-hub'); ?></label>
                    <label class="osh-check"><input type="checkbox" name="remove_video" value="1"> <?php echo esc_html__('حذف ویدیو محصول', 'omniseller-hub'); ?></label>
                </div>
                <button class="button button-primary"><?php echo esc_html__('ذخیره عکس و ویدیو', 'omniseller-hub'); ?></button>
            </form>
        </div>
        <?php
    }

    /** Saves product photo/video with capability, nonce, validation, audit and atomic apply. */
    public static function saveProductMedia(): void
    {
        self::guard('osh_nonce', 'osh_save_product_media');
        $productId = self::postAbsint('product_id', 0);
        $product = wc_get_product($productId);
        if (!$product) {
            self::redirect('osh-pricing', __('محصول پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $errors = [];
        $photoPlan = ['action' => 'unchanged', 'id' => 0];
        $videoPlan = ['action' => 'unchanged', 'id' => 0, 'url' => ''];
        $uploadedIds = [];

        // ---- plan photo (no product change yet) ----
        if (self::postBool('remove_photo')) {
            if ((int) $product->get_image_id() > 0) {
                $photoPlan = ['action' => 'removed', 'id' => 0];
            }
        } else {
            $uploadedPhoto = self::hasUpload('photo_upload');
            $newPhotoId = 0;
            if ($uploadedPhoto) {
                if (!current_user_can('upload_files')) {
                    $errors[] = __('اجازه بارگذاری فایل در کتابخانه رسانه را نداری.', 'omniseller-hub');
                } else {
                    $upload = OSH_Media::handleUpload('photo_upload', $productId, 'photo');
                    if (empty($upload['ok'])) {
                        $errors[] = (string) ($upload['error'] ?? __('بارگذاری عکس ناموفق بود.', 'omniseller-hub'));
                    } else {
                        $newPhotoId = (int) ($upload['id'] ?? 0);
                        $uploadedIds[] = $newPhotoId;
                    }
                }
            } else {
                $picked = self::postAbsint('photo_id', 0);
                if ($picked > 0 && $picked !== (int) $product->get_image_id()) {
                    $newPhotoId = $picked;
                }
            }
            if ($newPhotoId > 0) {
                $check = OSH_Media::photoAttachment($newPhotoId);
                if (empty($check['ok'])) {
                    $errors[] = (string) $check['error'];
                } else {
                    $photoPlan = ['action' => 'updated', 'id' => $newPhotoId];
                }
            }
        }

        // ---- plan video (no meta change yet) ----
        $existingUrl = trim((string) get_post_meta($productId, OSH_Media::META_VIDEO_URL, true));
        $existingId = (int) get_post_meta($productId, OSH_Media::META_VIDEO_ID, true);
        if (self::postBool('remove_video')) {
            if ($existingUrl !== '' || $existingId > 0) {
                $videoPlan = ['action' => 'removed', 'id' => 0, 'url' => ''];
            }
        } else {
            $uploadedVideo = self::hasUpload('video_upload');
            $urlInput = trim(self::postInput('video_url'));
            if ($uploadedVideo) {
                if (!current_user_can('upload_files')) {
                    $errors[] = __('اجازه بارگذاری فایل در کتابخانه رسانه را نداری.', 'omniseller-hub');
                } else {
                    $upload = OSH_Media::handleUpload('video_upload', $productId, 'video');
                    if (empty($upload['ok'])) {
                        $errors[] = (string) ($upload['error'] ?? __('بارگذاری ویدیو ناموفق بود.', 'omniseller-hub'));
                    } else {
                        $newVideoId = (int) ($upload['id'] ?? 0);
                        $uploadedIds[] = $newVideoId;
                        $videoPlan = ['action' => 'updated', 'id' => $newVideoId, 'url' => ''];
                    }
                }
            } elseif ($urlInput !== '' && $urlInput !== $existingUrl) {
                $checked = OSH_Media::validateVideoUrl($urlInput);
                if (empty($checked['ok'])) {
                    $errors[] = (string) $checked['error'];
                } else {
                    $videoPlan = ['action' => 'updated', 'id' => 0, 'url' => (string) $checked['url']];
                }
            } elseif ($urlInput === '' || $urlInput === $existingUrl) {
                $picked = self::postAbsint('video_id', 0);
                if ($picked > 0 && $picked !== $existingId) {
                    $check = OSH_Media::videoAttachment($picked);
                    if (empty($check['ok'])) {
                        $errors[] = (string) $check['error'];
                    } else {
                        $videoPlan = ['action' => 'updated', 'id' => $picked, 'url' => ''];
                    }
                }
            }
        }

        if ($errors) {
            foreach (array_filter($uploadedIds) as $uploadedId) {
                wp_delete_attachment((int) $uploadedId, true);
            }
            self::audit('product_media_rejected', 'product', $productId, ['errors' => $errors]);
            self::redirect('osh-pricing', implode(' ', array_unique($errors)), 'error', ['product_id' => $productId]);
        }

        $changed = false;
        if ($photoPlan['action'] === 'removed') {
            $product->set_image_id(0);
            $product->save();
            $changed = true;
        } elseif ($photoPlan['action'] === 'updated') {
            $product->set_image_id((int) $photoPlan['id']);
            $product->save();
            $changed = true;
        }
        if ($videoPlan['action'] === 'removed') {
            delete_post_meta($productId, OSH_Media::META_VIDEO_URL);
            delete_post_meta($productId, OSH_Media::META_VIDEO_ID);
            $changed = true;
        } elseif ($videoPlan['action'] === 'updated') {
            if ($videoPlan['url'] !== '') {
                delete_post_meta($productId, OSH_Media::META_VIDEO_ID);
                update_post_meta($productId, OSH_Media::META_VIDEO_URL, (string) $videoPlan['url']);
            } else {
                delete_post_meta($productId, OSH_Media::META_VIDEO_URL);
                update_post_meta($productId, OSH_Media::META_VIDEO_ID, (int) $videoPlan['id']);
            }
            $changed = true;
        }

        if ($changed) {
            self::queueChannelSync($productId);
            self::audit('product_media_saved', 'product', $productId, ['photo' => $photoPlan['action'], 'video' => $videoPlan['action']]);
        }
        $fresh = wc_get_product($productId);
        $mode = $fresh ? (string) OSH_Media::mediaFor($fresh)['mode'] : 'text';
        $notice = $changed
            ? __('عکس/ویدیوی محصول ذخیره شد (حالت فعلی پیام: ', 'omniseller-hub') . OSH_Media::modeLabel($mode) . ').'
            : __('تغییری در عکس یا ویدیوی محصول ثبت نشد.', 'omniseller-hub');
        self::redirect('osh-pricing', $notice, 'success', ['product_id' => $productId]);
    }

    /**
     * Bounded product picker data for admin forms. Only one page is loaded;
     * explicit selections stay visible when editing. Additional products are
     * found through the AJAX search endpoint instead of loading the catalog.
     *
     * @param int[] $include
     * @param string[] $status
     * @return WC_Product[]
     */
    private static function pickerProducts(array $include = [], array $status = ['publish'], int $limit = 100): array
    {
        if (!self::wooActive()) {
            return [];
        }
        $limit = max(1, min(500, (int) apply_filters('osh_admin_picker_limit', $limit)));
        $result = wc_get_products([
            'limit' => $limit,
            'return' => 'objects',
            'status' => $status,
            'orderby' => 'title',
            'order' => 'ASC',
            'paginate' => true,
        ]);
        $products = is_object($result) && isset($result->products) ? (array) $result->products : (array) $result;
        $loaded = array_map(static fn ($product) => (int) $product->get_id(), $products);
        $include = array_values(array_unique(array_filter(array_map('intval', $include))));
        foreach (array_chunk($include, 100) as $chunk) {
            $extra = wc_get_products(['include' => $chunk, 'limit' => count($chunk), 'return' => 'objects']);
            foreach ((array) $extra as $product) {
                if ($product instanceof WC_Product && !in_array((int) $product->get_id(), $loaded, true)) {
                    $products[] = $product;
                    $loaded[] = (int) $product->get_id();
                }
            }
        }
        return $products;
    }

    /** AJAX product search for bounded admin pickers (never returns the catalog). */
    public static function ajaxProductSearch(): void
    {
        check_ajax_referer('osh_product_search', 'nonce');
        if (!current_user_can(self::CAP)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست', 'omniseller-hub')], 403);
        }
        if (!self::wooActive()) {
            wp_send_json_success(['products' => []]);
        }
        $term = self::getText('term');
        $status = self::getKey('status', 'publish');
        $statuses = $status === 'any' ? ['publish', 'draft', 'private'] : ['publish'];
        $limit = max(1, min(50, (int) apply_filters('osh_admin_picker_search_limit', 30)));
        $result = wc_get_products([
            'limit' => $limit,
            'return' => 'objects',
            'status' => $statuses,
            'orderby' => 'title',
            'order' => 'ASC',
            'paginate' => true,
            's' => $term,
        ]);
        $products = is_object($result) && isset($result->products) ? (array) $result->products : (array) $result;
        $rows = [];
        foreach ($products as $product) {
            $rows[] = ['id' => (int) $product->get_id(), 'name' => $product->get_name()];
        }
        wp_send_json_success(['products' => $rows, 'term' => $term]);
    }

    public static function pageInventory(): void
    {
        self::shell(__('موجودی', 'omniseller-hub'), __('موجودی مرکزی، رزرو و هشدار کم‌موجودی', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!self::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $warehouse = self::getKey('warehouse');
            $rows = $warehouse
                ? $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table('inventory') . ' WHERE warehouse = %s ORDER BY updated_at DESC LIMIT 50', $warehouse))
                : $wpdb->get_results('SELECT * FROM ' . self::table('inventory') . ' ORDER BY updated_at DESC LIMIT 50');
            $warehouses = $wpdb->get_results('SELECT warehouse, SUM(qty) qty, SUM(reserved) reserved FROM ' . self::table('inventory') . ' GROUP BY warehouse');
            $inventoryProducts = self::pickerProducts();
            $low = wc_get_products(['limit' => 12, 'return' => 'objects', 'stock_status' => 'instock', 'orderby' => 'meta_value_num', 'meta_key' => '_stock', 'order' => 'ASC']);
            $ledgerRows = $wpdb->get_results('SELECT * FROM ' . self::table('stock_ledger') . ' ORDER BY id DESC LIMIT 25');
            $ledgerLabels = ['opening' => __('افتتاحیه', 'omniseller-hub'), 'sync' => __('همگام‌سازی', 'omniseller-hub'), 'woo_stock_sync' => __('تغییر ووکامرس', 'omniseller-hub'), 'repair' => __('اصلاح مغایرت', 'omniseller-hub'), 'adjust' => __('تعدیل', 'omniseller-hub'), 'reserve' => __('رزرو', 'omniseller-hub'), 'release' => __('آزادسازی', 'omniseller-hub')];
            $channelRows = $wpdb->get_results('SELECT channel_key, label FROM ' . self::table('channels') . ' ORDER BY id');
            $allocationRows = OSH_Allocations::rows(50);
            $allocationConflictKeys = [];
            foreach (OSH_Allocations::conflicts() as $conflictRow) {
                $allocationConflictKeys[(int) $conflictRow->product_id . ':' . (int) $conflictRow->variation_id] = true;
            }
            ?>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                <?php wp_nonce_field('osh_sync_inventory', 'osh_nonce'); ?>
                <input type="hidden" name="action" value="osh_sync_inventory">
                <button class="button button-primary"><?php echo esc_html__('همگام‌سازی موجودی از ووکامرس', 'omniseller-hub'); ?></button>
            </form>
            <form method="get" class="osh-filters">
                <input type="hidden" name="page" value="osh-inventory">
                <label><?php echo esc_html__('انبار', 'omniseller-hub'); ?><select name="warehouse"><option value=""><?php echo esc_html__('همه انبارها', 'omniseller-hub'); ?></option><?php foreach ($warehouses as $warehouseRow) : ?><option value="<?php echo esc_attr($warehouseRow->warehouse); ?>" <?php selected($warehouse, $warehouseRow->warehouse); ?>><?php echo esc_html($warehouseRow->warehouse); ?></option><?php endforeach; ?></select></label>
                <button class="button"><?php echo esc_html__('فیلتر انبار', 'omniseller-hub'); ?></button>
            </form>
            <p class="muted"><?php echo esc_html__('انبار', 'omniseller-hub'); ?> <code>main</code> <?php echo esc_html__('آینه موجودی ووکامرس است و فقط از طریق موجودی محصول در ووکامرس تغییر می‌کند. انبارهای دیگر مستقل‌اند و تعدیل آن‌ها در دفتر گردش ثبت می‌شود.', 'omniseller-hub'); ?></p>
            <details class="osh-advanced">
            <summary><?php echo esc_html__('ابزار پیشرفته: تعدیل انبار، سهم کانال و دفتر گردش', 'omniseller-hub'); ?></summary>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form osh-panel">
                <?php wp_nonce_field('osh_adjust_inventory', 'osh_nonce'); ?>
                <input type="hidden" name="action" value="osh_adjust_inventory">
                <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول', 'omniseller-hub'); ?>" data-osh-filter-select="osh-inventory-product">
                <div class="osh-fields">
                    <label><?php echo esc_html__('محصول', 'omniseller-hub'); ?><select id="osh-inventory-product" name="product_id" data-osh-ajax-search="1" data-osh-ajax-status="publish"><?php foreach ($inventoryProducts as $inventoryProduct) : ?><option value="<?php echo esc_attr($inventoryProduct->get_id()); ?>"><?php echo esc_html($inventoryProduct->get_name()); ?></option><?php endforeach; ?></select></label>
                    <label><?php echo esc_html__('شناسه تنوع (اختیاری)', 'omniseller-hub'); ?><input type="number" name="variation_id" min="0" value="0"></label>
                    <label><?php echo esc_html__('انبار', 'omniseller-hub'); ?><input type="text" name="warehouse" value="main" maxlength="64"></label>
                    <label><?php echo esc_html__('تغییر تعداد (+/-)', 'omniseller-hub'); ?><input type="number" name="delta" value="1" step="1" required></label>
                    <label><?php echo esc_html__('دلیل', 'omniseller-hub'); ?><input type="text" name="reason" maxlength="120" placeholder="<?php echo esc_attr__('مثلاً ورود خرید جدید', 'omniseller-hub'); ?>"></label>
                </div>
                <button class="button button-secondary"><?php echo esc_html__('تعدیل موجودی انبار', 'omniseller-hub'); ?></button>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form osh-panel">
                <?php wp_nonce_field('osh_set_allocation', 'osh_nonce'); ?>
                <input type="hidden" name="action" value="osh_set_allocation">
                <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول', 'omniseller-hub'); ?>" data-osh-filter-select="osh-allocation-product">
                <div class="osh-fields">
                    <label><?php echo esc_html__('محصول', 'omniseller-hub'); ?><select id="osh-allocation-product" name="product_id" data-osh-ajax-search="1" data-osh-ajax-status="publish"><?php foreach ($inventoryProducts as $inventoryProduct) : ?><option value="<?php echo esc_attr($inventoryProduct->get_id()); ?>"><?php echo esc_html($inventoryProduct->get_name()); ?></option><?php endforeach; ?></select></label>
                    <label><?php echo esc_html__('شناسه تنوع (اختیاری)', 'omniseller-hub'); ?><input type="number" name="variation_id" min="0" value="0"></label>
                    <label><?php echo esc_html__('کانال', 'omniseller-hub'); ?><select name="channel"><?php foreach ($channelRows as $channelRow) : ?><option value="<?php echo esc_attr($channelRow->channel_key); ?>"><?php echo esc_html($channelRow->label); ?></option><?php endforeach; ?></select></label>
                    <label><?php echo esc_html__('سهم موجودی', 'omniseller-hub'); ?><input type="number" name="allocated" min="0" value="1" required></label>
                </div>
                <button class="button button-secondary"><?php echo esc_html__('ثبت سهم کانال', 'omniseller-hub'); ?></button>
            </form>
            </details>
            <section class="osh-panel"><h2><?php echo esc_html__('خلاصه انبارها', 'omniseller-hub'); ?></h2><table class="osh-table"><thead><tr><th><?php echo esc_html__('انبار', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رزرو', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قابل فروش', 'omniseller-hub'); ?></th></tr></thead><tbody>
            <?php foreach ($warehouses as $warehouseRow) : ?><tr><td><?php echo esc_html($warehouseRow->warehouse); ?></td><td><?php echo esc_html($warehouseRow->qty); ?></td><td><?php echo esc_html($warehouseRow->reserved); ?></td><td><?php echo esc_html(max(0, (int) $warehouseRow->qty - (int) $warehouseRow->reserved)); ?></td></tr><?php endforeach; ?>
            </tbody></table></section>
            <div class="osh-grid two">
                <section class="osh-panel"><h2><?php echo esc_html__('موجودی مرکزی', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('انبار', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رزرو', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$rows) : ?><tr class="osh-empty-row"><td colspan="4"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز همگام‌سازی نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($rows as $row) : ?><tr><td>#<?php echo esc_html($row->product_id); ?><?php echo $row->variation_id ? ' / ' . esc_html($row->variation_id) : ''; ?></td><td><?php echo esc_html($row->warehouse); ?></td><td><?php echo esc_html($row->qty); ?></td><td><?php echo esc_html($row->reserved); ?></td></tr><?php endforeach; ?>
                </tbody></table></section>
                <section class="osh-panel"><h2><?php echo esc_html__('کم‌موجودها', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php foreach ($low as $product) : ?><tr><td><?php echo esc_html($product->get_name()); ?></td><td><?php echo esc_html($product->get_stock_quantity() ?? '—'); ?></td><td><?php echo wp_kses_post($product->get_price_html()); ?></td></tr><?php endforeach; ?>
                </tbody></table></section>
            </div>
            <details class="osh-advanced">
            <summary><?php echo esc_html__('سهم موجودی کانال‌ها و گردش اخیر', 'omniseller-hub'); ?></summary>
            <section class="osh-panel"><h2><?php echo esc_html__('سهم موجودی کانال‌ها', 'omniseller-hub'); ?></h2>
            <p class="osh-help"><?php echo esc_html__('اگر برای یک مورد سهمی ثبت نشده باشد، محدودیتی اعمال نمی‌شود. سهم صفر آن کانال را از انتشار باز می‌دارد و مجموع سهم‌ها نمی‌تواند از موجودی قابل فروش بیشتر شود. کاهش موجودی بعدی می‌تواند سهم‌ها را بیش از موجودی کند؛ این حالت در مرکز همگام‌سازی گزارش می‌شود.', 'omniseller-hub'); ?></p>
            <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('سهم', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قابل فروش', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th></th></tr></thead><tbody>
            <?php if (!$allocationRows) : ?><tr class="osh-empty-row"><td colspan="7"><div class="osh-empty is-compact"><?php echo esc_html__('سهمی ثبت نشده است؛ همه کانال‌ها بدون محدودیت‌اند.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
            <?php foreach ($allocationRows as $allocationRow) : $sellable = $allocationRow->qty === null ? null : max(0, (int) $allocationRow->qty - (int) $allocationRow->reserved); $over = isset($allocationConflictKeys[(int) $allocationRow->product_id . ':' . (int) $allocationRow->variation_id]); ?>
                <tr>
                    <td>#<?php echo esc_html($allocationRow->product_id); ?></td>
                    <td><?php echo esc_html($allocationRow->variation_id ?: '—'); ?></td>
                    <td><?php echo esc_html(self::channelLabel((string) $allocationRow->channel_key)); ?></td>
                    <td><?php echo esc_html($allocationRow->allocated); ?></td>
                    <td><?php echo esc_html($sellable ?? esc_html__('بدون ردیف', 'omniseller-hub')); ?></td>
                    <td><span class="osh-pill <?php echo $over ? 'muted' : 'ok'; ?>"><?php echo $over ? esc_html__('بیش از موجودی', 'omniseller-hub') : esc_html__('سازگار', 'omniseller-hub'); ?></span></td>
                    <td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_delete_allocation', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_delete_allocation"><input type="hidden" name="allocation_id" value="<?php echo esc_attr($allocationRow->id); ?>"><button class="button"><?php echo esc_html__('حذف', 'omniseller-hub'); ?></button></form></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></section>
            <section class="osh-panel"><h2><?php echo esc_html__('گردش اخیر موجودی', 'omniseller-hub'); ?></h2>
            <table class="osh-table"><thead><tr><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('انبار', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رویداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موجودی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رزرو', 'omniseller-hub'); ?></th></tr></thead><tbody>
            <?php if (!$ledgerRows) : ?><tr class="osh-empty-row"><td colspan="6"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز حرکتی ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
            <?php foreach ($ledgerRows as $ledgerRow) : ?><tr><td><?php echo esc_html(OSH_Utils::jdate($ledgerRow->created_at)); ?></td><td>#<?php echo esc_html($ledgerRow->product_id); ?><?php echo $ledgerRow->variation_id ? ' / ' . esc_html($ledgerRow->variation_id) : ''; ?></td><td><?php echo esc_html($ledgerRow->warehouse); ?></td><td><?php echo esc_html($ledgerLabels[$ledgerRow->event] ?? $ledgerRow->event); ?></td><td><?php echo esc_html($ledgerRow->qty_before . ' → ' . $ledgerRow->qty_after); ?></td><td><?php echo esc_html($ledgerRow->reserved_before . ' → ' . $ledgerRow->reserved_after); ?></td></tr><?php endforeach; ?>
            </tbody></table></section>
            </details>
            <?php
        });
    }

    public static function pageSync(): void
    {
        self::shell(__('بررسی و تعمیر', 'omniseller-hub'), __('وضعیت ارسال‌ها، موجودی و مغایرت‌های داده', 'omniseller-hub'), function (): void {
            global $wpdb;
            $jobsTable = self::table('jobs');
            $inventory = self::table('inventory');
            $reservations = self::table('reservations');
            $batchesTable = self::table('batches');
            $stale = wp_date('Y-m-d H:i:s', time() - 900);
            $staleBatches = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$batchesTable} WHERE status = 'running' AND updated_at < %s", $stale));
            $blockedCampaigns = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::table('campaigns') . " WHERE status = 'blocked'");
            $badChannelPrices = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . self::table('channel_prices') . " cp LEFT JOIN {$wpdb->posts} p ON p.ID = cp.product_id WHERE cp.price <= 0 OR p.ID IS NULL");
            $allocationConflicts = count(OSH_Allocations::conflicts());
            $lastReconcile = get_option('osh_last_reconcile', []);
            $reconcileErrors = (int) ($lastReconcile['errors'] ?? 0);
            $invMismatchSql = "SELECT COUNT(*) FROM {$inventory} i LEFT JOIN {$wpdb->postmeta} m ON m.post_id = IF(i.variation_id > 0, i.variation_id, i.product_id) AND m.meta_key = '_stock' WHERE i.warehouse = 'main' AND m.meta_value IS NOT NULL AND i.qty <> CAST(m.meta_value AS SIGNED)";
            $invMismatchCount = (int) $wpdb->get_var($invMismatchSql);
            $invMismatch = $wpdb->get_results("SELECT i.product_id, i.variation_id, i.qty, m.meta_value woo_qty FROM {$inventory} i LEFT JOIN {$wpdb->postmeta} m ON m.post_id = IF(i.variation_id > 0, i.variation_id, i.product_id) AND m.meta_key = '_stock' WHERE i.warehouse = 'main' AND m.meta_value IS NOT NULL AND i.qty <> CAST(m.meta_value AS SIGNED) ORDER BY i.id DESC LIMIT 10");
            $holdJoin = "FROM {$inventory} i LEFT JOIN (SELECT product_id, variation_id, warehouse, SUM(qty) qty FROM {$reservations} WHERE status = 'reserved' GROUP BY product_id, variation_id, warehouse) r ON r.product_id = i.product_id AND r.variation_id = i.variation_id AND r.warehouse = i.warehouse WHERE i.reserved <> COALESCE(r.qty, 0)";
            $holdMismatchCount = (int) $wpdb->get_var("SELECT COUNT(*) {$holdJoin}");
            $holdMismatch = $wpdb->get_results("SELECT i.product_id, i.variation_id, i.warehouse, i.reserved, COALESCE(r.qty, 0) holds {$holdJoin} LIMIT 10");

            $opKind = self::getKey('op_kind');
            $opStatus = self::getKey('op_status');
            $opActor = self::getInt('op_actor', 0);
            $opCorrelation = self::getText('op_correlation');
            $opPage = max(1, self::getInt('op_page', 1));
            $operations = OSH_Operations::list(['kind' => $opKind, 'status' => $opStatus, 'actor' => $opActor, 'correlation' => $opCorrelation], 20, $opPage);
            $actorOptions = OSH_Operations::actors();

            $channels = $wpdb->get_results('SELECT * FROM ' . self::table('channels') . ' ORDER BY id');
            $jobStats = [];
            foreach ($wpdb->get_results("SELECT channel_key, status, COUNT(*) n FROM {$jobsTable} GROUP BY channel_key, status") as $row) {
                $jobStats[$row->channel_key][$row->status] = (int) $row->n;
            }
            $lastAny = [];
            foreach ($wpdb->get_results("SELECT channel_key, MAX(updated_at) last_at FROM {$jobsTable} GROUP BY channel_key") as $row) {
                $lastAny[$row->channel_key] = $row->last_at;
            }
            $channelPriceStats = [];
            foreach ($wpdb->get_results('SELECT channel_key, COUNT(*) n FROM ' . self::table('channel_prices') . ' GROUP BY channel_key') as $row) {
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
                <div class="osh-stat stat-purple"><span><?php echo esc_html__('مغایرت موجودی', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n($invMismatchCount)); ?></strong><small><?php echo esc_html__('انبار اصلی با ووکامرس', 'omniseller-hub'); ?></small></div>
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
                <h2><?php echo esc_html__('مغایرت‌های داده', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('بررسی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تعداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('توضیح', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <tr><td><?php echo esc_html__('موجودی انبار اصلی با ووکامرس', 'omniseller-hub'); ?></td><td><?php echo esc_html($invMismatchCount); ?></td><td><span class="osh-pill <?php echo $invMismatchCount ? 'muted' : 'ok'; ?>"><?php echo $invMismatchCount ? esc_html__('نیازمند اصلاح', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('جدول موجودی باید آینه', 'omniseller-hub'); ?> <code>_stock</code> <?php echo esc_html__('ووکامرس باشد.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('شمارنده رزرو با رزروهای فعال', 'omniseller-hub'); ?></td><td><?php echo esc_html($holdMismatchCount); ?></td><td><span class="osh-pill <?php echo $holdMismatchCount ? 'muted' : 'ok'; ?>"><?php echo $holdMismatchCount ? esc_html__('نیازمند اصلاح', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('جمع ردیف‌های رزروشده باید با ستون رزرو هر انبار برابر باشد.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('ارسال‌های گیرکرده (بیش از ۱۵ دقیقه)', 'omniseller-hub'); ?></td><td><?php echo esc_html((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$jobsTable} WHERE status = 'running' AND (updated_at IS NULL OR updated_at < %s)", $stale))); ?></td><td><span class="osh-pill muted"><?php echo esc_html__('بررسی شود', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('وضعیت ارسال چنین کاری نامشخص است و خودکار دوباره ارسال نمی‌شود.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('عملیات گروهی گیرکرده', 'omniseller-hub'); ?></td><td><?php echo esc_html($staleBatches); ?></td><td><span class="osh-pill <?php echo $staleBatches ? 'muted' : 'ok'; ?>"><?php echo $staleBatches ? esc_html__('نیازمند بازیابی', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('پس از ۱۵ دقیقه قفل کارگر مرده قابل بازیابی است.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('کمپین مسدود', 'omniseller-hub'); ?></td><td><?php echo esc_html($blockedCampaigns); ?></td><td><span class="osh-pill <?php echo $blockedCampaigns ? 'muted' : 'ok'; ?>"><?php echo $blockedCampaigns ? esc_html__('در انتظار رفع تداخل', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('پس از پایان کمپین متداخل خودکار دوباره تلاش می‌شود.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('قیمت کانال نامعتبر یا محصول‌ی‌حذف‌شده', 'omniseller-hub'); ?></td><td><?php echo esc_html($badChannelPrices); ?></td><td><span class="osh-pill <?php echo $badChannelPrices ? 'muted' : 'ok'; ?>"><?php echo $badChannelPrices ? esc_html__('نیازمند بررسی', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('قیمت صفر/منفی یا ردیفی که محصولش دیگر وجود ندارد.', 'omniseller-hub'); ?></td></tr>
                    <tr><td><?php echo esc_html__('تخصیص کانال بیش از موجودی', 'omniseller-hub'); ?></td><td><?php echo esc_html($allocationConflicts); ?></td><td><span class="osh-pill <?php echo $allocationConflicts ? 'muted' : 'ok'; ?>"><?php echo $allocationConflicts ? esc_html__('نیازمند اصلاح', 'omniseller-hub') : esc_html__('هم‌تراز', 'omniseller-hub'); ?></span></td><td><?php echo esc_html__('مجموع سهم کانال‌ها از موجودی قابل فروش بیشتر است؛ در صفحه موجودی اصلاح کنید.', 'omniseller-hub'); ?></td></tr>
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
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('انبار', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شمارنده', 'omniseller-hub'); ?></th><th><?php echo esc_html__('رزروهای فعال', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$holdMismatch) : ?><tr class="osh-empty-row"><td colspan="4"><div class="osh-empty is-compact"><?php echo esc_html__('مغایرتی نیست.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($holdMismatch as $row) : ?><tr><td>#<?php echo esc_html($row->product_id); ?><?php echo $row->variation_id ? ' / ' . esc_html($row->variation_id) : ''; ?></td><td><?php echo esc_html($row->warehouse); ?></td><td><?php echo esc_html($row->reserved); ?></td><td><?php echo esc_html($row->holds); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                </section>
            </div>
            </details>

            <section class="osh-panel">
                <h2><?php echo esc_html__('اقدامات امن', 'omniseller-hub'); ?></h2>
                <div class="osh-inline">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_sync_repair', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_sync_repair"><button class="button button-primary"><?php echo esc_html__('اصلاح مغایرت موجودی و رزرو', 'omniseller-hub'); ?></button></form>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_sync_retry_jobs', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_sync_retry_jobs"><button class="button"><?php echo esc_html__('تلاش مجدد تا ۲۰ ارسال ناموفق', 'omniseller-hub'); ?></button></form>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_sync_recover', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_sync_recover"><button class="button"><?php echo esc_html__('بازیابی کارگرهای متوقف', 'omniseller-hub'); ?></button></form>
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
                        <td><?php echo esc_html($op->kind === 'job' ? self::jobActionLabel((string) $op->title) : self::batchTypeLabel((string) $op->title)); ?><small class="muted"><?php echo esc_html($op->kind === 'job' ? self::channelLabel((string) $op->channel) : self::batchTypeLabel((string) $op->channel)); ?></small></td>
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
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_retry_job', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_retry_job"><input type="hidden" name="job_id" value="<?php echo esc_attr($op->ref); ?>"><button class="button"><?php echo esc_html__('تلاش مجدد', 'omniseller-hub'); ?></button></form>
                        <?php elseif ($op->raw_status === 'unknown') : ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-reconcile"><?php wp_nonce_field('osh_reconcile_job', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_reconcile_job"><input type="hidden" name="job_id" value="<?php echo esc_attr($op->ref); ?>"><select name="outcome" aria-label="<?php echo esc_attr__('نتیجه ارسال', 'omniseller-hub'); ?>"><option value="sent"><?php echo esc_html__('ارسال شده', 'omniseller-hub'); ?></option><option value="not_sent"><?php echo esc_html__('ارسال نشده', 'omniseller-hub'); ?></option></select><input type="text" name="remote_id" placeholder="<?php echo esc_attr__('شناسه پیام', 'omniseller-hub'); ?>" dir="ltr" class="osh-input-compact" aria-label="<?php echo esc_attr__('شناسه پیام', 'omniseller-hub'); ?>"><button class="button"><?php echo esc_html__('تطبیق', 'omniseller-hub'); ?></button></form>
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
        self::guard('osh_nonce', 'osh_sync_repair');
        if (!self::wooActive()) {
            self::redirect('osh-sync', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $report = self::syncRepair();
        self::audit('sync_repaired', 'inventory', 0, $report);
        self::redirect('osh-sync', sprintf(__('هم‌ترازی: %d قیمت موجودی، %d رزرو اصلاح شد؛ %d خطا.', 'omniseller-hub'), $report['qty_fixed'], $report['reserved_fixed'], $report['errors']), $report['errors'] ? 'error' : 'success');
    }

    public static function syncRepair(): array
    {
        return OSH_Inventory::reconcile();
    }

    public static function syncRetryJobsHandler(): void
    {
        self::guard('osh_nonce', 'osh_sync_retry_jobs');
        $retried = self::syncRetryJobs();
        self::audit('sync_jobs_retried', 'job', 0, ['retried' => $retried]);
        self::redirect('osh-sync', $retried ? sprintf(__('%d ارسال برای تلاش مجدد در صف قرار گرفت.', 'omniseller-hub'), $retried) : __('ارسال ناموفقی برای تلاش مجدد نیست.', 'omniseller-hub'), $retried ? 'success' : 'error');
    }

    public static function syncRetryJobs(int $limit = 20): int
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM " . self::table('jobs') . " WHERE status = 'failed' ORDER BY id DESC LIMIT %d", max(1, $limit)));
        $retried = 0;
        foreach ($ids as $jobId) {
            if (!empty(self::retryJob((int) $jobId)['ok'])) {
                $retried++;
            }
        }
        return $retried;
    }

    public static function syncRecoverHandler(): void
    {
        self::guard('osh_nonce', 'osh_sync_recover');
        $recovered = self::syncRecover();
        self::audit('sync_recovered', 'system', 0, ['batches' => $recovered['batches'], 'jobs' => $recovered['jobs']]);
        self::redirect('osh-sync', sprintf(__('بازیابی: %d عملیات گروهی، %d زمان‌بندی مجدد و %d ارسال. برای ارسال‌های نامشخص، وضعیت پیام را در کانال بررسی کنید.', 'omniseller-hub'), count($recovered['batches']['recovered']), count($recovered['batches']['rescheduled']), $recovered['jobs']));
    }

    public static function syncRecover(): array
    {
        delete_transient('osh_batch_recover');
        delete_transient('osh_job_recover');
        return ['batches' => OSH_Batches::recover(), 'jobs' => self::recoverJobs()];
    }

    public static function pageOrders(): void
    {
        self::shell(__('سفارش‌ها', 'omniseller-hub'), __('سفارش‌های ووکامرس در یک نگاه', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!self::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $status = self::getKey('status');
            $source = self::getKey('source');
            $args = ['limit' => 30, 'orderby' => 'date', 'order' => 'DESC', 'paginate' => true];
            if ($status !== '') {
                $args['status'] = $status;
            }
            if ($source !== '' && isset(OSH_Orders::SOURCES[$source])) {
                // WooCommerce 9.2+ rejects meta_query on the legacy CPT order
                // datastore, and older versions silently ignore it. Scan a
                // bounded set of canonical orders instead so HPOS and legacy
                // both filter by the stored order source through CRUD meta.
                $matches = [];
                $pageSize = 100;
                $maxScanPages = 10;
                for ($page = 1; $page <= $maxScanPages && count($matches) < 30; $page++) {
                    $scanArgs = $args;
                    $scanArgs['limit'] = $pageSize;
                    $scanArgs['page'] = $page;
                    $scan = wc_get_orders($scanArgs);
                    $scanOrders = is_object($scan) && isset($scan->orders) && is_array($scan->orders) ? $scan->orders : [];
                    foreach ($scanOrders as $scanOrder) {
                        if ($scanOrder instanceof WC_Order && OSH_Orders::source($scanOrder) === $source) {
                            $matches[] = $scanOrder;
                            if (count($matches) >= 30) {
                                break;
                            }
                        }
                    }
                    if (count($scanOrders) < $pageSize) {
                        break;
                    }
                    if (isset($scan->max_num_pages) && $page >= (int) $scan->max_num_pages) {
                        break;
                    }
                }
                $result = (object) ['orders' => $matches, 'max_num_pages' => 1, 'total' => count($matches)];
            } else {
                $result = wc_get_orders($args);
            }
            $manualProducts = self::pickerProducts();
            $holdMap = [];
            if ($result->orders) {
                $orderIds = array_map(static fn ($order) => (int) $order->get_id(), $result->orders);
                foreach ($wpdb->get_results('SELECT order_id, SUM(qty) q FROM ' . self::table('reservations') . " WHERE status = 'reserved' AND order_id IN (" . implode(',', $orderIds) . ') GROUP BY order_id') as $holdRow) {
                    $holdMap[(int) $holdRow->order_id] = (int) $holdRow->q;
                }
            }
            $all = wc_get_order_statuses();
            echo '<div class="osh-inline">';
            echo '<a class="button' . ($status === '' ? ' button-primary' : '') . '" href="' . esc_url(admin_url('admin.php?page=osh-orders')) . esc_html__('">همه</a>', 'omniseller-hub');
            foreach ($all as $key => $label) {
                $slug = str_replace('wc-', '', $key);
                echo '<a class="button' . ($status === $slug ? ' button-primary' : '') . '" href="' . esc_url(add_query_arg(['page' => 'osh-orders', 'status' => $slug], admin_url('admin.php'))) . '">' . esc_html($label) . '</a>';
            }
            echo '</div>';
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
                    <?php wp_nonce_field('osh_create_manual_order', 'osh_nonce'); ?>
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
                                    <?php wp_nonce_field('osh_update_order', 'osh_nonce'); ?>
                                    <input type="hidden" name="action" value="osh_update_order">
                                    <input type="hidden" name="order_id" value="<?php echo esc_attr($order->get_id()); ?>">
                                    <select name="status" aria-label="<?php echo esc_attr__('وضعیت سفارش', 'omniseller-hub'); ?>"><?php foreach ($all as $key => $label) : ?><option value="<?php echo esc_attr(str_replace('wc-', '', $key)); ?>" <?php selected($order->get_status(), str_replace('wc-', '', $key)); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select>
                                    <button class="button"><?php echo esc_html__('تغییر', 'omniseller-hub'); ?></button>
                                </form>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-order-form">
                                    <?php wp_nonce_field('osh_reconcile_order', 'osh_nonce'); ?>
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
            </section>
            <?php
        });
    }

    public static function pageAutomation(): void
    {
        self::shell(__('اتوماسیون', 'omniseller-hub'), __('کارهای خودکار ساده برای مراقبت از فروشگاه', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!self::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
            $channels = OSH_Automation::channels();
            $rules = $wpdb->get_results('SELECT * FROM ' . self::table('rules') . ' ORDER BY id DESC');
            ?>
            <?php $interval = get_option('osh_automation_interval', 'off'); $nextRun = function_exists('as_next_scheduled_action') ? as_next_scheduled_action('osh_run_automation', [], 'omniseller-hub') : false; ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('زمان‌بندی اجرای خودکار', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('اجرای بعدی:', 'omniseller-hub'); ?> <strong><?php echo esc_html($nextRun ? wp_date('Y-m-d H:i', (int) $nextRun) : esc_html__('زمان‌بندی نشده', 'omniseller-hub')); ?></strong></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php wp_nonce_field('osh_save_automation_schedule', 'osh_nonce'); ?>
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
                    <?php wp_nonce_field('osh_save_rule', 'osh_nonce'); ?>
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
                        <td><?php echo esc_html(self::channelLabel((string) $rule->channel_key)); ?></td>
                        <td><?php echo esc_html__('موجودی', 'omniseller-hub'); ?> <?php echo esc_html($rule->operator === 'eq' ? '=' : '≤'); ?> <?php echo esc_html($rule->threshold); ?></td>
                        <td><?php echo esc_html($rule->action === 'block_channel' ? esc_html__('توقف انتشار', 'omniseller-hub') : esc_html__('ایمیل هشدار', 'omniseller-hub')); ?></td>
                        <td><?php echo esc_html($rule->last_run ?: '—'); ?></td>
                        <td><?php echo esc_html($rule->last_actions); ?></td>
                        <td class="osh-row-actions">
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_toggle_rule', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_toggle_rule"><input type="hidden" name="rule_id" value="<?php echo esc_attr($rule->id); ?>"><button class="button"><?php echo $rule->active ? esc_html__('غیرفعال', 'omniseller-hub') : esc_html__('فعال', 'omniseller-hub'); ?></button></form>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_delete_rule', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_delete_rule"><input type="hidden" name="rule_id" value="<?php echo esc_attr($rule->id); ?>"><button class="button"><?php echo esc_html__('حذف', 'omniseller-hub'); ?></button></form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                    <?php wp_nonce_field('osh_run_rules', 'osh_nonce'); ?>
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

    public static function pageChannels(): void
    {
        self::shell(__('کانال‌ها', 'omniseller-hub'), __('اتصال کامل تلگرام و بله و وضعیت کانال‌های فروش', 'omniseller-hub'), function (): void {
            self::messagingPanel('telegram');
            self::messagingPanel('bale');
            $activeChannelKeys = ['woocommerce', 'telegram', 'bale']; $stateSummary = array_values(array_filter(OSH_Channel_State::summary(), static fn ($row) => in_array($row->channel_key, $activeChannelKeys, true))); $stateRows = array_values(array_filter(OSH_Channel_State::recent(25), static fn ($row) => in_array($row->channel_key, $activeChannelKeys, true))); $stateLabels = ['draft' => __('پیش‌نویس', 'omniseller-hub'), 'queued' => __('در صف', 'omniseller-hub'), 'published' => __('منتشرشده', 'omniseller-hub'), 'unpublished' => __('برداشته‌شده', 'omniseller-hub'), 'blocked' => __('مسدود (قاعده خودکار)', 'omniseller-hub'), 'failed' => __('ناموفق', 'omniseller-hub'), 'unknown' => __('نامشخص', 'omniseller-hub')]; $channelLabels = ['woocommerce' => __('ووکامرس', 'omniseller-hub'), 'telegram' => __('تلگرام', 'omniseller-hub'), 'bale' => __('بله', 'omniseller-hub')]; ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('وضعیت محصول در کانال‌ها', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('«تغییر پس از انتشار» یعنی قیمت یا موجودی محصول پس از آخرین انتشار موفق عوض شده و پیام کانال قدیمی است؛ به معنی ارسال خودکار نیست.', 'omniseller-hub'); ?></p>
                <div class="osh-inline">
                    <?php if (!$stateSummary) : ?><span class="muted"><?php echo esc_html__('هنوز وضعیتی ثبت نشده است.', 'omniseller-hub'); ?></span><?php endif; ?>
                    <?php foreach ($stateSummary as $stateRow) : ?><span class="osh-pill muted"><?php echo esc_html(($channelLabels[$stateRow->channel_key] ?? $stateRow->channel_key) . ': ' . ($stateLabels[$stateRow->state] ?? $stateRow->state) . ' ' . $stateRow->n); ?></span><?php endforeach; ?>
                </div>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('شناسه پیام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('آخرین تأیید', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تغییر پس از انتشار', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$stateRows) : ?><tr class="osh-empty-row"><td colspan="6"><div class="osh-empty is-compact"><?php echo esc_html__('هنوز محصولی در کانال ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($stateRows as $stateRow) : $drifted = $stateRow->state === 'published' && OSH_Channel_State::drifted($stateRow); ?>
                    <tr>
                        <td><?php echo esc_html(get_the_title((int) ($stateRow->variation_id ?: $stateRow->product_id)) ?: '#' . $stateRow->product_id); ?><?php echo $stateRow->variation_id ? ' <small class="muted">/ ' . esc_html($stateRow->variation_id) . '</small>' : ''; ?></td>
                        <td><?php echo esc_html($channelLabels[$stateRow->channel_key] ?? $stateRow->channel_key); ?></td>
                        <td><span class="osh-pill <?php echo $stateRow->state === 'published' ? 'ok' : ($stateRow->state === 'failed' ? 'danger' : 'muted'); ?>"><?php echo esc_html($stateLabels[$stateRow->state] ?? $stateRow->state); ?></span></td>
                        <td><?php echo $stateRow->remote_id ? '<code>' . esc_html($stateRow->remote_id) . '</code>' : '—'; ?></td>
                        <td><?php echo esc_html($stateRow->last_confirmed_at ? OSH_Utils::jdate($stateRow->last_confirmed_at) : '—'); ?></td>
                        <td><?php echo $drifted ? esc_html__('<span class="osh-pill muted">محتوا تغییر کرده (قیمت/موجودی/رسانه)</span>', 'omniseller-hub') : '—'; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            </section>
            <?php
        });
    }

    /**
     * One shared connection panel for every Telegram-compatible messenger so
     * Telegram and Bale cannot drift apart in fields or safety checks.
     */
    private static function messagingPanel(string $key): void
    {
        $connector = OSH_Connector_Registry::get($key);
        if (!$connector) {
            return;
        }
        $label = $connector->label();
        $token = self::channelToken($key);
        $channel = self::channel($key);
        $settings = $channel ? (json_decode((string) $channel->settings, true) ?: []) : [];
        $status = $connector->status();
        $products = self::pickerProducts();
        $templates = OSH_Templates::forChannel($key);
        $defaultTemplate = OSH_Templates::defaultFor($key);
        $preview = get_transient('osh_' . $key . '_preview_' . get_current_user_id());
        $botHint = $key === 'telegram'
            ? __('توکن ربات را از <strong>@BotFather</strong> در تلگرام بگیر', 'omniseller-hub')
            : __('توکن بازوی بله را از <strong>@botfather</strong> در بله بگیر', 'omniseller-hub');
        ?>
        <section class="osh-panel">
            <h2><?php echo esc_html__('اتصال', 'omniseller-hub'); ?> <?php echo esc_html($label); ?></h2>
            <p class="osh-help"><?php echo wp_kses_post($botHint); ?> <?php echo esc_html__('و وارد کن. توکن رمزنگاری‌شده و فقط برای مدیر فروشگاه قابل مشاهده است.', 'omniseller-hub'); ?> <span class="osh-pill <?php echo esc_attr($token ? 'ok' : 'muted'); ?>"><?php echo esc_html($token ? esc_html__('توکن ذخیره شده', 'omniseller-hub') : esc_html__('بدون توکن', 'omniseller-hub')); ?></span> <span class="osh-pill <?php echo esc_attr($status['verified'] ? 'ok' : 'muted'); ?>"><?php echo esc_html($status['detail']); ?></span></p>
            <p class="osh-help"><?php echo esc_html__('«آزمایش اتصال و دسترسی کانال» فقط اعتبار توکن و اجازه انتشار ربات در مقصد را بررسی می‌کند و به معنی ارسال پیام آزمایشی نیست.', 'omniseller-hub'); ?></p>
            <details class="osh-advanced"><summary><?php echo esc_html__('راهنمای گام‌به‌گام اتصال', 'omniseller-hub'); ?></summary>
                <ol class="osh-list">
                    <li><?php echo esc_html__('در', 'omniseller-hub'); ?> <?php echo $key === 'telegram' ? esc_html__('تلگرام، ربات <strong>@BotFather</strong>', 'omniseller-hub') : esc_html__('بله، ربات <strong>@botfather</strong>', 'omniseller-hub'); ?> <?php echo esc_html__('یک ربات بساز و توکن بگیر.', 'omniseller-hub'); ?></li>
                    <li><?php echo esc_html__('همان ربات را در کانال یا گروه مقصد', 'omniseller-hub'); ?> <strong><?php echo esc_html__('ادمین', 'omniseller-hub'); ?></strong> <?php echo esc_html__('کن تا اجازه انتشار داشته باشد.', 'omniseller-hub'); ?></li>
                    <li><?php echo esc_html__('توکن و نشانی کانال مقصد (مثلاً', 'omniseller-hub'); ?> <code>@mychannel</code><?php echo esc_html__(') را همین‌جا ذخیره کن.', 'omniseller-hub'); ?></li>
                    <li><?php echo esc_html__('دکمه «آزمایش اتصال و دسترسی کانال» را بزن. این آزمایش به معنی ارسال پیام آزمایشی نیست.', 'omniseller-hub'); ?></li>
                </ol>
            </details>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                <?php wp_nonce_field('osh_save_' . $key, 'osh_nonce'); ?>
                <input type="hidden" name="action" value="osh_save_<?php echo esc_attr($key); ?>">
                <div class="osh-fields">
                    <label><?php echo esc_html__('توکن ربات', 'omniseller-hub'); ?><input type="password" name="token" value="" placeholder="<?php echo esc_attr($token ? esc_html__('ذخیره شده؛ برای تغییر وارد کن', 'omniseller-hub') : '123456:ABC...'); ?>" autocomplete="off"></label>
                    <label><?php echo esc_html__('کانال یا گروه مقصد', 'omniseller-hub'); ?><input type="text" name="chat_id" value="<?php echo esc_attr($settings['chat_id'] ?? ''); ?>" placeholder="<?php echo esc_attr__('@mychannel یا -100...', 'omniseller-hub'); ?>"></label>
                    <label><?php echo esc_html__('رفتار محصول ناموجود', 'omniseller-hub'); ?><select name="stock_action"><option value="update" <?php selected($settings['stock_action'] ?? 'update', 'update'); ?>><?php echo esc_html__('پیام به‌روزرسانی شود و «ناموجود» نشان دهد', 'omniseller-hub'); ?></option><option value="unpublish" <?php selected($settings['stock_action'] ?? 'update', 'unpublish'); ?>><?php echo esc_html__('پیام از کانال برداشته شود', 'omniseller-hub'); ?></option></select></label>
                </div>
                <button class="button button-primary"><?php echo esc_html__('ذخیره اتصال', 'omniseller-hub'); ?></button>
            </form>
            <div class="osh-inline">
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_test_' . $key, 'osh_nonce'); ?><input type="hidden" name="action" value="osh_test_<?php echo esc_attr($key); ?>"><button class="button button-secondary" <?php disabled(!$token); ?>><?php echo esc_html__('آزمایش اتصال و دسترسی کانال', 'omniseller-hub'); ?></button></form>
                <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=osh-templates')); ?>"><?php echo esc_html__('مدیریت قالب‌های انتشار', 'omniseller-hub'); ?></a>
            </div>
            <?php if ($products) : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php wp_nonce_field('osh_preview_' . $key, 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_preview_<?php echo esc_attr($key); ?>">
                    <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول', 'omniseller-hub'); ?>" data-osh-filter-select="<?php echo esc_attr('osh-channel-product-' . $key); ?>">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('محصول برای انتشار', 'omniseller-hub'); ?><select id="<?php echo esc_attr('osh-channel-product-' . $key); ?>" name="product_id" data-osh-ajax-search="1" data-osh-ajax-status="publish"><?php foreach ($products as $tp) : ?><option value="<?php echo esc_attr($tp->get_id()); ?>"><?php echo esc_html($tp->get_name()); ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('قالب این پیام', 'omniseller-hub'); ?><select name="template_id"><option value="0"><?php echo esc_html__('قالب پیش‌فرض کانال', 'omniseller-hub'); ?><?php echo $defaultTemplate ? ' (' . esc_html($defaultTemplate->name) . ')' : ''; ?></option><?php foreach ($templates as $template) : ?><option value="<?php echo esc_attr($template->id); ?>"><?php echo esc_html($template->name); ?></option><?php endforeach; ?></select></label>
                    </div>
                    <button class="button button-secondary"><?php echo esc_html__('پیش‌نمایش و بررسی آمادگی', 'omniseller-hub'); ?></button>
                </form>
            <?php else : ?>
                <p class="muted"><?php echo esc_html__('برای پیش‌نمایش، حداقل یک محصول منتشرشده لازم است.', 'omniseller-hub'); ?></p>
            <?php endif; ?>
            <?php if ($preview) : ?>
                <div class="osh-preview">
                    <div class="osh-inline">
                        <span class="osh-pill <?php echo !empty($preview['ready']) ? 'ok' : 'danger'; ?>"><?php echo !empty($preview['ready']) ? esc_html__('آماده انتشار', 'omniseller-hub') : esc_html__('نیازمند اصلاح', 'omniseller-hub'); ?></span>
                        <span class="osh-pill muted"><?php echo esc_html(OSH_Media::modeLabel((string) ($preview['mode'] ?? 'text'))); ?></span>
                        <span class="osh-pill <?php echo (int) ($preview['length'] ?? 0) <= (int) ($preview['limit'] ?? 0) ? 'ok' : 'danger'; ?>"><?php echo esc_html(number_format_i18n((int) ($preview['length'] ?? 0)) . ' / ' . number_format_i18n((int) ($preview['limit'] ?? 1024)) . esc_html__(' کاراکتر', 'omniseller-hub')); ?></span>
                    </div>
                    <?php if (!empty($preview['video'])) : ?><video class="osh-preview-img" src="<?php echo esc_url($preview['video']); ?>" controls preload="metadata"></video><?php elseif (!empty($preview['image'])) : ?><img class="osh-preview-img" src="<?php echo esc_url($preview['image']); ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
                    <?php if (!empty($preview['checks'])) : ?>
                        <ul class="osh-checks">
                            <?php foreach ((array) $preview['checks'] as $check) : ?>
                                <li><span class="osh-pill <?php echo !empty($check['ok']) ? 'ok' : (!empty($check['warning']) ? 'muted' : 'danger'); ?>"><?php echo !empty($check['ok']) ? '✓' : (!empty($check['warning']) ? '!' : '×'); ?></span> <?php echo esc_html((string) ($check['label'] ?? '')); ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php if (!empty($preview['warnings'])) : ?><p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('هشدار', 'omniseller-hub'); ?></span> <?php echo esc_html(implode(' ', (array) $preview['warnings'])); ?></p><?php endif; ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                        <?php wp_nonce_field('osh_publish_' . $key, 'osh_nonce'); ?>
                        <input type="hidden" name="action" value="osh_publish_<?php echo esc_attr($key); ?>">
                        <input type="hidden" name="product_id" value="<?php echo esc_attr($preview['id']); ?>">
                        <input type="hidden" name="template_id" value="<?php echo esc_attr($preview['template_id'] ?? 0); ?>">
                        <label><?php echo esc_html__('متن نهایی (قابل ویرایش برای همین ارسال)', 'omniseller-hub'); ?><textarea name="caption" rows="10" maxlength="<?php echo esc_attr(OSH_Templates::MAX_BODY); ?>"><?php echo esc_textarea((string) ($preview['caption'] ?? '')); ?></textarea></label>
                        <label class="osh-check"><input type="checkbox" name="save_override" value="1"> <?php echo esc_html__('این متن برای همین محصول ذخیره شود (قالب اصلی تغییر نمی‌کند)', 'omniseller-hub'); ?></label>
                        <button class="button button-primary" <?php disabled(!$token || empty($preview['ready'])); ?>><?php echo esc_html__('ارسال این پیام به', 'omniseller-hub'); ?> <?php echo esc_html($label); ?></button>
                    </form>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }

    /* ---------- publication templates ---------- */

    public static function pageTemplates(): void
    {
        $editId = self::getAbsint('edit');
        $editing = $editId > 0 ? OSH_Templates::get($editId) : null;
        $defaults = OSH_Templates::defaults();
        $body = $editing ? (string) $editing->body : ($defaults['standard']['body'] ?? '');
        $name = $editing ? (string) $editing->name : '';
        $scope = $editing ? (string) $editing->channel_key : '';
        $active = $editing ? (int) $editing->is_active === 1 : true;
        $preview = get_transient('osh_template_preview_' . get_current_user_id());
        $channelLabels = ['' => __('مشترک (تلگرام و بله)', 'omniseller-hub'), 'telegram' => __('فقط تلگرام', 'omniseller-hub'), 'bale' => __('فقط بله', 'omniseller-hub')];
        $omitLabels = ['description' => __('توضیح کامل', 'omniseller-hub'), 'attributes' => __('ویژگی‌ها', 'omniseller-hub'), 'short_description' => __('توضیح کوتاه', 'omniseller-hub'), 'hashtags' => __('هشتگ‌ها', 'omniseller-hub'), 'campaign_name' => __('نام کمپین', 'omniseller-hub'), 'campaign_end' => __('پایان کمپین', 'omniseller-hub')];
        $products = self::pickerProducts([], ['publish', 'draft', 'private']);
        self::shell(__('قالب‌های انتشار', 'omniseller-hub'), __('متن پیام تلگرام و بله را یک‌بار حرفه‌ای بساز و برای هر محصول بازاستفاده کن', 'omniseller-hub'), function () use ($editing, $body, $name, $scope, $active, $preview, $channelLabels, $omitLabels, $products): void {
            ?>
            <section class="osh-panel">
                <h2><?php echo esc_html__('قالب‌های موجود', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('قالب‌های پیش‌فرض سیستمی حذف نمی‌شوند و همیشه قابل بازیابی‌اند. قالب شخصی را می‌توانید بسازید، کپی کنید یا حذف کنید. حذف قالب، پیام‌های قبلاً منتشرشده و اطلاعات محصول را تغییر نمی‌دهد.', 'omniseller-hub'); ?></p>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('نام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('نوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('پیش‌فرض', 'omniseller-hub'); ?></th><th><?php echo esc_html__('عملیات', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php foreach (OSH_Templates::all() as $template) : ?>
                    <?php
                    $isDefaultTelegram = (int) get_option('osh_template_default_telegram', 0) === (int) $template->id;
                    $isDefaultBale = (int) get_option('osh_template_default_bale', 0) === (int) $template->id;
                    $compatibleTelegram = $template->channel_key === '' || $template->channel_key === 'telegram';
                    $compatibleBale = $template->channel_key === '' || $template->channel_key === 'bale';
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html($template->name); ?></strong><small class="muted"><?php echo esc_html($template->slug); ?></small></td>
                        <td><?php echo esc_html($channelLabels[$template->channel_key] ?? $template->channel_key); ?></td>
                        <td><span class="osh-pill <?php echo (int) $template->is_system === 1 ? 'muted' : 'ok'; ?>"><?php echo (int) $template->is_system === 1 ? esc_html__('سیستمی', 'omniseller-hub') : esc_html__('شخصی', 'omniseller-hub'); ?></span></td>
                        <td><span class="osh-pill <?php echo (int) $template->is_active === 1 ? 'ok' : 'muted'; ?>"><?php echo (int) $template->is_active === 1 ? esc_html__('فعال', 'omniseller-hub') : esc_html__('غیرفعال', 'omniseller-hub'); ?></span></td>
                        <td>
                            <div class="osh-inline">
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_set_template_default', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_set_template_default"><input type="hidden" name="id" value="<?php echo esc_attr($template->id); ?>"><input type="hidden" name="channel" value="telegram"><button class="button button-small" <?php disabled(!$compatibleTelegram || (int) $template->is_active !== 1); ?>><?php echo $isDefaultTelegram ? esc_html__('✓ پیش‌فرض تلگرام', 'omniseller-hub') : esc_html__('پیش‌فرض تلگرام', 'omniseller-hub'); ?></button></form>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_set_template_default', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_set_template_default"><input type="hidden" name="id" value="<?php echo esc_attr($template->id); ?>"><input type="hidden" name="channel" value="bale"><button class="button button-small" <?php disabled(!$compatibleBale || (int) $template->is_active !== 1); ?>><?php echo $isDefaultBale ? esc_html__('✓ پیش‌فرض بله', 'omniseller-hub') : esc_html__('پیش‌فرض بله', 'omniseller-hub'); ?></button></form>
                            </div>
                        </td>
                        <td>
                            <div class="osh-inline">
                                <a class="button button-small" href="<?php echo esc_url(admin_url('admin.php?page=osh-templates&edit=' . (int) $template->id)); ?>"><?php echo esc_html__('ویرایش', 'omniseller-hub'); ?></a>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_duplicate_template', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_duplicate_template"><input type="hidden" name="id" value="<?php echo esc_attr($template->id); ?>"><button class="button button-small"><?php echo esc_html__('کپی', 'omniseller-hub'); ?></button></form>
                                <?php if ((int) $template->is_system !== 1) : ?>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('این قالب شخصی حذف شود؟ پیام‌های منتشرشده تغییری نمی‌کنند.', 'omniseller-hub'); ?>"><?php wp_nonce_field('osh_delete_template', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_delete_template"><input type="hidden" name="id" value="<?php echo esc_attr($template->id); ?>"><button class="button button-small"><?php echo esc_html__('حذف', 'omniseller-hub'); ?></button></form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <div class="osh-inline">
                    <a class="button button-primary" href="<?php echo esc_url(admin_url('admin.php?page=osh-templates&edit=0')); ?>"><?php echo esc_html__('قالب جدید', 'omniseller-hub'); ?></a>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-osh-confirm="<?php echo esc_attr__('همه قالب‌های سیستمی به متن اولیه بازگردند؟ قالب‌های شخصی حذف نمی‌شوند.', 'omniseller-hub'); ?>"><?php wp_nonce_field('osh_restore_templates', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_restore_templates"><button class="button"><?php echo esc_html__('بازیابی قالب‌های پیش‌فرض', 'omniseller-hub'); ?></button></form>
                </div>
            </section>

            <section class="osh-panel">
                <h2><?php echo $editing ? esc_html__('ویرایش قالب: ', 'omniseller-hub') . esc_html($editing->name) : esc_html__('ساخت قالب جدید', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('فقط متن ساده پذیرفته می‌شود؛ HTML، جاوااسکریپت، شورت‌کد و PHP اجرا نمی‌شوند. متغیرها از اطلاعات واقعی همان محصول پر می‌شوند و خطی که مقدارش خالی است حذف می‌شود.', 'omniseller-hub'); ?></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php wp_nonce_field('osh_save_template', 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_save_template">
                    <input type="hidden" name="id" value="<?php echo esc_attr($editing ? (int) $editing->id : 0); ?>">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('نام قالب', 'omniseller-hub'); ?><input type="text" name="name" value="<?php echo esc_attr($name); ?>" required maxlength="190"></label>
                        <label><?php echo esc_html__('محدوده کانال', 'omniseller-hub'); ?><select name="channel_key"><?php foreach ($channelLabels as $key => $label) : ?><option value="<?php echo esc_attr($key); ?>" <?php selected($scope, $key); ?>><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label>
                        <label class="osh-check"><input type="checkbox" name="is_active" value="1" <?php checked($active); ?>> <?php echo esc_html__('قالب فعال باشد', 'omniseller-hub'); ?></label>
                    </div>
                    <label><?php echo esc_html__('متن قالب', 'omniseller-hub'); ?><textarea name="body" rows="10" required maxlength="<?php echo esc_attr(OSH_Templates::MAX_BODY); ?>"><?php echo esc_textarea($body); ?></textarea></label>
                    <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول نمونه…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول نمونه', 'omniseller-hub'); ?>" data-osh-filter-select="osh-template-product">
                    <div class="osh-fields">
                        <label><?php echo esc_html__('محصول نمونه برای پیش‌نمایش', 'omniseller-hub'); ?><select id="osh-template-product" name="product_id" data-osh-ajax-search="1" data-osh-ajax-status="any"><?php foreach ($products as $tp) : ?><option value="<?php echo esc_attr($tp->get_id()); ?>"><?php echo esc_html($tp->get_name()); ?><?php echo $tp->get_status() !== 'publish' ? ' (' . esc_html($tp->get_status()) . ')' : ''; ?></option><?php endforeach; ?></select></label>
                        <label><?php echo esc_html__('کانال پیش‌نمایش', 'omniseller-hub'); ?><select name="preview_channel"><option value="telegram"><?php echo esc_html__('تلگرام', 'omniseller-hub'); ?></option><option value="bale"><?php echo esc_html__('بله', 'omniseller-hub'); ?></option></select></label>
                    </div>
                    <div class="osh-inline">
                        <button class="button button-primary" name="phase" value="save"><?php echo esc_html__('ذخیره قالب', 'omniseller-hub'); ?></button>
                        <button class="button" name="phase" value="preview" <?php disabled(!$products); ?>><?php echo esc_html__('پیش‌نمایش با محصول انتخاب‌شده', 'omniseller-hub'); ?></button>
                    </div>
                </form>
                <?php if ($preview) : ?>
                    <div class="osh-preview">
                        <p><span class="osh-pill <?php echo !empty($preview['ok']) ? 'ok' : 'danger'; ?>"><?php echo !empty($preview['ok']) ? esc_html__('پیش‌نمایش آماده', 'omniseller-hub') : esc_html__('نیازمند اصلاح', 'omniseller-hub'); ?></span> <span class="osh-pill muted"><?php echo esc_html(($preview['channel'] ?? '') === 'bale' ? esc_html__('بله', 'omniseller-hub') : esc_html__('تلگرام', 'omniseller-hub')); ?></span> <span class="osh-pill muted"><?php echo esc_html(OSH_Media::modeLabel((string) ($preview['mode'] ?? 'text'))); ?></span> <span class="osh-pill <?php echo (int) ($preview['length'] ?? 0) <= (int) ($preview['limit'] ?? 0) ? 'ok' : 'danger'; ?>"><?php echo esc_html(number_format_i18n((int) ($preview['length'] ?? 0)) . ' / ' . number_format_i18n((int) ($preview['limit'] ?? 0)) . esc_html__(' کاراکتر', 'omniseller-hub')); ?></span></p>
                        <?php if (!empty($preview['video'])) : ?><video class="osh-preview-img" src="<?php echo esc_url($preview['video']); ?>" controls preload="metadata"></video><?php elseif (!empty($preview['image'])) : ?><img class="osh-preview-img" src="<?php echo esc_url($preview['image']); ?>" alt="" loading="lazy" decoding="async"><?php endif; ?>
                        <pre class="osh-caption"><?php echo esc_html((string) ($preview['text'] ?? '')); ?></pre>
                        <?php if (!empty($preview['warnings'])) : ?><p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('هشدار', 'omniseller-hub'); ?></span> <?php echo esc_html(implode(' ', (array) $preview['warnings'])); ?></p><?php endif; ?>
                        <?php if (!empty($preview['error'])) : ?><p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('خطا', 'omniseller-hub'); ?></span> <?php echo esc_html((string) $preview['error']); ?></p><?php endif; ?>
                        <?php if (!empty($preview['omitted'])) : ?><p class="osh-help"><?php echo esc_html__('برای رعایت محدودیت طول، این بخش‌ها حذف شدند:', 'omniseller-hub'); ?> <?php echo esc_html(implode(esc_html__('، ', 'omniseller-hub'), array_map(static fn ($key) => $omitLabels[$key] ?? $key, (array) $preview['omitted']))); ?>.</p><?php endif; ?>
                        <p class="osh-help"><?php echo esc_html__('این پیش‌نمایش هیچ پیامی ارسال نمی‌کند. برای انتشار واقعی از صفحه', 'omniseller-hub'); ?> <a href="<?php echo esc_url(admin_url('admin.php?page=osh-channels')); ?>"><?php echo esc_html__('کانال‌ها', 'omniseller-hub'); ?></a> <?php echo esc_html__('استفاده کنید.', 'omniseller-hub'); ?></p>
                    </div>
                <?php endif; ?>
            </section>

            <details class="osh-advanced">
            <summary><?php echo esc_html__('متغیرهای قابل استفاده و متن دعوت به خرید', 'omniseller-hub'); ?></summary>
            <section class="osh-panel">
                <h2><?php echo esc_html__('متغیرهای قابل استفاده', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('متغیر ناشناخته باعث توقف انتشار می‌شود تا پیام خراب ارسال نشود. برای ویژگی خاص از شکل', 'omniseller-hub'); ?> <code>{attribute:pa_size}</code> <?php echo esc_html__('استفاده کنید.', 'omniseller-hub'); ?></p>
                <div class="osh-tags">
                    <?php foreach (OSH_Templates::variables() as $token => $label) : ?><span title="<?php echo esc_attr($label); ?>">{<?php echo esc_html($token); ?>}</span><?php endforeach; ?>
                </div>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form">
                    <?php wp_nonce_field('osh_save_template_settings', 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_save_template_settings">
                    <label><?php echo esc_html__('متن دعوت به خرید (متغیر {cta})', 'omniseller-hub'); ?><input type="text" name="cta" value="<?php echo esc_attr((string) get_option('osh_template_cta', esc_html__('برای مشاهده جزئیات و ثبت سفارش، وارد سایت شوید:', 'omniseller-hub'))); ?>" maxlength="190"></label>
                    <button class="button"><?php echo esc_html__('ذخیره متن دعوت', 'omniseller-hub'); ?></button>
                </form>
            </section>
            </details>
            <?php
        });
    }

    public static function saveTemplateHandler(): void
    {
        self::guard('osh_nonce', 'osh_save_template');
        $id = self::postAbsint('id', 0);
        $name = self::postText('name');
        $body = OSH_Templates::sanitizeBody(self::postInput('body'));
        $channel = self::postKey('channel_key', '');
        if (!in_array($channel, ['', 'telegram', 'bale'], true)) {
            self::redirect('osh-templates', __('محدوده کانال نامعتبر است.', 'omniseller-hub'), 'error', $id ? ['edit' => $id] : []);
        }
        if (self::postInput('phase', 'save') === 'preview') {
            self::storeTemplatePreview($id, $name, $body, self::postAbsint('product_id', 0), self::postKey('preview_channel', 'telegram'));
        }
        $existing = $id > 0 ? OSH_Templates::get($id) : null;
        $result = OSH_Templates::save([
            'id' => $id,
            'name' => $name,
            'channel_key' => $existing && (int) $existing->is_system === 1 ? '' : $channel,
            'body' => $body,
            'is_active' => self::postBool('is_active'),
        ]);
        if (empty($result['ok'])) {
            self::redirect('osh-templates', (string) ($result['error'] ?? __('ذخیره قالب ناموفق بود.', 'omniseller-hub')), 'error', $id ? ['edit' => $id] : []);
        }
        $savedId = (int) ($result['id'] ?? $id);
        self::audit('template_saved', 'template', $savedId, ['name' => $name, 'channel' => $channel]);
        self::redirect('osh-templates', __('قالب ذخیره شد.', 'omniseller-hub'), 'success', $savedId ? ['edit' => $savedId] : []);
    }

    /** Dedicated preview endpoint kept for tests and external forms. */
    public static function previewTemplateHandler(): void
    {
        self::guard('osh_nonce', 'osh_preview_template');
        self::storeTemplatePreview(
            self::postAbsint('id', 0),
            self::postText('name'),
            OSH_Templates::sanitizeBody(self::postInput('body')),
            self::postAbsint('product_id', 0),
            self::postKey('preview_channel', 'telegram')
        );
    }

    private static function storeTemplatePreview(int $id, string $name, string $body, int $productId, string $channel): void
    {
        if (!in_array($channel, OSH_Templates::CHANNELS, true)) {
            self::redirect('osh-templates', __('کانال پیش‌نمایش نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $product = wc_get_product($productId);
        if (!$product) {
            self::redirect('osh-templates', __('محصول نمونه پیدا نشد.', 'omniseller-hub'), 'error', $id ? ['edit' => $id] : []);
        }
        $template = (object) ['id' => $id, 'name' => $name, 'body' => $body, 'channel_key' => ''];
        $media = OSH_Media::mediaFor($product);
        $result = OSH_Templates::renderFitted($template, $product, $channel, ['media' => $media]);
        set_transient('osh_template_preview_' . get_current_user_id(), [
            'id' => $id,
            'name' => $name,
            'channel' => $channel,
            'product_id' => $productId,
            'text' => $result['text'],
            'warnings' => $result['warnings'],
            'omitted' => $result['omitted'],
            'length' => $result['length'],
            'limit' => $result['limit'],
            'mode' => $result['mode'],
            'ok' => $result['ok'],
            'error' => $result['error'] ?? '',
            'image' => $result['mode'] === 'photo' && !empty($media['photo']['ok']) ? (string) $media['photo']['url'] : '',
            'video' => $result['mode'] === 'video' && !empty($media['video']['ok']) ? (string) $media['video']['url'] : '',
        ], 10 * MINUTE_IN_SECONDS);
        self::redirect('osh-templates', $result['ok'] ? __('پیش‌نمایش آماده است.', 'omniseller-hub') : __('پیش‌نمایش نیازمند اصلاح است.', 'omniseller-hub'), $result['ok'] ? 'success' : 'error', $id ? ['edit' => $id, 'preview' => 1] : ['preview' => 1]);
    }

    public static function deleteTemplateHandler(): void
    {
        self::guard('osh_nonce', 'osh_delete_template');
        $id = self::postAbsint('id', 0);
        $result = OSH_Templates::delete($id);
        if (empty($result['ok'])) {
            self::redirect('osh-templates', (string) ($result['error'] ?? __('حذف قالب ناموفق بود.', 'omniseller-hub')), 'error');
        }
        self::audit('template_deleted', 'template', $id);
        self::redirect('osh-templates', __('قالب شخصی حذف شد.', 'omniseller-hub'));
    }

    public static function duplicateTemplateHandler(): void
    {
        self::guard('osh_nonce', 'osh_duplicate_template');
        $id = self::postAbsint('id', 0);
        $result = OSH_Templates::duplicate($id);
        if (empty($result['ok'])) {
            self::redirect('osh-templates', (string) ($result['error'] ?? __('کپی قالب ناموفق بود.', 'omniseller-hub')), 'error');
        }
        self::audit('template_duplicated', 'template', (int) ($result['id'] ?? 0), ['source' => $id]);
        self::redirect('osh-templates', __('نسخه شخصی قالب ساخته شد.', 'omniseller-hub'), 'success', ['edit' => (int) ($result['id'] ?? 0)]);
    }

    public static function setTemplateDefaultHandler(): void
    {
        self::guard('osh_nonce', 'osh_set_template_default');
        $id = self::postAbsint('id', 0);
        $channel = self::postKey('channel', '');
        $result = OSH_Templates::setDefault($id, $channel);
        if (empty($result['ok'])) {
            self::redirect('osh-templates', (string) ($result['error'] ?? __('تعیین قالب پیش‌فرض ناموفق بود.', 'omniseller-hub')), 'error');
        }
        self::audit('template_default_set', 'template', $id, ['channel' => $channel]);
        self::redirect('osh-templates', __('قالب پیش‌فرض ', 'omniseller-hub') . ($channel === 'bale' ? __('بله', 'omniseller-hub') : __('تلگرام', 'omniseller-hub')) . __(' به‌روزرسانی شد.', 'omniseller-hub'));
    }

    public static function restoreTemplatesHandler(): void
    {
        self::guard('osh_nonce', 'osh_restore_templates');
        $count = OSH_Templates::restoreDefaults();
        self::audit('templates_restored', 'template', 0, ['count' => $count]);
        self::redirect('osh-templates', __('قالب‌های سیستمی به متن اولیه بازگشتند.', 'omniseller-hub'));
    }

    public static function saveTemplateSettings(): void
    {
        self::guard('osh_nonce', 'osh_save_template_settings');
        $cta = self::postText('cta');
        update_option('osh_template_cta', $cta !== '' ? $cta : __('برای مشاهده جزئیات و ثبت سفارش، وارد سایت شوید:', 'omniseller-hub'), false);
        self::audit('template_settings_saved', 'template', 0);
        self::redirect('osh-templates', __('متن دعوت به خرید ذخیره شد.', 'omniseller-hub'));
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

    public static function pageGuide(): void
    {
        $sections = [
            [__('شروع سریع', 'omniseller-hub'), __('پس از نصب، از منوی OmniSeller Hub وارد داشبورد شوید. برای مدیریت محصولات، ووکامرس باید فعال باشد.', 'omniseller-hub'), [__('نصب', 'omniseller-hub'), __('فروشگاه', 'omniseller-hub')]],
            [__('قیمت‌گذاری گروهی', 'omniseller-hub'), __('در «محصولات و قیمت» دسته‌بندی و نوع تغییر را انتخاب کنید. ابتدا «پیش‌نمایش» بزنید و سپس «اعمال تغییرات». هر تغییر در تاریخچه ثبت می‌شود.', 'omniseller-hub'), [__('قیمت', 'omniseller-hub'), __('تخفیف', 'omniseller-hub')]],
            [__('موجودی', 'omniseller-hub'), __('با دکمه همگام‌سازی، موجودی ووکامرس به موجودی مرکزی منتقل می‌شود. ستون رزرو برای سفارش‌های در جریان است.', 'omniseller-hub'), [__('انبار', 'omniseller-hub'), __('موجودی', 'omniseller-hub')]],
            [__('اتصال تلگرام', 'omniseller-hub'), __('توکن ربات را از BotFather بگیرید، کانال مقصد را وارد کنید و «آزمایش اتصال و دسترسی کانال» را بزنید. این آزمایش دسترسی انتشار را بررسی می‌کند و پیام آزمایشی نمی‌فرستد. توکن رمزنگاری ذخیره می‌شود.', 'omniseller-hub'), [__('تلگرام', 'omniseller-hub'), __('کانال', 'omniseller-hub')]],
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

    /* ---------- queue ---------- */

    /** Persists a job and schedules it; returns 0 when it cannot be stored. */
    public static function enqueue(string $channel, string $action, array $payload = [], string $dedupeKey = '', int $excludeJobId = 0): int
    {
        global $wpdb;
        if ($channel === '' || $action === '') {
            return 0;
        }
        $table = self::table('jobs');
        $key = $dedupeKey !== '' ? substr($dedupeKey, 0, 191) : '';
        if ($key !== '') {
            $existing = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE active_dedupe_key = %s AND id <> %d ORDER BY id ASC LIMIT 1",
                $key,
                $excludeJobId
            ));
            if ($existing) {
                return $existing;
            }
        }
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $data = [
                'created_at' => current_time('mysql'),
                'channel_key' => $channel,
                'action' => $action,
                'payload' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
                'status' => 'pending',
                'attempts' => 0,
                'updated_at' => current_time('mysql'),
                'correlation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()),
                'actor_id' => get_current_user_id(),
                'dedupe_key' => $key
            ];
            $formats = ['%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s'];
            if ($key !== '') {
                $data['active_dedupe_key'] = $key;
                $formats[] = '%s';
            }
            $suppress = $wpdb->suppress_errors(true);
            $inserted = $wpdb->insert($table, $data, $formats);
            $wpdb->suppress_errors($suppress);
            if ($inserted) {
                $id = (int) $wpdb->insert_id;
                if (function_exists('as_enqueue_async_action')) {
                    as_enqueue_async_action('osh_process_job', [$id], 'omniseller-hub');
                } else {
                    self::processJob($id);
                }
                return $id;
            }
            if ($key === '') {
                return 0;
            }
            // The unique active key won a concurrent insert; return that job.
            $existing = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE active_dedupe_key = %s AND id <> %d ORDER BY id ASC LIMIT 1",
                $key,
                $excludeJobId
            ));
            if ($existing) {
                return $existing;
            }
            // It may have completed between the failed insert and this lookup; retry once.
        }
        return 0;
    }

    private static function scheduleJob(int $id, int $delay): void
    {
        $args = [$id];
        $when = time() + max(1, $delay);
        if (function_exists('as_schedule_single_action')) {
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('osh_process_job', $args, 'omniseller-hub')) {
                as_schedule_single_action($when, 'osh_process_job', $args, 'omniseller-hub');
            }
            return;
        }
        if (!wp_next_scheduled('osh_process_job', $args)) {
            wp_schedule_single_event($when, 'osh_process_job', $args);
        }
    }

    /**
     * Claims and executes exactly one job; a second worker cannot claim it.
     * Ambiguous network failures are never resent automatically.
     */
    public static function processJob(int $id): void
    {
        global $wpdb;
        $table = self::table('jobs');
        // Per-job advisory lock is connection-owned and always released in finally.
        // The row claim below is the durable TTL lease (stale after 900s via recoverJobs).
        $jobLock = OSH_DB::acquireLock('job_' . $id, max(0, (int) apply_filters('osh_job_lock_timeout', 5)));
        if ($jobLock === '') {
            return;
        }
        try {
            $now = current_time('mysql');
            $claimed = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET status = 'running', attempts = attempts + 1, updated_at = %s WHERE id = %d AND status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s)",
                $now,
                $id,
                $now
            ));
            if ($claimed !== 1) {
                return;
            }
            $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
            if (!$job) {
                return;
            }
            if ((string) $job->external_id !== '') {
                $wpdb->update($table, ['status' => 'done', 'active_dedupe_key' => null, 'next_attempt_at' => null, 'updated_at' => current_time('mysql')], ['id' => $id]);
                return;
            }
            $payload = json_decode((string) $job->payload, true) ?: [];
            $connector = OSH_Connector_Registry::get($job->channel_key);
            $actionCapability = match ($job->action) {
                'publish_product' => 'push_product',
                'sync_product', 'unpublish_product' => $job->action,
                default => '',
            };
            $result = ['ok' => false, 'error' => __('اقدام ناشناخته: ', 'omniseller-hub') . $job->channel_key . '/' . $job->action, 'retryable' => false];
            if ($connector && $actionCapability !== '' && in_array($actionCapability, $connector->capabilities(), true)) {
                $sendLock = OSH_DB::acquireLock('send_' . preg_replace('/[^a-z0-9_]/', '', (string) $job->channel_key), 20);
                if ($sendLock === '') {
                    $result = ['ok' => false, 'error' => __('ارسال این کانال مشغول است.', 'omniseller-hub'), 'retryable' => true, 'retry_after' => 30];
                } else {
                    try {
                        $result = $connector->deliver($job->action, $payload);
                    } finally {
                        OSH_DB::releaseLock($sendLock);
                    }
                }
            }
            $retry = false;
            $finalStatus = 'done';
            $productId = (int) ($payload['product_id'] ?? 0);
            if (!empty($result['ok'])) {
                $wpdb->update($table, [
                    'status' => 'done',
                    'error' => null,
                    'external_id' => (string) ($result['external_id'] ?? ''),
                    'active_dedupe_key' => null,
                    'next_attempt_at' => null,
                    'updated_at' => current_time('mysql')
                ], ['id' => $id]);
            } else {
                $max = max(1, (int) apply_filters('osh_job_max_attempts', 3));
                $ambiguous = !empty($result['ambiguous'])
                    || (int) ($result['http_status'] ?? 0) >= 500
                    || (bool) preg_match('/timed out|timeout|cURL error 28|cURL error 52|cURL error 56|empty reply|connection reset/i', (string) ($result['error'] ?? ''));
                $retry = !$ambiguous && !empty($result['retryable']) && (int) $job->attempts < $max;
                $backoff = array_values((array) apply_filters('osh_job_backoff', [60, 300, 900]));
                $delay = max(0, (int) ($result['retry_after'] ?? ($backoff[min(max(0, (int) $job->attempts - 1), count($backoff) - 1)] ?? 60)));
                $finalStatus = $retry ? 'pending' : ($ambiguous ? 'unknown' : 'failed');
                $update = [
                    'status' => $finalStatus,
                    'error' => mb_substr((string) ($result['error'] ?? __('خطای نامشخص', 'omniseller-hub')), 0, 300),
                    'next_attempt_at' => $retry ? wp_date('Y-m-d H:i:s', time() + $delay) : null,
                    'updated_at' => current_time('mysql')
                ];
                if ($finalStatus === 'failed') {
                    $update['active_dedupe_key'] = null;
                }
                $wpdb->update($table, $update, ['id' => $id]);
                if ($retry) {
                    self::scheduleJob($id, $delay);
                }
            }
            $stateProduct = $productId ? wc_get_product($productId) : null;
            $stateCapability = match ($job->action) {
                'publish_product' => 'push_product',
                'sync_product', 'unpublish_product' => $job->action,
                default => '',
            };
            if ($stateProduct && $connector && $stateCapability !== '' && in_array($stateCapability, $connector->capabilities(), true)) {
                if ($finalStatus === 'done') {
                    $resultState = (string) ($result['state'] ?? 'published');
                    if ($resultState === 'unpublished') {
                        OSH_Media::forgetRemoteIdentity($productId, (string) $job->channel_key);
                        OSH_Channel_State::record($productId, 0, $job->channel_key, 'unpublished', [
                            'remote_id' => '',
                            'remote_kind' => '',
                            'fingerprint' => OSH_Channel_State::fingerprint($stateProduct, $job->channel_key),
                            'error' => null
                        ]);
                    } else {
                        OSH_Channel_State::record($productId, 0, $job->channel_key, 'published', [
                            'remote_id' => (string) ($result['external_id'] ?? ''),
                            'remote_kind' => (string) ($result['remote_kind'] ?? ''),
                            'fingerprint' => (string) ($result['fingerprint'] ?? OSH_Channel_State::fingerprint($stateProduct, $job->channel_key)),
                            'error' => null
                        ]);
                        // A product change during the request leaves drift: queue one follow-up.
                        $fresh = OSH_Channel_State::get($productId, 0, $job->channel_key);
                        if ($fresh && OSH_Channel_State::drifted($fresh)) {
                            self::enqueue($job->channel_key, 'sync_product', ['product_id' => $productId], 'sync:' . $job->channel_key . ':' . $productId, $id);
                        }
                    }
                } elseif ($finalStatus === 'pending') {
                    OSH_Channel_State::record($productId, 0, $job->channel_key, 'queued', ['error' => (string) ($result['error'] ?? '')]);
                } elseif ($finalStatus === 'unknown') {
                    OSH_Channel_State::record($productId, 0, $job->channel_key, 'unknown', ['error' => (string) ($result['error'] ?? '')]);
                } else {
                    // A failed caption edit leaves the already-published remote
                    // message in place and stale: keep it published (with the error
                    // and the old fingerprint) so drift stays visible until the
                    // manager removes/re-publishes it.
                    $previousState = OSH_Channel_State::get($productId, 0, $job->channel_key);
                    if ($job->action === 'sync_product' && $previousState && $previousState->state === 'published' && (string) $previousState->remote_id !== '') {
                        OSH_Channel_State::record($productId, 0, $job->channel_key, 'published', ['error' => (string) ($result['error'] ?? '')]);
                    } else {
                        OSH_Channel_State::record($productId, 0, $job->channel_key, 'failed', ['error' => (string) ($result['error'] ?? '')]);
                    }
                }
            }
            self::audit('job_processed', 'job', $id, ['channel' => $job->channel_key, 'action' => $job->action, 'ok' => !empty($result['ok']), 'retry' => $retry, 'status' => $finalStatus, 'external_id' => $result['external_id'] ?? '']);
        } finally {
            OSH_DB::releaseLock($jobLock);
        }
    }

    /** Manual dead-letter retry after an operator has checked the channel. */
    public static function retryJob(int $id): array
    {
        global $wpdb;
        $table = self::table('jobs');
        $suppress = $wpdb->suppress_errors(true);
        $count = $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'pending', attempts = 0, next_attempt_at = NULL, error = NULL, active_dedupe_key = CASE WHEN dedupe_key = '' THEN NULL ELSE dedupe_key END, updated_at = %s WHERE id = %d AND status = 'failed'", current_time('mysql'), $id));
        $error = (string) $wpdb->last_error;
        $wpdb->suppress_errors($suppress);
        if (!$count) {
            if ($error !== '') {
                return ['ok' => false, 'error' => __('برای این آیتم کار فعال دیگری در صف است.', 'omniseller-hub')];
            }
            return ['ok' => false, 'error' => __('ارسال ناموفقی با این شناسه پیدا نشد.', 'omniseller-hub')];
        }
        self::scheduleJob($id, 1);
        return ['ok' => true, 'job' => $id];
    }

    public static function retryJobHandler(): void
    {
        self::guard('osh_nonce', 'osh_retry_job');
        $id = self::postInt('job_id', 0);
        $result = self::retryJob($id);
        self::audit('job_retried', 'job', $id, $result);
        self::redirect('osh-reports', empty($result['ok']) ? $result['error'] : __('ارسال برای تلاش مجدد در صف قرار گرفت.', 'omniseller-hub'), empty($result['ok']) ? 'error' : 'success');
    }

    /**
     * Resolves an ambiguous send from an operator's real channel check.
     * Unknown is never treated as failed or succeeded automatically.
     *
     * @return array{ok: bool, status?: string, error?: string}
     */
    public static function reconcileJob(int $id, string $outcome, string $remoteId = '', string $note = ''): array
    {
        global $wpdb;
        $table = self::table('jobs');
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        if (!$job || $job->status !== 'unknown') {
            return ['ok' => false, 'error' => __('فقط ارسال‌های نامشخص قابل تطبیق‌اند.', 'omniseller-hub')];
        }
        $sent = $outcome === 'sent';
        $updated = $wpdb->update($table, [
            'status' => $sent ? 'done' : 'failed',
            'error' => $sent ? null : __('تأیید دستی: ارسال نشد. ', 'omniseller-hub') . mb_substr($note, 0, 180),
            'external_id' => $sent ? substr($remoteId, 0, 190) : '',
            'active_dedupe_key' => null,
            'next_attempt_at' => null,
            'updated_at' => current_time('mysql')
        ], ['id' => $id, 'status' => 'unknown'], ['%s', '%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
        if ($updated !== 1) {
            return ['ok' => false, 'error' => __('ثبت تطبیق ناموفق بود.', 'omniseller-hub')];
        }
        $payload = json_decode((string) $job->payload, true) ?: [];
        $productId = (int) ($payload['product_id'] ?? 0);
        $product = $productId ? wc_get_product($productId) : null;
        if ($product) {
            OSH_Channel_State::record($productId, 0, $job->channel_key, $sent ? 'published' : 'failed', [
                'remote_id' => $sent ? $remoteId : '',
                'fingerprint' => OSH_Channel_State::fingerprint($product, (string) $job->channel_key),
                'error' => $sent ? null : __('تأیید دستی: ارسال نشد.', 'omniseller-hub')
            ]);
        }
        self::audit('job_reconciled', 'job', $id, ['outcome' => $sent ? 'sent' : 'not_sent', 'remote_id' => $remoteId, 'note' => $note]);
        return ['ok' => true, 'status' => $sent ? 'done' : 'failed'];
    }

    public static function reconcileJobHandler(): void
    {
        self::guard('osh_nonce', 'osh_reconcile_job');
        $id = self::postInt('job_id', 0);
        $outcome = self::postInput('outcome') === 'sent' ? 'sent' : 'not_sent';
        $remoteId = self::postText('remote_id');
        $note = self::postText('note');
        $result = self::reconcileJob($id, $outcome, $remoteId, $note);
        self::redirect('osh-sync', empty($result['ok']) ? ($result['error'] ?? __('تطبیق ناموفق بود.', 'omniseller-hub')) : __('نتیجه ارسال تطبیق داده شد.', 'omniseller-hub'), empty($result['ok']) ? 'error' : 'success');
    }

    /** Marks crashed workers as failed for manual review; never silently resends. */
    public static function recoverJobs(): int
    {
        global $wpdb;
        if (get_transient('osh_job_recover')) {
            return 0;
        }
        set_transient('osh_job_recover', 1, 5 * MINUTE_IN_SECONDS);
        $stale = wp_date('Y-m-d H:i:s', time() - 900);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE " . self::table('jobs') . " SET status = 'unknown', error = %s, next_attempt_at = NULL, updated_at = %s WHERE status = 'running' AND (updated_at IS NULL OR updated_at < %s)",
            __('کارگر ارسال قطع شد؛ وضعیت ارسال نامشخص است. با بررسی کانال تطبیق دهید.', 'omniseller-hub'),
            current_time('mysql'),
            $stale
        ));
        return (int) $updated;
    }

    public static function channelPrice(int $productId, string $channel, int $variationId = 0): ?float
    {
        $row = self::channelPriceRow($productId, $channel, $variationId);
        return $row === null ? null : (float) $row->price;
    }

    /** Full channel price row, including explicit ownership state. */
    public static function channelPriceRow(int $productId, string $channel, int $variationId = 0): ?object
    {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . self::table('channel_prices') . ' WHERE product_id = %d AND variation_id = %d AND channel_key = %s',
            $productId,
            $variationId,
            $channel
        )) ?: null;
    }

    /**
     * One-time legacy backfill for channel price ownership.
     * Explicit ownership wins; only blank legacy rows are classified.
     * Running campaign rows are matched from applied campaign history once,
     * remaining rule_id rows become rule-owned, and the rest manual.
     *
     * @return array{campaign:int,rule:int,manual:int}
     */
    public static function backfillChannelOwners(): array
    {
        global $wpdb;
        $prices = self::table('channel_prices');
        $history = self::table('price_history');
        $campaigns = self::table('campaigns');
        $cmpLike = $wpdb->esc_like('cmp_') . '%';
        $campaign = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$prices} cp
             INNER JOIN (
                SELECT h.product_id, h.variation_id, h.channel_key, h.rule_id, MAX(h.id) AS max_id
                FROM {$history} h
                INNER JOIN {$campaigns} c ON c.id = h.rule_id
                WHERE h.status = 'applied' AND h.batch_id LIKE %s AND c.status = 'running'
                GROUP BY h.product_id, h.variation_id, h.channel_key, h.rule_id
             ) latest ON latest.product_id = cp.product_id AND latest.variation_id = cp.variation_id AND latest.channel_key = cp.channel_key
             INNER JOIN {$history} h2 ON h2.id = latest.max_id
             SET cp.owner_type = 'campaign', cp.owner_id = cp.rule_id
             WHERE cp.owner_type = '' AND cp.rule_id > 0 AND cp.rule_id = latest.rule_id
               AND ABS(cp.price - h2.new_price) < 0.009",
            $cmpLike
        ));
        $rules = self::table('price_rules');
        $rule = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$prices} cp SET cp.owner_type = 'rule', cp.owner_id = cp.rule_id
             WHERE cp.owner_type = '' AND cp.rule_id > 0
               AND EXISTS (SELECT 1 FROM {$rules} r WHERE r.id = cp.rule_id AND r.channel_key = cp.channel_key)
               AND NOT EXISTS (
                   SELECT 1 FROM {$history} h
                   WHERE h.rule_id = cp.rule_id AND h.product_id = cp.product_id
                     AND h.variation_id = cp.variation_id AND h.channel_key = cp.channel_key
                     AND h.batch_id LIKE %s
               )",
            $cmpLike
        ));
        // Remaining rows have no explicit owner: stale campaign references and
        // deleted rules become manual so they are never mistaken for rule state.
        $manual = (int) $wpdb->query(
            "UPDATE {$prices} SET owner_type = 'manual', owner_id = 0, rule_id = 0 WHERE owner_type = ''"
        );
        return ['campaign' => $campaign, 'rule' => $rule, 'manual' => $manual];
    }

    /**
     * Current active channel rule price for a product/variation, used when a
     * campaign releases ownership and the price must be recalculated, not
     * restored to a possibly stale pre-campaign number.
     *
     * @return array{price:float,rule_id:int}|null
     */
    public static function channelRulePrice(int $productId, int $variationId, string $channel): ?array
    {
        global $wpdb;
        $rules = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table('price_rules') . ' WHERE active = 1 AND channel_key = %s ORDER BY priority DESC, id DESC',
            $channel
        ));
        if (!$rules) {
            return null;
        }
        $item = wc_get_product($variationId ?: $productId);
        if (!$item) {
            return null;
        }
        $base = (float) $item->get_regular_price();
        if ($base <= 0) {
            return null;
        }
        $categoryIds = wp_get_post_terms($productId, 'product_cat', ['fields' => 'ids']);
        if (is_wp_error($categoryIds)) {
            $categoryIds = [];
        }
        $winner = self::winningRule($rules, $channel, $productId, $categoryIds);
        if (!$winner) {
            return null;
        }
        $price = OSH_Pricing::compute($base, $winner->mode, (float) $winner->amount, (int) $winner->round_to);
        if ($price <= 0) {
            return null;
        }
        return ['price' => $price, 'rule_id' => (int) $winner->id];
    }

    /** Is a product really publishable to a channel (price exists and is valid)? */
    public static function canPublish(int $productId, string $channel, bool $checkTemplate = true): array
    {
        global $wpdb;
        $product = wc_get_product($productId);
        if (!$product) {
            return ['ok' => false, 'reason' => __('محصول وجود ندارد', 'omniseller-hub')];
        }
        if ($product->get_status() !== 'publish') {
            return ['ok' => false, 'reason' => __('محصول در وضعیت «', 'omniseller-hub') . $product->get_status() . __('» است و فقط محصول منتشرشده قابل انتشار است', 'omniseller-hub')];
        }
        if (!get_permalink($productId)) {
            return ['ok' => false, 'reason' => __('لینک مستقیم محصول معتبر نیست', 'omniseller-hub')];
        }
        if (!$product->is_in_stock()) {
            return ['ok' => false, 'reason' => __('محصول ناموجود است؛ ابتدا موجودی را ثبت کنید.', 'omniseller-hub')];
        }
        $channelState = OSH_Channel_State::get($productId, 0, $channel);
        if ($channelState && $channelState->state === 'blocked') {
            return ['ok' => false, 'reason' => __('انتشار در این کانال توسط قاعده خودکار مسدود شده است؛ قیمت‌ها حفظ شده‌اند.', 'omniseller-hub')];
        }
        $sellable = OSH_Allocations::physical($productId, 0);
        $share = OSH_Allocations::available($productId, 0, $channel);
        if ($share !== null && $share <= 0) {
            return ['ok' => false, 'reason' => __('سهم موجودی این کانال صفر است', 'omniseller-hub')];
        }
        if ($share !== null && ($sellable === null || $share > $sellable)) {
            return ['ok' => false, 'reason' => __('سهم این کانال از موجودی قابل فروش بیشتر است', 'omniseller-hub')];
        }
        if ($product->is_type('variable')) {
            $prices = $wpdb->get_col($wpdb->prepare(
                'SELECT price FROM ' . self::table('channel_prices') . ' WHERE product_id = %d AND variation_id > 0 AND channel_key = %s',
                $productId,
                $channel
            ));
            if (!$prices) {
                return ['ok' => false, 'reason' => __('هیچ تنوعی قیمت کانال ندارد', 'omniseller-hub')];
            }
            $invalid = array_filter($prices, static fn ($price) => (float) $price <= 0);
            if ($invalid) {
                return ['ok' => false, 'reason' => __('قیمت تنوع نامعتبر است', 'omniseller-hub')];
            }
            $variationShares = [];
            foreach ($wpdb->get_results($wpdb->prepare('SELECT variation_id, allocated FROM ' . self::table('channel_allocations') . ' WHERE product_id = %d AND variation_id > 0 AND channel_key = %s', $productId, $channel)) as $allocationRow) {
                $variationShares[(int) $allocationRow->variation_id] = (int) $allocationRow->allocated;
            }
            if ($variationShares || $share !== null) {
                $eligible = 0;
                $over = [];
                foreach ($product->get_children() as $variationId) {
                    // A variation row overrides the parent share; no row inherits it.
                    $effective = array_key_exists((int) $variationId, $variationShares) ? $variationShares[(int) $variationId] : $share;
                    if ($effective === null) {
                        $eligible++;
                        continue;
                    }
                    if ($effective <= 0) {
                        continue;
                    }
                    $variationSellable = OSH_Allocations::physical($productId, (int) $variationId);
                    if ($variationSellable === null || $effective > $variationSellable) {
                        $over[] = (int) $variationId;
                        continue;
                    }
                    $eligible++;
                }
                if (!$eligible) {
                    return ['ok' => false, 'reason' => __('سهم هیچ تنوعی برای این کانال باقی نمانده است', 'omniseller-hub')];
                }
                if ($over) {
                    return ['ok' => false, 'reason' => __('سهم تنوع ', 'omniseller-hub') . implode(__('، ', 'omniseller-hub'), $over) . __(' از موجودی قابل فروش بیشتر است', 'omniseller-hub')];
                }
            }
            $templateCheck = $checkTemplate ? self::templateCheck($product, $channel) : ['ok' => true];
            if (!$templateCheck['ok']) {
                return $templateCheck;
            }
            return ['ok' => true, 'reason' => sprintf(__('%d تنوع قیمت معتبر دارند', 'omniseller-hub'), count($prices))];
        }
        $price = self::channelPrice($productId, $channel);
        $resolved = OSH_Pricing::resolvePrice((float) $product->get_regular_price(), $price, null, true);
        if (!$resolved['publishable']) {
            return ['ok' => false, 'reason' => $price === null ? __('قیمت کانال تنظیم نشده است', 'omniseller-hub') : __('قیمت کانال نامعتبر است', 'omniseller-hub')];
        }
        $templateCheck = $checkTemplate ? self::templateCheck($product, $channel) : ['ok' => true];
        if (!$templateCheck['ok']) {
            return $templateCheck;
        }
        return ['ok' => true, 'reason' => __('آماده انتشار', 'omniseller-hub'), 'source' => $resolved['source']];
    }

    /** The rendered template must be valid and fit the real channel limit. */
    private static function templateCheck($product, string $channel): array
    {
        $render = OSH_Templates::renderForProduct($product, $channel);
        if (!empty($render['ok'])) {
            if (!preg_match('#https?://#iu', (string) $render['text'])) {
                return ['ok' => false, 'reason' => __('قالب پیام لینک مستقیم محصول ندارد؛ هر پیام باید به صفحه محصول وصل شود.', 'omniseller-hub')];
            }
            return ['ok' => true, 'reason' => __('قالب آماده است', 'omniseller-hub')];
        }
        $detail = (string) ($render['error'] ?? '');
        if ($detail === '' && !empty($render['warnings'])) {
            $detail = implode(' ', (array) $render['warnings']);
        }
        return ['ok' => false, 'reason' => __('قالب پیام معتبر نیست: ', 'omniseller-hub') . ($detail !== '' ? $detail : __('متن خالی است', 'omniseller-hub'))];
    }

    /**
     * Human-readable pre-publish checks. Warnings do not block; failures do.
     *
     * @return array<int, array{key:string, ok:bool, warning:bool, label:string}>
     */
    public static function readiness(int $productId, string $channel): array
    {
        $product = wc_get_product($productId);
        if (!$product) {
            return [['key' => 'product', 'ok' => false, 'warning' => false, 'label' => __('محصول پیدا نشد', 'omniseller-hub')]];
        }
        $price = self::channelPriceText($product, $channel);
        $render = OSH_Templates::renderForProduct($product, $channel);
        $media = is_array($render['media'] ?? null) ? $render['media'] : OSH_Media::mediaFor($product);
        $mode = (string) ($media['mode'] ?? 'text');
        $mediaLabel = match ($mode) {
            'video' => __('ویدیو محصول + کپشن', 'omniseller-hub'),
            'photo' => __('تصویر محصول (JPG/PNG/WebP) + کپشن', 'omniseller-hub'),
            default => __('بدون عکس یا ویدیوی قابل ارسال؛ پیام متنی ارسال می‌شود', 'omniseller-hub'),
        };
        $checks = [
            ['key' => 'status', 'ok' => $product->get_status() === 'publish', 'warning' => false, 'label' => __('وضعیت محصول: ', 'omniseller-hub') . $product->get_status()],
            ['key' => 'price', 'ok' => $price !== __('قیمت کانال تنظیم نشده', 'omniseller-hub'), 'warning' => false, 'label' => __('قیمت کانال: ', 'omniseller-hub') . $price],
            ['key' => 'stock', 'ok' => $product->is_in_stock(), 'warning' => false, 'label' => $product->is_in_stock() ? __('موجودی: موجود', 'omniseller-hub') : __('موجودی: ناموجود', 'omniseller-hub')],
            ['key' => 'link', 'ok' => (bool) get_permalink($productId), 'warning' => false, 'label' => __('لینک مستقیم محصول', 'omniseller-hub')],
            ['key' => 'image', 'ok' => $mode !== 'text', 'warning' => true, 'label' => __('رسانه پیام: ', 'omniseller-hub') . $mediaLabel],
        ];
        foreach ((array) ($media['warnings'] ?? []) as $mediaWarning) {
            $checks[] = ['key' => 'media_warning', 'ok' => false, 'warning' => true, 'label' => (string) $mediaWarning];
        }
        $checks[] = ['key' => 'template', 'ok' => !empty($render['ok']), 'warning' => false, 'label' => !empty($render['ok']) ? __('قالب پیام (', 'omniseller-hub') . $render['length'] . '/' . $render['limit'] . __(' کاراکتر · ', 'omniseller-hub') . OSH_Media::modeLabel($mode) . ')' : __('قالب پیام: ', 'omniseller-hub') . (string) ($render['error'] ?? implode(' ', (array) $render['warnings']))];
        $allocation = self::canPublish($productId, $channel);
        if (!$allocation['ok'] && $allocation['reason'] !== __('آماده انتشار', 'omniseller-hub')) {
            $checks[] = ['key' => 'publish', 'ok' => false, 'warning' => false, 'label' => $allocation['reason']];
        }
        return $checks;
    }

    /** Runs one bounded chunk for a durable task type. */
    public static function runTask(string $type, array $payload, int $cursor, int $limit): array
    {
        return match ($type) {
            'channel_rules' => self::taskChannelRules($payload, $cursor, $limit),
            'undo_channel' => self::taskUndoChannel($payload, $cursor, $limit),
            'undo_price' => self::taskUndoPrice($payload, $cursor, $limit),
            'campaign_sync' => self::taskCampaignSync($payload, $cursor, $limit),
            'automation_rule' => OSH_Automation::processRuleTask($payload, $cursor, $limit),
            'notification_drain' => OSH_Automation::processNotificationTask($payload, $cursor, $limit),
            default => ['done' => true, 'processed' => 0, 'success' => 0, 'failed' => 0, 'error' => __('نوع کار ناشناخته است', 'omniseller-hub')],
        };
    }

    /** Scheduled worker for generic durable tasks. */
    public static function processTaskHook($id): void
    {
        $id = is_string($id) ? $id : '';
        if ($id === '') {
            return;
        }
        $task = OSH_Tasks::get($id);
        if (!$task) {
            return;
        }
        if ((string) $task->type === 'automation_rule') {
            OSH_Automation::resumeTask($id);
            return;
        }
        OSH_Tasks::process($id);
    }

    /**
     * One keyset page of published products priced by active channel rules.
     * The cursor is the last processed product ID and is persisted by OSH_Tasks.
     */
    private static function taskChannelRules(array $payload, int $cursor, int $limit): array
    {
        global $wpdb;
        if (!self::wooActive()) {
            return ['done' => true, 'processed' => 0, 'success' => 0, 'failed' => 0, 'error' => __('ووکامرس فعال نیست', 'omniseller-hub')];
        }
        $batchId = (string) ($payload['batch_id'] ?? '');
        $dryRun = !empty($payload['dry_run']);
        $rules = $wpdb->get_results('SELECT * FROM ' . self::table('price_rules') . ' WHERE active = 1 ORDER BY priority DESC, id DESC') ?: [];
        $channels = array_values(array_unique(array_column($rules, 'channel_key')));
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND ID > %d ORDER BY ID ASC LIMIT %d",
            $cursor,
            max(1, min(200, $limit))
        )));
        $state = [
            'batch_id' => $batchId,
            'updated' => (int) ($payload['updated'] ?? 0),
            'skipped' => (int) ($payload['skipped'] ?? 0),
            'products' => (int) ($payload['products'] ?? 0),
            'rules' => count($rules),
            'truncated' => false,
        ];
        if (!$ids) {
            if (!$dryRun && empty($payload['finalized'])) {
                update_option('osh_last_channel_batch_id', $batchId, false);
                self::audit('channel_rules_applied', 'channel_price', 0, ['rules' => count($rules), 'updated' => $state['updated']]);
                $state['finalized'] = true;
            }
            return ['done' => true, 'processed' => 0, 'success' => 0, 'failed' => 0, 'cursor' => $cursor, 'state' => $state, 'total' => $state['products']];
        }
        $campaignOwned = [];
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $ownedRows = $wpdb->get_results($wpdb->prepare(
            "SELECT cp.product_id, cp.variation_id, cp.channel_key FROM " . self::table('channel_prices') . " cp
             INNER JOIN " . self::table('campaigns') . " c ON c.id = cp.owner_id
             WHERE cp.owner_type = 'campaign' AND c.status = 'running' AND cp.product_id IN ({$placeholders})",
            ...$ids
        )) ?: [];
        foreach ($ownedRows as $ownedRow) {
            $campaignOwned[(int) $ownedRow->product_id . ':' . (int) $ownedRow->variation_id . ':' . $ownedRow->channel_key] = true;
        }
        $rows = [];
        $updated = 0;
        $skipped = 0;
        $previewLimit = max(1, (int) apply_filters('osh_channel_preview_limit', 1000));
        foreach ($ids as $productId) {
            $product = wc_get_product($productId);
            if (!$product) {
                continue;
            }
            $targets = [];
            if ($product->is_type('variable')) {
                foreach ($product->get_children() as $variationId) {
                    $variation = wc_get_product($variationId);
                    if ($variation) {
                        $targets[] = [$variation, (int) $variationId, $product->get_name() . ' / ' . $variation->get_name()];
                    }
                }
            } else {
                $targets[] = [$product, 0, $product->get_name()];
            }
            $categoryIds = wp_get_post_terms($productId, 'product_cat', ['fields' => 'ids']);
            foreach ($targets as [$item, $variationId, $label]) {
                $base = (float) $item->get_regular_price();
                if ($base <= 0) {
                    continue;
                }
                foreach ($channels as $channel) {
                    $winner = self::winningRule($rules, $channel, $productId, $categoryIds);
                    if (!$winner) {
                        continue;
                    }
                    $price = OSH_Pricing::compute($base, $winner->mode, (float) $winner->amount, (int) $winner->round_to);
                    if ($price <= 0) {
                        continue;
                    }
                    $reason = sprintf(
                        __('قانون #%d (%s، اولویت %d)', 'omniseller-hub'),
                        $winner->id,
                        (int) $winner->product_id ? __('محصول', 'omniseller-hub') : ((int) $winner->category_id ? __('دسته‌بندی', 'omniseller-hub') : __('عمومی', 'omniseller-hub')),
                        $winner->priority
                    );
                    $owned = isset($campaignOwned[$productId . ':' . $variationId . ':' . $channel]);
                    if ($dryRun) {
                        if (count($rows) < $previewLimit) {
                            $rows[] = ['label' => $label, 'channel' => $channel, 'base' => $base, 'price' => $price, 'rule' => (int) $winner->id, 'reason' => $reason, 'skip' => $owned ? __('کمپین فعال مالک قیمت این کانال است', 'omniseller-hub') : ''];
                        } elseif (!$state['truncated']) {
                            $state['truncated'] = true;
                        }
                    }
                    if ($owned) {
                        $skipped++;
                        continue;
                    }
                    if (!$dryRun) {
                        $existingPrice = self::channelPrice($productId, $channel, $variationId);
                        if ($existingPrice !== null && abs($existingPrice - $price) < 0.009) {
                            $existingRow = self::channelPriceRow($productId, $channel, $variationId);
                            if (!$existingRow || $existingRow->owner_type !== 'rule' || (int) $existingRow->owner_id !== (int) $winner->id) {
                                $wpdb->update(
                                    self::table('channel_prices'),
                                    ['owner_type' => 'rule', 'owner_id' => (int) $winner->id, 'rule_id' => (int) $winner->id, 'updated_at' => current_time('mysql')],
                                    ['product_id' => $productId, 'variation_id' => $variationId, 'channel_key' => $channel]
                                );
                            }
                            continue;
                        }
                        $wpdb->replace(self::table('channel_prices'), [
                            'product_id' => $productId,
                            'variation_id' => $variationId,
                            'channel_key' => $channel,
                            'price' => $price,
                            'rule_id' => (int) $winner->id,
                            'owner_type' => 'rule',
                            'owner_id' => (int) $winner->id,
                            'updated_at' => current_time('mysql')
                        ]);
                        $wpdb->insert(self::table('price_history'), [
                            'batch_id' => $batchId,
                            'created_at' => current_time('mysql'),
                            'user_id' => get_current_user_id(),
                            'channel_key' => $channel,
                            'rule_id' => (int) $winner->id,
                            'product_id' => $productId,
                            'variation_id' => $variationId,
                            'old_price' => $existingPrice ?? 0,
                            'new_price' => $price,
                            'status' => 'applied'
                        ], ['%s', '%s', '%d', '%s', '%d', '%d', '%d', '%f', '%f', '%s']);
                        $updated++;
                    }
                }
            }
        }
        $state['updated'] += $updated;
        $state['skipped'] += $skipped;
        $state['products'] += count($ids);
        $done = count($ids) < max(1, min(200, $limit));
        if (!empty($payload['max_products']) && $state['products'] >= (int) $payload['max_products']) {
            $done = true;
        }
        if ($done && !$dryRun && empty($payload['finalized'])) {
            update_option('osh_last_channel_batch_id', $batchId, false);
            self::audit('channel_rules_applied', 'channel_price', 0, ['rules' => count($rules), 'updated' => $state['updated']]);
            $state['finalized'] = true;
        }
        return [
            'done' => $done,
            'cursor' => (int) end($ids),
            'processed' => count($ids),
            'success' => $updated,
            'failed' => $skipped,
            'state' => $state,
            'delta' => ['updated' => $updated, 'skipped' => $skipped, 'products' => count($ids), 'rules' => count($rules), 'rows' => $rows],
            'total' => $state['products'],
        ];
    }

    /** One descending keyset page of a channel-price batch undo. */
    private static function taskUndoChannel(array $payload, int $cursor, int $limit): array
    {
        global $wpdb;
        $batchId = (string) ($payload['batch_id'] ?? '');
        $history = self::table('price_history');
        $prices = self::table('channel_prices');
        $limit = max(1, min(200, $limit));
        $total = isset($payload['total']) ? (int) $payload['total'] : null;
        if ($total === null) {
            $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$history} WHERE batch_id = %s AND status = 'applied'", $batchId));
        }
        $sql = "SELECT * FROM {$history} WHERE batch_id = %s AND status = 'applied'";
        $args = [$batchId];
        if ($cursor > 0) {
            $sql .= ' AND id < %d';
            $args[] = $cursor;
        }
        $sql .= ' ORDER BY id DESC LIMIT %d';
        $args[] = $limit;
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args)) ?: [];
        $restored = 0;
        $skipped = 0;
        $lastId = $cursor;
        $priceMap = [];
        if ($rows) {
            $productIds = array_values(array_unique(array_map(static fn ($row) => (int) $row->product_id, $rows)));
            $channels = array_values(array_unique(array_map(static fn ($row) => (string) $row->channel_key, $rows)));
            $productPlaceholders = implode(',', array_fill(0, count($productIds), '%d'));
            $channelPlaceholders = implode(',', array_fill(0, count($channels), '%s'));
            $currentRows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$prices} WHERE product_id IN ({$productPlaceholders}) AND channel_key IN ({$channelPlaceholders})",
                ...array_merge($productIds, $channels)
            )) ?: [];
            foreach ($currentRows as $currentRow) {
                $priceMap[(int) $currentRow->product_id . ':' . (int) $currentRow->variation_id . ':' . $currentRow->channel_key] = $currentRow;
            }
        }
        $skippedIds = [];
        $restoredIds = [];
        foreach ($rows as $row) {
            $lastId = (int) $row->id;
            $currentRow = $priceMap[(int) $row->product_id . ':' . (int) $row->variation_id . ':' . $row->channel_key] ?? null;
            $current = $currentRow === null ? null : (float) $currentRow->price;
            if ($current === null || abs($current - (float) $row->new_price) > 0.009 || ($currentRow && $currentRow->owner_type === 'campaign')) {
                $skipped++;
                $skippedIds[] = (int) $row->id;
                continue;
            }
            if ((float) $row->old_price > 0) {
                $wpdb->replace($prices, [
                    'product_id' => (int) $row->product_id,
                    'variation_id' => (int) $row->variation_id,
                    'channel_key' => $row->channel_key,
                    'price' => (float) $row->old_price,
                    'rule_id' => 0,
                    'owner_type' => 'manual',
                    'owner_id' => 0,
                    'updated_at' => current_time('mysql')
                ]);
                $priceMap[(int) $row->product_id . ':' . (int) $row->variation_id . ':' . $row->channel_key] = (object) ['price' => (float) $row->old_price, 'owner_type' => 'manual'];
            } else {
                $wpdb->delete($prices, ['product_id' => (int) $row->product_id, 'variation_id' => (int) $row->variation_id, 'channel_key' => $row->channel_key]);
                unset($priceMap[(int) $row->product_id . ':' . (int) $row->variation_id . ':' . $row->channel_key]);
            }
            $restored++;
            $restoredIds[] = (int) $row->id;
        }
        foreach (['skipped' => $skippedIds, 'undone' => $restoredIds] as $newStatus => $ids) {
            if (!$ids) {
                continue;
            }
            $idPlaceholders = implode(',', array_fill(0, count($ids), '%d'));
            $wpdb->query($wpdb->prepare("UPDATE {$history} SET status = %s WHERE id IN ({$idPlaceholders})", $newStatus, ...$ids));
        }
        $done = count($rows) < $limit;
        $state = [
            'batch_id' => $batchId,
            'total' => $total,
            'restored' => (int) ($payload['restored'] ?? 0) + $restored,
            'skipped' => (int) ($payload['skipped'] ?? 0) + $skipped,
        ];
        return [
            'done' => $done,
            'cursor' => $lastId,
            'processed' => count($rows),
            'success' => $restored,
            'failed' => $skipped,
            'state' => $state,
            'delta' => ['restored' => $restored, 'skipped' => $skipped, 'total' => $total],
            'total' => $total,
        ];
    }

    /** One descending keyset page of a WooCommerce regular-price batch undo. */
    private static function taskUndoPrice(array $payload, int $cursor, int $limit): array
    {
        global $wpdb;
        $batchId = (string) ($payload['batch_id'] ?? '');
        $history = self::table('price_history');
        $limit = max(1, min(200, $limit));
        $total = isset($payload['total']) ? (int) $payload['total'] : null;
        if ($total === null) {
            $total = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$history} WHERE batch_id = %s AND status = 'applied'", $batchId));
        }
        $sql = "SELECT * FROM {$history} WHERE batch_id = %s AND status = 'applied'";
        $args = [$batchId];
        if ($cursor > 0) {
            $sql .= ' AND id < %d';
            $args[] = $cursor;
        }
        $sql .= ' ORDER BY id DESC LIMIT %d';
        $args[] = $limit;
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$args)) ?: [];
        $restored = 0;
        $skipped = 0;
        $lastId = $cursor;
        foreach ($rows as $row) {
            $lastId = (int) $row->id;
            $item = (int) $row->variation_id ? wc_get_product((int) $row->variation_id) : wc_get_product((int) $row->product_id);
            if (!$item) {
                $wpdb->update($history, ['status' => 'missing'], ['id' => (int) $row->id], ['%s'], ['%d']);
                $skipped++;
                continue;
            }
            $current = (float) $item->get_regular_price();
            if (abs($current - (float) $row->new_price) > 0.009) {
                $wpdb->update($history, ['status' => 'skipped'], ['id' => (int) $row->id], ['%s'], ['%d']);
                $skipped++;
                continue;
            }
            $item->set_regular_price((string) $row->old_price);
            $item->save();
            $wpdb->update($history, ['status' => 'undone'], ['id' => (int) $row->id], ['%s'], ['%d']);
            $restored++;
        }
        $done = count($rows) < $limit;
        $state = [
            'batch_id' => $batchId,
            'total' => $total,
            'restored' => (int) ($payload['restored'] ?? 0) + $restored,
            'skipped' => (int) ($payload['skipped'] ?? 0) + $skipped,
        ];
        return [
            'done' => $done,
            'cursor' => $lastId,
            'processed' => count($rows),
            'success' => $restored,
            'failed' => $skipped,
            'state' => $state,
            'delta' => ['restored' => $restored, 'skipped' => $skipped, 'total' => $total],
            'total' => $total,
        ];
    }

    /**
     * Queues channel sync jobs for one campaign in keyset pages. Explicit
     * campaign selections are processed first, then category products.
     */
    private static function taskCampaignSync(array $payload, int $cursor, int $limit): array
    {
        global $wpdb;
        $campaignId = (int) ($payload['campaign_id'] ?? 0);
        $phase = (string) ($payload['phase'] ?? 'explicit');
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return ['done' => true, 'processed' => 0, 'success' => 0, 'failed' => 0, 'state' => ['phase' => 'done']];
        }
        $limit = max(1, min(200, $limit));
        $queued = 0;
        if ($phase === 'explicit') {
            $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                'SELECT DISTINCT product_id FROM ' . self::table('campaign_products') . ' WHERE campaign_id = %d AND product_id > %d ORDER BY product_id ASC LIMIT %d',
                $campaignId,
                $cursor,
                $limit
            )));
            foreach ($ids as $productId) {
                self::queueChannelSync($productId);
                $queued++;
            }
            $done = count($ids) < $limit;
            if ($done) {
                if ((int) $campaign->category_id > 0) {
                    return ['done' => false, 'cursor' => 0, 'processed' => count($ids), 'success' => $queued, 'failed' => 0, 'state' => ['phase' => 'category', 'queued' => (int) ($payload['queued'] ?? 0) + $queued], 'delta' => ['queued' => $queued]];
                }
                return ['done' => true, 'cursor' => 0, 'processed' => count($ids), 'success' => $queued, 'failed' => 0, 'state' => ['phase' => 'done', 'queued' => (int) ($payload['queued'] ?? 0) + $queued], 'delta' => ['queued' => $queued]];
            }
            return ['done' => false, 'cursor' => (int) end($ids), 'processed' => count($ids), 'success' => $queued, 'failed' => 0, 'state' => ['phase' => 'explicit', 'queued' => (int) ($payload['queued'] ?? 0) + $queued], 'delta' => ['queued' => $queued]];
        }
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
             INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
             WHERE p.post_type = 'product' AND p.post_status = 'publish'
               AND tt.taxonomy = 'product_cat' AND tt.term_id = %d AND p.ID > %d
             ORDER BY p.ID ASC LIMIT %d",
            (int) $campaign->category_id,
            $cursor,
            $limit
        )));
        foreach ($ids as $productId) {
            self::queueChannelSync($productId);
            $queued++;
        }
        $done = count($ids) < $limit;
        return [
            'done' => $done,
            'cursor' => $done ? 0 : (int) end($ids),
            'processed' => count($ids),
            'success' => $queued,
            'failed' => 0,
            'state' => ['phase' => $done ? 'done' : 'category', 'queued' => (int) ($payload['queued'] ?? 0) + $queued],
            'delta' => ['queued' => $queued],
        ];
    }

    /**
     * Recomputes channel prices with predictable rule precedence:
     * product rule > category rule > general rule, then priority desc, then id desc.
     * Variations are priced independently from their parent.
     */
    public static function applyChannelRules(bool $dryRun = false, int $limit = 0): array
    {
        global $wpdb;
        if (!self::wooActive()) {
            return ['rules' => 0, 'updated' => 0, 'rows' => [], 'error' => __('ووکامرس فعال نیست', 'omniseller-hub')];
        }
        $ruleCount = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('price_rules') . ' WHERE active = 1');
        $batchId = 'ch_' . gmdate('YmdHis') . '_' . wp_generate_password(4, false);
        // Product loads are keyset-paged in bounded chunks; catalog APIs keep 'paginate' => true.
        if ($dryRun) {
            $rows = [];
            $skipped = 0;
            $products = 0;
            $cursor = 0;
            $payload = ['batch_id' => $batchId, 'dry_run' => true, 'updated' => 0, 'skipped' => 0, 'products' => 0];
            $previewLimit = max(1, (int) apply_filters('osh_channel_preview_limit', 1000));
            $maxPages = max(1, (int) apply_filters('osh_channel_max_pages', 1000));
            $pages = 0;
            do {
                $chunk = self::taskChannelRules($payload, $cursor, 100);
                $pages++;
                $rows = array_merge($rows, (array) ($chunk['delta']['rows'] ?? []));
                $skipped += (int) ($chunk['delta']['skipped'] ?? 0);
                $products += (int) ($chunk['delta']['products'] ?? 0);
                $cursor = (int) ($chunk['cursor'] ?? 0);
                $payload['skipped'] = $skipped;
                $payload['products'] = $products;
                if ($limit > 0 && count($rows) >= $limit) {
                    $rows = array_slice($rows, 0, $limit);
                    break;
                }
            } while (empty($chunk['done']) && count($rows) < $previewLimit && $pages < $maxPages);
            if (count($rows) >= $previewLimit) {
                $rows = array_slice($rows, 0, $previewLimit);
            }
            return ['rules' => $ruleCount, 'updated' => 0, 'skipped' => $skipped, 'rows' => $rows, 'batchId' => $batchId];
        }
        $payload = ['batch_id' => $batchId, 'dry_run' => false, 'updated' => 0, 'skipped' => 0, 'products' => 0];
        if ($limit > 0) {
            $payload['max_products'] = $limit;
        }
        $taskId = OSH_Tasks::enqueue('channel_rules', $payload, 0);
        if ($taskId === '') {
            return ['rules' => $ruleCount, 'updated' => 0, 'skipped' => 0, 'rows' => [], 'batchId' => $batchId, 'error' => __('ثبت کار پس‌زمینه ناموفق بود.', 'omniseller-hub')];
        }
        $drain = OSH_Tasks::drain($taskId, 10000, 100);
        $task = OSH_Tasks::get($taskId);
        $state = $task ? (json_decode((string) $task->payload, true) ?: []) : [];
        return [
            'rules' => $ruleCount,
            'updated' => (int) ($state['updated'] ?? 0),
            'skipped' => (int) ($state['skipped'] ?? 0),
            'rows' => [],
            'batchId' => $batchId,
        ];
    }

    /** Highest specificity rule that matches a channel, product and its categories. */
    private static function winningRule(array $rules, string $channel, int $productId, array $categoryIds): ?object
    {
        $matched = [];
        foreach ($rules as $rule) {
            if ($rule->channel_key !== $channel) {
                continue;
            }
            if ((int) $rule->category_id && !in_array((int) $rule->category_id, array_map('intval', $categoryIds), true)) {
                continue;
            }
            if ((int) $rule->product_id && (int) $rule->product_id !== $productId) {
                continue;
            }
            $matched[] = $rule;
        }
        $winner = OSH_Pricing::bestRule(array_map(static fn ($rule) => [
            'id' => (int) $rule->id,
            'product_id' => (int) $rule->product_id,
            'category_id' => (int) $rule->category_id,
            'priority' => (int) $rule->priority,
        ], $matched));
        return $winner === null ? null : $matched[$winner];
    }

    /** Rendered publication text for a product using the configured template. */
    public static function channelCaption($product, string $channel, int $templateId = 0, string $override = ''): string
    {
        if (!$product instanceof WC_Product) {
            return '';
        }
        $render = OSH_Templates::renderForProduct($product, $channel, $templateId, $override);
        return (string) ($render['text'] ?? '');
    }

    /** Backward-compatible Telegram caption. */
    public static function telegramCaption($product): string
    {
        return self::channelCaption($product, 'telegram');
    }

    /** Restores one channel-price batch, never overwriting newer changes. */
    public static function undoChannelBatch(string $batchId): array
    {
        $taskId = OSH_Tasks::enqueue('undo_channel', ['batch_id' => $batchId], 0);
        if ($taskId === '') {
            return ['batch' => $batchId, 'restored' => 0, 'skipped' => 0, 'total' => 0, 'error' => __('ثبت کار بازگردانی ناموفق بود.', 'omniseller-hub')];
        }
        OSH_Tasks::drain($taskId, 10000, 100);
        $task = OSH_Tasks::get($taskId);
        $state = $task ? (json_decode((string) $task->payload, true) ?: []) : [];
        return [
            'batch' => $batchId,
            'restored' => (int) ($state['restored'] ?? 0),
            'skipped' => (int) ($state['skipped'] ?? 0),
            'total' => (int) ($state['total'] ?? 0),
        ];
    }

    public static function undoChannelPricesHandler(): void
    {
        self::guard('osh_nonce', 'osh_undo_channel_prices');
        $batchId = (string) get_option('osh_last_channel_batch_id', '');
        if ($batchId === '') {
            self::redirect('osh-pricing', __('دسته‌ای برای بازگردانی وجود ندارد.', 'omniseller-hub'), 'error');
        }
        $result = self::undoChannelBatch($batchId);
        delete_option('osh_last_channel_batch_id');
        self::audit('channel_prices_undone', 'channel_price', 0, $result);
        self::redirect('osh-pricing', sprintf(__('بازگردانی کانال: %d مورد برگشت، %d مورد رد شد.', 'omniseller-hub'), $result['restored'], $result['skipped']));
    }

    /** Final channel price text. Never falls back to the WooCommerce price. */
    public static function channelPriceText($product, string $channel): string
    {
        global $wpdb;
        $format = static fn ($value) => html_entity_decode(wp_strip_all_tags(wc_price($value)), ENT_QUOTES, 'UTF-8');
        if ($product->is_type('variable')) {
            $prices = $wpdb->get_col($wpdb->prepare(
                'SELECT price FROM ' . self::table('channel_prices') . ' WHERE product_id = %d AND variation_id > 0 AND channel_key = %s ORDER BY price',
                $product->get_id(),
                $channel
            ));
            if (!$prices) {
                return __('قیمت کانال تنظیم نشده', 'omniseller-hub');
            }
            $min = (float) min($prices);
            $max = (float) max($prices);
            return $min === $max ? $format($min) : $format($min) . __(' تا ', 'omniseller-hub') . $format($max);
        }
        $price = self::channelPrice($product->get_id(), $channel);
        if ($price === null || $price <= 0) {
            return __('قیمت کانال تنظیم نشده', 'omniseller-hub');
        }
        return $format($price);
    }

    public static function previewTelegram(): void
    {
        self::previewMessaging('telegram');
    }

    public static function previewBale(): void
    {
        self::previewMessaging('bale');
    }

    private static function previewMessaging(string $key): void
    {
        self::guard('osh_nonce', 'osh_preview_' . $key);
        $product = wc_get_product(self::postInt('product_id', 0));
        if (!$product) {
            self::redirect('osh-channels', __('محصول انتخاب‌شده پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $templateId = self::postAbsint('template_id', 0);
        $render = OSH_Templates::renderForProduct($product, $key, $templateId);
        $checks = self::readiness($product->get_id(), $key);
        $ready = !empty($render['ok']);
        foreach ($checks as $check) {
            if (empty($check['ok']) && empty($check['warning'])) {
                $ready = false;
            }
        }
        $previewMedia = is_array($render['media'] ?? null) ? $render['media'] : OSH_Media::mediaFor($product);
        $previewMode = (string) ($render['mode'] ?? 'text');
        set_transient('osh_' . $key . '_preview_' . get_current_user_id(), [
            'id' => $product->get_id(),
            'name' => $product->get_name(),
            'caption' => (string) ($render['text'] ?? ''),
            'image' => $previewMode === 'photo' && !empty($previewMedia['photo']['ok']) ? (string) $previewMedia['photo']['url'] : '',
            'video' => $previewMode === 'video' && !empty($previewMedia['video']['ok']) ? (string) $previewMedia['video']['url'] : '',
            'template_id' => $templateId,
            'mode' => $previewMode,
            'length' => (int) ($render['length'] ?? 0),
            'limit' => (int) ($render['limit'] ?? OSH_Templates::CAPTION_LIMIT),
            'warnings' => (array) ($render['warnings'] ?? []),
            'omitted' => (array) ($render['omitted'] ?? []),
            'error' => (string) ($render['error'] ?? ''),
            'checks' => $checks,
            'ready' => $ready,
        ], 10 * MINUTE_IN_SECONDS);
        self::redirect('osh-channels', $ready ? __('پیش‌نمایش پیام آماده است.', 'omniseller-hub') : __('پیش‌نمایش آماده است، اما چند مورد باید اصلاح شود.', 'omniseller-hub'));
    }

    /* ---------- handlers ---------- */

    public static function saveTelegram(): void
    {
        self::saveMessagingChannel('telegram');
    }

    public static function saveBale(): void
    {
        self::saveMessagingChannel('bale');
    }

    private static function saveMessagingChannel(string $key): void
    {
        $connector = OSH_Connector_Registry::get($key);
        self::guard('osh_nonce', 'osh_save_' . $key);
        $existing = self::channel($key);
        $settings = $existing ? (json_decode((string) $existing->settings, true) ?: []) : [];
        $token = self::postText('token');
        if ($token !== '') {
            $settings['token'] = self::encrypt($token);
        }
        $settings['chat_id'] = self::postText('chat_id');
        $stockAction = self::postKey('stock_action', 'update');
        $settings['stock_action'] = in_array($stockAction, ['update', 'unpublish'], true) ? $stockAction : 'update';
        // A changed token or destination invalidates earlier verification proof.
        delete_option('osh_' . $key . '_verification');
        self::updateChannel($key, $settings, !empty($settings['token']) ? 'active' : 'inactive');
        self::audit($key . '_saved', 'channel', 0, ['has_token' => !empty($settings['token']), 'chat_id' => $settings['chat_id'], 'stock_action' => $settings['stock_action']]);
        self::redirect('osh-channels', __('تنظیمات ', 'omniseller-hub') . ($connector ? $connector->label() : $key) . __(' ذخیره شد.', 'omniseller-hub'));
    }

    public static function testTelegram(): void
    {
        self::testMessagingChannel('telegram');
    }

    public static function testBale(): void
    {
        self::testMessagingChannel('bale');
    }

    private static function testMessagingChannel(string $key): void
    {
        self::guard('osh_nonce', 'osh_test_' . $key);
        $connector = OSH_Connector_Registry::get($key);
        $label = $connector ? $connector->label() : $key;
        $result = $connector ? $connector->test() : ['ok' => false, 'error' => __('کانکتور ', 'omniseller-hub') . $label . __(' ثبت نشده است.', 'omniseller-hub')];
        $ok = !empty($result['ok']);
        self::audit($key . '_test', 'channel', 0, ['ok' => $ok, 'detail' => $ok ? ($result['detail'] ?? '') : ($result['error'] ?? '')]);
        self::redirect('osh-channels', $ok ? ($result['detail'] ?? __('اتصال ', 'omniseller-hub') . $label . __(' تأیید شد.', 'omniseller-hub')) : __('اتصال ', 'omniseller-hub') . $label . __(' ناموفق: ', 'omniseller-hub') . ($result['error'] ?? __('خطای نامشخص', 'omniseller-hub')), $ok ? 'success' : 'error');
    }

    /** Cancels a queued job; an in-flight request is never claimed as stopped. */
    public static function cancelJob(int $id): bool
    {
        global $wpdb;
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE " . self::table('jobs') . " SET status = 'cancelled', active_dedupe_key = NULL, next_attempt_at = NULL, updated_at = %s WHERE id = %d AND status = 'pending'",
            current_time('mysql'),
            $id
        ));
        if ($updated === 1) {
            if (function_exists('as_unschedule_action')) {
                as_unschedule_action('osh_process_job', [$id], 'omniseller-hub');
            }
            wp_clear_scheduled_hook('osh_process_job', [$id]);
        }
        return $updated === 1;
    }

    /** A deleted product must not leave channel state or queued syncs behind. */
    public static function forgetProductOperations(int $postId): void
    {
        $post = get_post($postId);
        if (!$post || !in_array($post->post_type, ['product', 'product_variation'], true)) {
            return;
        }
        global $wpdb;
        $parentId = $post->post_type === 'product_variation' ? (int) $post->post_parent : $postId;
        if ($post->post_type === 'product_variation') {
            $wpdb->delete(self::table('channel_product_state'), ['product_id' => $parentId, 'variation_id' => $postId]);
            self::queueChannelSync($parentId);
            return;
        }
        // Remove published posts before the product row disappears; the job
        // carries the stored remote id so it does not need the product later.
        foreach (self::messagingChannelKeys() as $channelKey) {
            $state = OSH_Channel_State::get($parentId, 0, $channelKey);
            if ($state && (string) $state->remote_id !== '') {
                self::enqueue($channelKey, 'unpublish_product', [
                    'product_id' => $parentId,
                    'remote_id' => (string) $state->remote_id,
                ], 'unpublish:' . $channelKey . ':' . $parentId);
            }
        }
        $wpdb->delete(self::table('channel_product_state'), ['product_id' => $parentId]);
        foreach (self::messagingChannelKeys() as $channelKey) {
            foreach (['sync:' . $channelKey . ':' . $parentId, 'publish:' . $channelKey . ':' . $parentId] as $dedupeKey) {
                foreach ($wpdb->get_col($wpdb->prepare("SELECT id FROM " . self::table('jobs') . " WHERE dedupe_key = %s AND status = 'pending'", $dedupeKey)) as $jobId) {
                    self::cancelJob((int) $jobId);
                }
            }
        }
    }

    /** @return string[] */
    private static function messagingChannelKeys(): array
    {
        return ['telegram', 'bale'];
    }

    /**
     * A saved product that already has a published messenger post gets one
     * deduplicated sync job per messenger. Pending publishes win over syncs.
     */
    public static function queueChannelSync(int $productId): void
    {
        $product = wc_get_product($productId);
        if (!$product) {
            return;
        }
        $parentId = $product->is_type('variation') ? (int) $product->get_parent_id() : (int) $product->get_id();
        global $wpdb;
        foreach (self::messagingChannelKeys() as $channelKey) {
            $state = OSH_Channel_State::get($parentId, 0, $channelKey);
            if (!$state || $state->state !== 'published') {
                continue;
            }
            $publishing = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM " . self::table('jobs') . " WHERE dedupe_key = %s AND status IN ('pending','running')",
                'publish:' . $channelKey . ':' . $parentId
            ));
            if ($publishing) {
                continue;
            }
            self::enqueue($channelKey, 'sync_product', ['product_id' => $parentId], 'sync:' . $channelKey . ':' . $parentId);
        }
    }

    /**
     * Campaign price changes happen outside the normal product-save hook, so
     * every affected published product needs an explicit messenger sync.
     */
    public static function queueCampaignChannelSync(int $campaignId): void
    {
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('campaigns') . ' WHERE id = %d', $campaignId));
        if (!$campaign) {
            return;
        }
        // Enqueue only: the sync worker runs outside the campaign engine lock.
        if (OSH_Tasks::findActive('campaign_sync', '"campaign_id":' . (int) $campaignId . ',') !== null) {
            return;
        }
        OSH_Tasks::enqueue('campaign_sync', ['campaign_id' => (int) $campaignId, 'phase' => 'explicit', 'queued' => 0], 0);
    }

    public static function publishTelegram(): void
    {
        self::publishMessagingChannel('telegram');
    }

    public static function publishBale(): void
    {
        self::publishMessagingChannel('bale');
    }

    private static function publishMessagingChannel(string $key): void
    {
        self::guard('osh_nonce', 'osh_publish_' . $key);
        $connector = OSH_Connector_Registry::get($key);
        $label = $connector ? $connector->label() : $key;
        $status = $connector ? $connector->status() : ['configured' => false];
        $product = wc_get_product(self::postInt('product_id', 0));
        if (empty($status['configured'])) {
            self::redirect('osh-channels', __('توکن یا کانال مقصد ', 'omniseller-hub') . $label . __(' تنظیم نشده است (غیرفعال).', 'omniseller-hub'), 'error');
        }
        if (!$product) {
            self::redirect('osh-channels', __('محصولی برای انتشار پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $templateId = self::postAbsint('template_id', 0);
        $caption = OSH_Templates::sanitizeBody(self::postInput('caption'));
        if ($caption !== '' && !preg_match('#https?://#iu', $caption)) {
            self::redirect('osh-channels', __('متن نهایی لینک خرید ندارد؛ انتشار متوقف شد.', 'omniseller-hub'), 'error');
        }
        $check = self::canPublish($product->get_id(), $key, $caption === '');
        if (!$check['ok']) {
            self::redirect('osh-channels', __('انتشار انجام نشد: ', 'omniseller-hub') . $check['reason'], 'error');
        }
        if ($caption !== '') {
            $rendered = OSH_Templates::renderForProduct($product, $key, $templateId, $caption);
            if (empty($rendered['ok'])) {
                self::redirect('osh-channels', __('انتشار انجام نشد: ', 'omniseller-hub') . (string) ($rendered['error'] ?? __('متن نهایی معتبر نیست.', 'omniseller-hub')), 'error');
            }
        }
        if (self::postBool('save_override') && $caption !== '') {
            update_post_meta($product->get_id(), '_osh_caption_' . $key, $caption);
        } elseif (self::postHas('save_override')) {
            // Unchecked means "this text is for this send only"; revert to the template.
            delete_post_meta($product->get_id(), '_osh_caption_' . $key);
        }
        if ($templateId > 0) {
            update_post_meta($product->get_id(), '_osh_template_' . $key, $templateId);
        } elseif (self::postHas('template_id')) {
            delete_post_meta($product->get_id(), '_osh_template_' . $key);
        }
        $payload = ['product_id' => $product->get_id(), 'template_id' => $templateId];
        if ($caption !== '') {
            $payload['caption'] = $caption;
        }
        $jobId = self::enqueue($key, 'publish_product', $payload, 'publish:' . $key . ':' . $product->get_id());
        OSH_Channel_State::record($product->get_id(), 0, $key, 'queued', ['fingerprint' => OSH_Channel_State::fingerprint($product, $key)]);
        self::audit($key . '_publish_queued', 'product', $product->get_id(), ['job' => $jobId, 'template_id' => $templateId, 'manual_caption' => $caption !== '']);
        self::redirect('osh-channels', __('انتشار محصول در ', 'omniseller-hub') . $label . __(' در صف قرار گرفت (شناسه ', 'omniseller-hub') . $jobId . ').');
    }

    public static function applyPricing(): void
    {
        self::guard('osh_nonce', 'osh_apply_pricing');
        if (!self::wooActive()) {
            self::redirect('osh-pricing', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $modeRaw = self::postInput('mode', 'percent');
        $mode = $modeRaw === 'fixed' ? 'fixed' : ($modeRaw === 'set' ? 'set' : 'percent');
        $amountValue = self::postFiniteNumber('amount');
        if ($amountValue === null) {
            self::redirect('osh-pricing', __('مقدار تغییر قیمت نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $amount = $mode === 'percent' ? max(-95, min(500, $amountValue)) : max(-1.0e12, min(1.0e12, $amountValue));
        $round = max(1, min(1_000_000, self::postInt('round', 1000)));
        $category = self::postInt('category', 0);
        $selected = array_values(array_unique(self::postIdList('products')));
        if ($selected) {
            // Selected products win over the category so the single form stays predictable.
            $category = 0;
        }
        $categoryCheck = self::validatePriceCategory($category);
        if (!$categoryCheck['ok']) {
            self::redirect('osh-pricing', $categoryCheck['error'], 'error');
        }
        $phase = self::postInput('phase', 'preview') === 'apply' ? 'apply' : 'preview';
        $options = ['mode' => $mode, 'amount' => $amount, 'round' => $round, 'category' => $category, 'productIds' => $selected];
        $signature = md5((string) wp_json_encode(['mode' => $mode, 'amount' => $amount, 'round' => $round, 'category' => $category, 'products' => $selected]));

        if ($phase === 'preview') {
            $result = self::applyPriceBatch($options + ['dryRun' => true]);
            if (!empty($result['error'])) {
                self::redirect('osh-pricing', $result['error'], 'error');
            }
            set_transient('osh_price_preview_' . get_current_user_id(), [
                'params' => ['mode' => $mode, 'amount' => $amount, 'round' => $round, 'category' => $category, 'selected' => count($selected), 'at' => current_time('mysql')],
                'signature' => $signature,
                'rows' => $result['rows']
            ], 10 * MINUTE_IN_SECONDS);
            self::redirect('osh-pricing', sprintf(__('پیش‌نمایش %d مورد آماده است.', 'omniseller-hub'), count($result['rows'])));
        }

        $preview = get_transient('osh_price_preview_' . get_current_user_id());
        if (!is_array($preview) || ($preview['signature'] ?? '') !== $signature) {
            self::redirect('osh-pricing', __('اول پیش‌نمایش همین تنظیمات را بگیر و بعد اعمال کن.', 'omniseller-hub'), 'error');
        }

        $result = self::applyPriceBatch($options + ['dryRun' => false]);
        if (empty($result['batchId'])) {
            self::redirect('osh-pricing', $result['error'] ?? __('موردی برای اعمال نبود.', 'omniseller-hub'), 'error');
        }
        update_option('osh_last_batch_id', $result['batchId'], false);
        delete_transient('osh_price_preview_' . get_current_user_id());
        self::audit('pricing_applied', 'product_batch', 0, [
            'batch' => $result['batchId'],
            'mode' => $mode,
            'amount' => $amount,
            'round' => $round,
            'category' => $category,
            'count' => $result['queued']
        ]);
        self::redirect('osh-pricing', sprintf(__('%d مورد در صف اعمال قرار گرفت (دسته %s).', 'omniseller-hub'), $result['queued'], $result['batchId']));
    }

    /**
     * Computes a price batch for simple products and every variation, and in
     * apply mode queues it as a durable batch (atomic items, retries, undo).
     *
     * @return array{batchId: string, rows: array, applied: bool, queued: int, error?: string}
     */
    public static function applyPriceBatch(array $options): array
    {
        $mode = in_array($options['mode'] ?? 'percent', ['percent', 'fixed', 'set'], true) ? $options['mode'] : 'percent';
        $amountValue = self::parseFiniteNumber($options['amount'] ?? 0);
        if ($amountValue === null) {
            return ['batchId' => '', 'rows' => [], 'applied' => false, 'queued' => 0, 'error' => __('مقدار تغییر قیمت نامعتبر است.', 'omniseller-hub')];
        }
        $amount = $mode === 'percent' ? max(-95, min(500, $amountValue)) : max(-1.0e12, min(1.0e12, $amountValue));
        $round = max(1, (int) ($options['round'] ?? 1000));
        $category = (int) ($options['category'] ?? 0);
        $productId = (int) ($options['productId'] ?? 0);
        $productIds = array_values(array_filter(array_map('intval', (array) ($options['productIds'] ?? []))));
        $min = max(0, (float) ($options['min'] ?? 0));
        $max = isset($options['max']) ? (float) $options['max'] : null;
        $dryRun = !empty($options['dryRun']);
        $categoryCheck = self::validatePriceCategory($category);
        if (!$categoryCheck['ok']) {
            return ['batchId' => '', 'rows' => [], 'applied' => false, 'queued' => 0, 'error' => $categoryCheck['error']];
        }

        // Stable ID ordering keeps preview pages and applied rows deterministic.
        $args = ['limit' => 100, 'page' => 1, 'return' => 'objects', 'status' => 'publish', 'paginate' => true, 'orderby' => 'ID', 'order' => 'ASC'];
        if ($category) {
            $args['category'] = [$categoryCheck['slug']];
        }
        if ($productIds) {
            $args['include'] = $productIds;
        } elseif ($productId) {
            $args['include'] = [$productId];
        }

        $rows = [];
        $batchId = $dryRun ? '' : OSH_Batches::begin('price');
        if (!$dryRun && $batchId === '') {
            return ['batchId' => '', 'rows' => [], 'applied' => false, 'queued' => 0, 'error' => __('ثبت عملیات گروهی ناموفق بود.', 'omniseller-hub')];
        }
        $queued = 0;
        $page = 1;
        $maxPages = max(1, (int) apply_filters('osh_price_max_pages', 1000));
        $previewLimit = max(1, (int) apply_filters('osh_price_preview_limit', 500));
        $truncated = false;
        do {
            $args['page'] = $page;
            $result = wc_get_products($args);
            $pagePending = [];
            $pageProducts = is_object($result) && isset($result->products) ? (array) $result->products : [];
            $pageIds = array_map(static fn ($product) => (int) $product->get_id(), $pageProducts);
            $children = OSH_Utils::variationChildren($pageIds);
            $variationIds = [];
            foreach ($pageProducts as $product) {
                if ($product->is_type('variable')) {
                    foreach ($children[$product->get_id()] ?? [] as $variationId) {
                        $variationIds[] = $variationId;
                    }
                }
            }
            OSH_Utils::primeProductCaches($variationIds);
            foreach ($pageProducts as $product) {
                $targets = [];
                if ($product->is_type('variable')) {
                    foreach ($children[$product->get_id()] ?? [] as $variationId) {
                        $variation = wc_get_product($variationId);
                        if ($variation) {
                            $targets[] = [$variation, $product->get_id(), (int) $variationId, $product->get_name() . ' / ' . $variation->get_name()];
                        }
                    }
                } else {
                    $targets[] = [$product, $product->get_id(), 0, $product->get_name()];
                }

                foreach ($targets as [$item, $parentId, $variationId, $label]) {
                    $old = (float) $item->get_regular_price();
                    if ($old <= 0) {
                        continue;
                    }
                    $new = $mode === 'set'
                        ? OSH_Pricing::target($amount, $round, $min, $max)
                        : OSH_Pricing::compute($old, $mode, $amount, $round, $min, $max);
                    if ($new <= 0) {
                        continue;
                    }
                    $sale = $item->get_sale_price();
                    $skip = '';
                    if ($sale !== '' && $sale !== null && (float) $sale > $new) {
                        $skip = __('قیمت حراج بالاتر از قیمت جدید است', 'omniseller-hub');
                    }
                    if (count($rows) < $previewLimit) {
                        $delta = OSH_Pricing::deltaPercent($old, $new);
                        $rows[] = ['id' => $parentId, 'variation_id' => $variationId, 'name' => $label, 'old' => $old, 'new' => $new, 'delta' => $delta, 'skip' => $skip];
                    } elseif (!$truncated) {
                        // One valid row beyond the preview cap is enough to prove
                        // truncation; a dry-run preview stops scanning the catalog here.
                        $truncated = true;
                        if ($dryRun) {
                            break 2;
                        }
                    }
                    if ($dryRun || $skip !== '' || abs($new - $old) < 0.009) {
                        continue;
                    }
                    $pagePending[] = ['product_id' => $parentId, 'variation_id' => $variationId, 'new_price' => $new];
                }
            }
            if ($dryRun && $truncated) {
                break;
            }
            if (!$dryRun && $pagePending) {
                $queued += OSH_Batches::append($batchId, $pagePending);
            }
            $totalPages = (int) ($result->max_num_pages ?? 1);
            $page++;
        } while ($page <= $totalPages && $page <= $maxPages);

        if ($dryRun) {
            return ['batchId' => '', 'rows' => $rows, 'applied' => false, 'queued' => 0, 'truncated' => $truncated];
        }
        $batchId = OSH_Batches::finish($batchId);
        if ($batchId === '') {
            return ['batchId' => '', 'rows' => $rows, 'applied' => false, 'queued' => 0, 'error' => __('تغییری برای اعمال نبود.', 'omniseller-hub')];
        }
        return ['batchId' => $batchId, 'rows' => $rows, 'applied' => false, 'queued' => $queued, 'truncated' => $truncated || $page > $maxPages];
    }

    /** Validates a category filter: 0 means all; any non-zero ID must be a real product_cat term. */
    public static function validatePriceCategory(int $category): array
    {
        if ($category === 0) {
            return ['ok' => true, 'slug' => '', 'error' => ''];
        }
        if ($category < 0) {
            return ['ok' => false, 'slug' => '', 'error' => __('دسته‌بندی انتخاب‌شده نامعتبر است.', 'omniseller-hub')];
        }
        $term = get_term($category, 'product_cat');
        if (!$term || is_wp_error($term) || $term->taxonomy !== 'product_cat') {
            return ['ok' => false, 'slug' => '', 'error' => __('دسته‌بندی انتخاب‌شده وجود ندارد یا از نوع دسته محصول نیست.', 'omniseller-hub')];
        }
        return ['ok' => true, 'slug' => (string) $term->slug, 'error' => ''];
    }

    /** Parses a scalar numeric input into a finite float, or returns null for invalid input. */
    public static function parseFiniteNumber($raw): ?float
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $text = trim((string) $raw);
        if ($text === '' || !is_numeric($text)) {
            return null;
        }
        $value = (float) $text;
        return is_finite($value) ? $value : null;
    }

    /** JSON payload for the live batch table (also unit-testable). */
    public static function batchStatusData(int $limit = 8): array
    {
        $batches = OSH_Batches::recent($limit);
        return [
            'batches' => array_map(static fn ($batch) => [
                'id' => $batch->id,
                'status' => $batch->status,
                'success' => (int) $batch->success,
                'failed' => (int) $batch->failed,
                'total' => (int) $batch->total,
                'progress' => (int) $batch->total > 0 ? (int) round((($batch->success + $batch->failed) / $batch->total) * 100) : 0
            ], $batches),
            'time' => current_time('mysql')
        ];
    }

    public static function ajaxBatchStatus(): void
    {
        check_ajax_referer('osh_batch_status', 'nonce');
        if (!current_user_can(self::CAP)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست', 'omniseller-hub')], 403);
        }
        wp_send_json_success(self::batchStatusData());
    }

    public static function batchRetryHandler(): void
    {
        self::guard('osh_nonce', 'osh_batch_retry');
        $id = self::postText('batch_id');
        $result = OSH_Batches::retryFailed($id);
        self::audit('batch_retry', 'batch', 0, ['batch' => $id, 'result' => $result]);
        self::redirect('osh-pricing', empty($result['ok']) ? ($result['error'] ?? __('تلاش مجدد ناموفق بود.', 'omniseller-hub')) : sprintf(__('%d مورد برای تلاش مجدد در صف قرار گرفت.', 'omniseller-hub'), $result['retried']));
    }

    public static function batchAction(): void
    {
        self::guard('osh_nonce', 'osh_batch_action');
        $id = self::postText('batch_id');
        $mode = self::postKey('mode');
        if (!OSH_Batches::get($id)) {
            self::redirect('osh-pricing', __('عملیات پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $message = '';
        if ($mode === 'pause') {
            OSH_Batches::pause($id);
            $message = __('عملیات متوقف شد.', 'omniseller-hub');
        } elseif ($mode === 'resume') {
            $result = OSH_Batches::resume($id);
            $message = empty($result['ok']) ? ($result['reason'] ?? __('ادامه ناموفق بود.', 'omniseller-hub')) : __('عملیات ادامه می‌یابد.', 'omniseller-hub');
        } elseif ($mode === 'cancel') {
            OSH_Batches::cancel($id);
            $message = __('عملیات لغو شد.', 'omniseller-hub');
        } elseif ($mode === 'undo') {
            $result = OSH_Plugin::undoPriceBatch($id);
            $message = sprintf(__('بازگردانی: %d برگشت، %d رد شد.', 'omniseller-hub'), $result['restored'], $result['skipped']);
        }
        self::audit('batch_action', 'batch', 0, ['batch' => $id, 'mode' => $mode]);
        self::redirect('osh-pricing', $message);
    }
    public static function pageCampaigns(): void
    {
        self::shell(__('کمپین‌های تخفیف', 'omniseller-hub'), __('ساخت، زمان‌بندی و مدیریت تخفیف‌های نام‌دار', 'omniseller-hub'), function (): void {
            global $wpdb;
            if (!self::wooActive()) {
                echo wp_kses_post(__('<div class="osh-panel"><div class="osh-state is-warning"><strong>ووکامرس فعال نیست</strong><span>برای این بخش ووکامرس لازم است.</span></div></div>', 'omniseller-hub'));
                return;
            }
            $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true]);
            $editId = self::getInt('campaign_id', 0);
            $editing = $editId ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('campaigns') . ' WHERE id = %d', $editId)) : null;
            $editingProducts = $editing ? array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT product_id FROM ' . self::table('campaign_products') . ' WHERE campaign_id = %d', $editing->id))) : [];
            $editingChannels = $editing ? array_map('trim', explode(',', (string) $editing->channels)) : ['woocommerce'];
            $editingVariations = $editing ? array_map('intval', $wpdb->get_col($wpdb->prepare('SELECT variation_id FROM ' . self::table('campaign_products') . ' WHERE campaign_id = %d AND variation_id > 0', $editing->id))) : [];
            $products = self::pickerProducts($editingProducts);
            $campaignPage = max(1, self::getInt('campaign_page', 1));
            $campaignPageSize = max(1, min(200, (int) apply_filters('osh_campaign_list_page_size', 50)));
            $campaignTotal = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table('campaigns'));
            $campaignPages = max(1, (int) ceil($campaignTotal / $campaignPageSize));
            $campaignPage = min($campaignPage, $campaignPages);
            $campaigns = $wpdb->get_results($wpdb->prepare(
                'SELECT * FROM ' . self::table('campaigns') . ' ORDER BY id DESC LIMIT %d OFFSET %d',
                $campaignPageSize,
                ($campaignPage - 1) * $campaignPageSize
            )) ?: [];
            $activeCampaigns = $wpdb->get_results('SELECT * FROM ' . self::table('campaigns') . " WHERE status IN ('running','scheduled') ORDER BY id DESC LIMIT 500") ?: [];
            $calendarCampaigns = $wpdb->get_results($wpdb->prepare(
                'SELECT * FROM ' . self::table('campaigns') . ' WHERE status <> %s AND end_at >= %s ORDER BY start_at ASC LIMIT 200',
                'cancelled',
                wp_date('Y-m-d 00:00:00')
            )) ?: [];
            $channels = $wpdb->get_results('SELECT channel_key, label FROM ' . self::table('channels') . ' ORDER BY id');
            $preview = get_transient('osh_campaign_preview_' . get_current_user_id());
            $availableVariations = [];
            foreach ($products as $campaignProduct) {
                if (!$campaignProduct->is_type('variable')) {
                    continue;
                }
                foreach ($campaignProduct->get_children() as $variationId) {
                    $variation = wc_get_product($variationId);
                    if ($variation) {
                        $availableVariations[] = ['pair' => $campaignProduct->get_id() . ':' . $variationId, 'label' => $campaignProduct->get_name() . ' / ' . $variation->get_name()];
                    }
                }
            }
            $counts = [];
            $displayedCampaignIds = array_map(static fn ($row) => (int) $row->id, $campaigns);
            if ($displayedCampaignIds) {
                $countPlaceholders = implode(',', array_fill(0, count($displayedCampaignIds), '%d'));
                foreach ($wpdb->get_results($wpdb->prepare(
                    'SELECT campaign_id, COUNT(*) n FROM ' . self::table('campaign_products') . " WHERE campaign_id IN ({$countPlaceholders}) GROUP BY campaign_id",
                    ...$displayedCampaignIds
                )) as $row) {
                    $counts[(int) $row->campaign_id] = (int) $row->n;
                }
            }
            $statusLabels = ['draft' => __('پیش‌نویس', 'omniseller-hub'), 'scheduled' => __('زمان‌بندی‌شده', 'omniseller-hub'), 'running' => __('فعال', 'omniseller-hub'), 'blocked' => __('مسدود (تداخل)', 'omniseller-hub'), 'ended' => __('پایان‌یافته', 'omniseller-hub'), 'cancelled' => __('لغوشده', 'omniseller-hub')];
            $conflictMap = OSH_Campaigns::conflictMap(array_merge($campaigns, $activeCampaigns));
            $calendarDays = [];
            for ($dayOffset = 0; $dayOffset < 30; $dayOffset++) {
                $day = wp_date('Y-m-d', strtotime("+{$dayOffset} days"));
                $names = [];
                foreach ($calendarCampaigns as $row) {
                    if ($row->status === 'cancelled') {
                        continue;
                    }
                    if (substr($row->start_at, 0, 10) <= $day && substr($row->end_at, 0, 10) >= $day) {
                        $names[] = $row->name;
                    }
                }
                if ($names) $calendarDays[$day] = $names;
            }
            ?>
            <section class="osh-panel">
                <h2><?php echo $editing ? esc_html__('ویرایش کمپین', 'omniseller-hub') : esc_html__('کمپین جدید', 'omniseller-hub'); ?></h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-form osh-wizard">
                    <?php wp_nonce_field('osh_save_campaign', 'osh_nonce'); ?>
                    <input type="hidden" name="action" value="osh_save_campaign">
                    <input type="hidden" name="campaign_id" value="<?php echo esc_attr($editing->id ?? 0); ?>">
                    <div class="osh-wizard-steps">
                        <button type="button" class="osh-step is-active" data-osh-step="1"><?php echo esc_html__('۱. نام و تخفیف', 'omniseller-hub'); ?></button>
                        <button type="button" class="osh-step" data-osh-step="2"><?php echo esc_html__('۲. محصولات و کانال', 'omniseller-hub'); ?></button>
                        <button type="button" class="osh-step" data-osh-step="3"><?php echo esc_html__('۳. زمان و تأیید', 'omniseller-hub'); ?></button>
                    </div>
                    <fieldset class="osh-wizard-step" data-step="1">
                        <legend><?php echo esc_html__('نام و مقدار تخفیف', 'omniseller-hub'); ?></legend>
                        <div class="osh-fields">
                            <label><?php echo esc_html__('نام کمپین', 'omniseller-hub'); ?><input type="text" name="name" required data-osh-req="1" placeholder="<?php echo esc_attr__('مثلاً بلک فرایدی', 'omniseller-hub'); ?>" value="<?php echo esc_attr($editing->name ?? ''); ?>"></label>
                            <label><?php echo esc_html__('توضیحات', 'omniseller-hub'); ?><input type="text" name="description" maxlength="190" value="<?php echo esc_attr($editing->description ?? ''); ?>"></label>
                            <label><?php echo esc_html__('نوع تخفیف', 'omniseller-hub'); ?><select name="type"><option value="percent" <?php selected($editing->type ?? 'percent', 'percent'); ?>><?php echo esc_html__('درصدی', 'omniseller-hub'); ?></option><option value="fixed" <?php selected($editing->type ?? '', 'fixed'); ?>><?php echo esc_html__('مبلغ ثابت', 'omniseller-hub'); ?></option><option value="set" <?php selected($editing->type ?? '', 'set'); ?>><?php echo esc_html__('قیمت فروش مستقیم', 'omniseller-hub'); ?></option></select></label>
                            <label><?php echo esc_html__('مقدار', 'omniseller-hub'); ?><input type="number" name="amount" step="0.01" min="0" value="<?php echo esc_attr($editing->amount ?? 10); ?>" required data-osh-req="1"></label>
                            <label><?php echo esc_html__('گردکردن به', 'omniseller-hub'); ?><input type="number" name="round_to" min="1" value="<?php echo esc_attr($editing->round_to ?? 1000); ?>"></label>
                        </div>
                        <div class="osh-inline"><button type="button" class="button button-primary" data-osh-wizard-next><?php echo esc_html__('مرحله بعد', 'omniseller-hub'); ?></button></div>
                    </fieldset>
                    <fieldset class="osh-wizard-step" data-step="2">
                        <legend><?php echo esc_html__('محصولات و کانال‌ها', 'omniseller-hub'); ?></legend>
                        <div class="osh-fields">
                            <label><?php echo esc_html__('دسته‌بندی (اختیاری)', 'omniseller-hub'); ?><select name="category"><option value="0"><?php echo esc_html__('بدون دسته', 'omniseller-hub'); ?></option><?php foreach ($categories as $cat) : ?><option value="<?php echo esc_attr($cat->term_id); ?>" <?php selected((int) ($editing->category_id ?? 0), (int) $cat->term_id); ?>><?php echo esc_html($cat->name); ?></option><?php endforeach; ?></select></label>
                        </div>
                        <input type="search" class="osh-search" placeholder="<?php echo esc_attr__('جست‌وجوی محصول…', 'omniseller-hub'); ?>" aria-label="<?php echo esc_attr__('جست‌وجوی محصول', 'omniseller-hub'); ?>" data-osh-filter-select="osh-campaign-products">
                        <div class="osh-fields">
                            <label class="osh-wide"><?php echo esc_html__('محصولات (چندتایی)', 'omniseller-hub'); ?><select id="osh-campaign-products" name="products[]" multiple size="8" data-osh-ajax-search="1" data-osh-ajax-status="publish"><?php foreach ($products as $campaignProduct) : ?><option value="<?php echo esc_attr($campaignProduct->get_id()); ?>" <?php selected(in_array($campaignProduct->get_id(), $editingProducts, true)); ?>><?php echo esc_html($campaignProduct->get_name()); ?></option><?php endforeach; ?></select></label>
                            <label class="osh-wide"><?php echo esc_html__('تنوع‌های خاص (اختیاری؛ اگر انتخاب شوند فقط همان‌ها مشمول‌اند)', 'omniseller-hub'); ?><select name="variations[]" multiple size="5"><?php foreach ($availableVariations as $availableVariation) : ?><option value="<?php echo esc_attr($availableVariation['pair']); ?>" <?php selected(in_array((int) explode(':', $availableVariation['pair'])[1], $editingVariations, true)); ?>><?php echo esc_html($availableVariation['label']); ?></option><?php endforeach; ?></select></label>
                            <label><?php echo esc_html__('کانال‌ها', 'omniseller-hub'); ?><select name="channels[]" multiple size="3"><?php foreach ($channels as $channel) : ?><option value="<?php echo esc_attr($channel->channel_key); ?>" <?php selected(in_array($channel->channel_key, $editingChannels, true)); ?>><?php echo esc_html($channel->label); ?></option><?php endforeach; ?></select></label>
                        </div>
                        <div class="osh-inline"><button type="button" class="button" data-osh-wizard-back><?php echo esc_html__('مرحله قبل', 'omniseller-hub'); ?></button><button type="button" class="button button-primary" data-osh-wizard-next><?php echo esc_html__('مرحله بعد', 'omniseller-hub'); ?></button></div>
                    </fieldset>
                    <fieldset class="osh-wizard-step" data-step="3">
                        <legend><?php echo esc_html__('زمان و گزینه‌های نمایش', 'omniseller-hub'); ?></legend>
                        <div class="osh-fields">
                            <label><?php echo esc_html__('شروع', 'omniseller-hub'); ?><input type="datetime-local" name="start_at" required data-osh-req="1" value="<?php echo esc_attr($editing ? str_replace(' ', 'T', $editing->start_at) : ''); ?>"></label>
                            <label><?php echo esc_html__('پایان', 'omniseller-hub'); ?><input type="datetime-local" name="end_at" required data-osh-req="1" value="<?php echo esc_attr($editing ? str_replace(' ', 'T', $editing->end_at) : ''); ?>"></label>
                            <label class="osh-check"><input type="checkbox" name="show_label" <?php checked($editing ? (int) $editing->show_label : 1); ?>> <?php echo esc_html__('نمایش برچسب کمپین', 'omniseller-hub'); ?></label>
                            <label class="osh-check"><input type="checkbox" name="show_strikethrough" <?php checked($editing ? (int) $editing->show_strikethrough : 1); ?>> <?php echo esc_html__('نمایش قیمت قبلی خط‌خورده', 'omniseller-hub'); ?></label>
                            <label class="osh-check"><input type="checkbox" name="overwrite_owned" <?php checked($editing && OSH_Campaigns::ownershipPolicy((int) $editing->id) === 'overwrite'); ?>> <?php echo esc_html__('بازنویسی قیمت‌های کانال متعلق به قاعده/دستی (پیش‌فرض: حفظ مالکیت)', 'omniseller-hub'); ?></label>
                        </div>
                        <div class="osh-inline">
                            <button type="button" class="button" data-osh-wizard-back><?php echo esc_html__('مرحله قبل', 'omniseller-hub'); ?></button>
                            <button class="button button-secondary" name="phase" value="preview"><?php echo esc_html__('پیش‌نمایش', 'omniseller-hub'); ?></button>
                            <button class="button button-primary" name="phase" value="save"><?php echo esc_html__('ذخیره کمپین', 'omniseller-hub'); ?></button>
                        </div>
                    </fieldset>
            </section>

            <?php if ($preview) : ?>
                <section class="osh-panel">
                    <h2><?php echo esc_html__('پیش‌نمایش کمپین «', 'omniseller-hub'); ?><?php echo esc_html($preview['campaign']->name); ?>»</h2>
                    <p class="osh-help"><?php echo esc_html__('فقط نمایش است؛ هیچ قیمتی تغییر نکرده. برای اعمال، از جدول پایین دکمه «اعمال» را بزن.', 'omniseller-hub'); ?></p>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('مورد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت پایه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت کمپین', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت قبلی', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php foreach ($preview['rows'] as $row) : ?>
                        <tr><td><?php echo esc_html($row['label']); ?></td><td><?php echo esc_html($row['channel']); ?></td><td><?php echo wp_kses_post(wc_price($row['base'])); ?></td><td><?php echo wp_kses_post(wc_price($row['new'])); ?></td><td><?php echo $row['old_sale'] === '' ? '—' : wp_kses_post(wc_price((float) $row['old_sale'])); ?></td><td><?php echo $row['skip'] ? '<span class="osh-pill muted">' . esc_html($row['skip']) . '</span>' : esc_html__('<span class="osh-pill ok">قابل اعمال</span>', 'omniseller-hub'); ?></td></tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </section>
            <?php endif; ?>

            <?php
            $historyId = self::getInt('history_id', 0);
            if ($historyId) :
                $historyCampaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('campaigns') . ' WHERE id = %d', $historyId));
                $historyCampaignLike = $wpdb->esc_like('cmp_') . '%';
                $historyRows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table('price_history') . ' WHERE rule_id = %d AND batch_id LIKE %s ORDER BY id DESC LIMIT 200', $historyId, $historyCampaignLike));
                ?>
                <section class="osh-panel">
                    <h2><?php echo esc_html__('تاریخچه کمپین «', 'omniseller-hub'); ?><?php echo esc_html($historyCampaign->name ?? $historyId); ?>»</h2>
                    <p class="osh-help"><?php echo esc_html__('قیمت قبل/بعد هر محصول و تنوع در هر کانال. بازگردانی امن فقط با دکمه «پایان و بازگردانی» در فهرست کمپین‌ها انجام می‌شود. نبود تاریخچه به معنی بازگردانی موفق نیست.', 'omniseller-hub'); ?></p>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت قبل', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت بعد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$historyRows) : ?><tr class="osh-empty-row"><td colspan="7"><div class="osh-empty is-compact"><?php echo esc_html__('تاریخچه‌ای برای این کمپین ثبت نشده است؛ این وضعیت شاهد بازگردانی موفق نیست.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($historyRows as $historyRow) : $historyProduct = wc_get_product((int) $historyRow->variation_id ?: (int) $historyRow->product_id); ?>
                        <tr>
                            <td><?php echo esc_html(OSH_Utils::jdate($historyRow->created_at)); ?></td>
                            <td><?php echo esc_html($historyProduct ? $historyProduct->get_name() : '#' . $historyRow->product_id); ?></td>
                            <td><?php echo esc_html($historyRow->variation_id ?: '—'); ?></td>
                            <td><?php echo esc_html($historyRow->channel_key); ?></td>
                            <td><?php echo wp_kses_post(wc_price((float) $historyRow->old_price)); ?></td>
                            <td><?php echo wp_kses_post(wc_price((float) $historyRow->new_price)); ?></td>
                            <td><span class="osh-pill <?php echo $historyRow->status === 'applied' ? 'ok' : ($historyRow->status === 'failed' ? 'danger' : ($historyRow->status === 'skipped' ? 'warn' : ($historyRow->status === 'undone' ? 'ok' : 'muted'))); ?>"><?php echo esc_html(OSH_Reports::historyStatusLabel((string) $historyRow->status)); ?></span></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </section>
            <?php endif; ?>

            <section class="osh-panel">
                <h2><?php echo esc_html__('کمپین‌ها', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('سیاست عدم انباشت: دو کمپین که هم‌زمان روی یک محصول/تنوع و کانال مشترک اثر بگذارند اعمال نمی‌شوند. کمپین دسته‌محور هم در این بررسی شمرده می‌شود. پیش‌فرض مالکیت: قیمت‌های کانال متعلق به قاعده یا تنظیم دستی حفظ و در پیش‌نمایش/اجرا «ردشده» گزارش می‌شوند؛ بازنویسی فقط با تیک صریح همین کمپین انجام می‌شود.', 'omniseller-hub'); ?></p>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('نام', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بازه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تخفیف', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('محصولات', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تداخل', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدامات', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$campaigns) : ?><tr class="osh-empty-row"><td colspan="8"><div class="osh-empty is-compact"><?php echo esc_html__('کمپینی ساخته نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($campaigns as $campaign) : ?>
                    <tr>
                        <td><?php echo esc_html($campaign->name); ?></td>
                        <td><?php echo esc_html(OSH_Utils::jdate($campaign->start_at)); ?> <?php echo esc_html__('تا', 'omniseller-hub'); ?> <?php echo esc_html(OSH_Utils::jdate($campaign->end_at)); ?></td>
                        <td><?php echo esc_html($campaign->type === 'percent' ? $campaign->amount . esc_html__('٪', 'omniseller-hub') : ($campaign->type === 'fixed' ? number_format_i18n($campaign->amount) . esc_html__(' تومان', 'omniseller-hub') : esc_html__('قیمت ', 'omniseller-hub') . number_format_i18n($campaign->amount))); ?></td>
                        <td><?php echo esc_html(implode(esc_html__('، ', 'omniseller-hub'), array_map([self::class, 'channelLabel'], array_filter(array_map('trim', explode(',', (string) $campaign->channels)))))); ?><br><small class="muted"><?php echo esc_html__('مالکیت غیرکمپینی:', 'omniseller-hub'); ?> <?php echo esc_html(OSH_Campaigns::ownershipPolicy((int) $campaign->id) === 'overwrite' ? esc_html__('بازنویسی صریح', 'omniseller-hub') : esc_html__('حفظ', 'omniseller-hub')); ?></small></td>
                        <td><?php echo esc_html($counts[(int) $campaign->id] ?? 0); ?></td>
                        <td><span class="osh-pill <?php echo $campaign->status === 'running' ? 'ok' : 'muted'; ?>"><?php echo esc_html($statusLabels[$campaign->status] ?? $campaign->status); ?></span></td>
                        <td><?php $rowConflicts = $conflictMap[(int) $campaign->id] ?? []; ?><?php if ($rowConflicts) : ?><span class="osh-pill muted" title="<?php echo esc_attr(implode(esc_html__('، ', 'omniseller-hub'), array_map(static fn ($conflictRow) => $conflictRow['name'] . ' (' . $conflictRow['items'] . ')', $rowConflicts))); ?>">⚠️ <?php echo esc_html(count($rowConflicts)); ?> <?php echo esc_html__('تداخل', 'omniseller-hub'); ?></span><?php else : ?>—<?php endif; ?></td>
                        <td class="osh-row-actions">
                            <?php if (in_array($campaign->status, ['draft', 'scheduled', 'blocked'], true)) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_apply_campaign', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_apply_campaign"><input type="hidden" name="campaign_id" value="<?php echo esc_attr($campaign->id); ?>"><button class="button"><?php echo esc_html__('اعمال', 'omniseller-hub'); ?></button></form>
                            <?php else : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_end_campaign', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_end_campaign"><input type="hidden" name="campaign_id" value="<?php echo esc_attr($campaign->id); ?>"><input type="hidden" name="mode" value="ended"><button class="button"><?php echo esc_html__('پایان و بازگردانی', 'omniseller-hub'); ?></button></form>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_end_campaign', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_end_campaign"><input type="hidden" name="campaign_id" value="<?php echo esc_attr($campaign->id); ?>"><input type="hidden" name="mode" value="cancelled"><button class="button"><?php echo esc_html__('لغو', 'omniseller-hub'); ?></button></form>
                            <?php endif; ?>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['page' => 'osh-campaigns', 'campaign_id' => (int) $campaign->id], admin_url('admin.php'))); ?>"><?php echo esc_html__('ویرایش', 'omniseller-hub'); ?></a>
                            <a class="button" href="<?php echo esc_url(add_query_arg(['page' => 'osh-campaigns', 'history_id' => (int) $campaign->id], admin_url('admin.php'))); ?>"><?php echo esc_html__('تاریخچه', 'omniseller-hub'); ?></a>
                            <?php $deleteCheck = OSH_Campaigns::canDelete((int) $campaign->id); ?>
                            <?php if ($deleteCheck['ok']) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_delete_campaign', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_delete_campaign"><input type="hidden" name="campaign_id" value="<?php echo esc_attr($campaign->id); ?>"><button class="button"><?php echo esc_html__('حذف', 'omniseller-hub'); ?></button></form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
                <?php if ($campaignPages > 1) : ?>
                    <div class="osh-inline">
                        <?php for ($pageNumber = 1; $pageNumber <= $campaignPages; $pageNumber++) : ?>
                            <a class="button<?php echo $pageNumber === $campaignPage ? ' button-primary' : ''; ?>" href="<?php echo esc_url(add_query_arg(['page' => 'osh-campaigns', 'campaign_page' => $pageNumber], admin_url('admin.php'))); ?>"><?php echo esc_html(number_format_i18n($pageNumber)); ?></a>
                        <?php endfor; ?>
                        <span class="muted"><?php echo esc_html(sprintf(esc_html__('%s کمپین', 'omniseller-hub'), number_format_i18n($campaignTotal))); ?></span>
                    </div>
                <?php endif; ?>
            </section>

            <section class="osh-panel">
                <h2><?php echo esc_html__('تقویم ۳۰ روز آینده', 'omniseller-hub'); ?></h2>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('روز', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کمپین‌های فعال', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (!$calendarDays) : ?><tr class="osh-empty-row"><td colspan="2"><div class="osh-empty is-compact"><?php echo esc_html__('کمپینی در ۳۰ روز آینده زمان‌بندی نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($calendarDays as $calendarDay => $calendarNames) : ?>
                    <tr><td><?php echo esc_html(OSH_Utils::jdate($calendarDay . ' 00:00:00', false)); ?></td><td><?php foreach ($calendarNames as $calendarName) : ?><span class="osh-pill ok"><?php echo esc_html($calendarName); ?></span> <?php endforeach; ?></td></tr>
                <?php endforeach; ?>
                </tbody></table>
            </section>
            <?php
        });
    }

    /** Validates posted "parent:variation" pairs without allowing malformed rows or foreign variations. */
    public static function parseCampaignVariations($raw): array
    {
        if ($raw === null || $raw === '') {
            return ['ok' => true, 'pairs' => [], 'error' => ''];
        }
        if (!is_array($raw)) {
            return ['ok' => false, 'pairs' => [], 'error' => __('شناسه تنوع نامعتبر است.', 'omniseller-hub')];
        }
        $pairs = [];
        $seen = [];
        foreach ($raw as $pair) {
            if (!is_scalar($pair)) {
                return ['ok' => false, 'pairs' => [], 'error' => __('شناسه تنوع نامعتبر است.', 'omniseller-hub')];
            }
            $pairText = sanitize_text_field(wp_unslash((string) $pair));
            if (!preg_match('/^[1-9]\d*:[1-9]\d*$/D', $pairText)) {
                return ['ok' => false, 'pairs' => [], 'error' => __('شناسه تنوع نامعتبر است.', 'omniseller-hub')];
            }
            [$parentId, $variationId] = array_map('intval', explode(':', $pairText));
            $variation = function_exists('wc_get_product') ? wc_get_product($variationId) : null;
            if (!$variation || (int) $variation->get_parent_id() !== $parentId) {
                return ['ok' => false, 'pairs' => [], 'error' => __('تنوع انتخاب‌شده متعلق به محصول والد نیست.', 'omniseller-hub')];
            }
            $pairKey = $parentId . ':' . $variationId;
            if (!isset($seen[$pairKey])) {
                $seen[$pairKey] = true;
                $pairs[] = [$parentId, $variationId];
            }
        }
        return ['ok' => true, 'pairs' => $pairs, 'error' => ''];
    }

    public static function saveCampaign(): void
    {
        self::guard('osh_nonce', 'osh_save_campaign');
        global $wpdb;
        if (!self::wooActive()) {
            self::redirect('osh-campaigns', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $id = self::postInt('campaign_id', 0);
        $amountValue = self::postFiniteNumber('amount');
        if ($amountValue === null) {
            self::redirect('osh-campaigns', __('مقدار تخفیف باید عددی متناهی باشد.', 'omniseller-hub'), 'error');
        }
        $data = [
            'name' => self::postText('name'),
            'description' => self::postText('description'),
            'start_at' => str_replace('T', ' ', self::postText('start_at')),
            'end_at' => str_replace('T', ' ', self::postText('end_at')),
            'type' => self::postKey('type', 'percent'),
            'amount' => $amountValue,
            'round_to' => max(1, min(1_000_000, self::postInt('round_to', 1000))),
            'channels' => implode(',', array_values(array_intersect(['woocommerce', 'telegram', 'bale'], self::postKeyList('channels')))),
            'category_id' => self::postInt('category'),
            'show_label' => self::postHas('show_label') ? 1 : 0,
            'show_strikethrough' => self::postHas('show_strikethrough') ? 1 : 0
        ];
        $productIds = [];
        foreach (self::postArray('products') as $rawProductId) {
            $productId = is_scalar($rawProductId) ? (int) $rawProductId : 0;
            if ($productId <= 0 || !wc_get_product($productId)) {
                self::redirect('osh-campaigns', __('محصول انتخاب‌شده پیدا نشد.', 'omniseller-hub'), 'error');
            }
            $productIds[] = $productId;
        }
        $productIds = array_values(array_unique($productIds));
        $variationCheck = self::parseCampaignVariations(self::postArray('variations'));
        if (!$variationCheck['ok']) {
            self::redirect('osh-campaigns', $variationCheck['error'], 'error');
        }
        $variationPairs = $variationCheck['pairs'];
        $check = OSH_Campaigns::validate($data);
        if (!$check['ok']) {
            self::redirect('osh-campaigns', implode(' · ', $check['errors']), 'error');
        }
        if ($data['category_id'] !== 0) {
            $categoryCheck = self::validatePriceCategory($data['category_id']);
            if (!$categoryCheck['ok']) {
                self::redirect('osh-campaigns', $categoryCheck['error'], 'error');
            }
        }
        if (!$productIds && !$data['category_id']) {
            self::redirect('osh-campaigns', __('حداقل یک محصول یا یک دسته‌بندی انتخاب کن.', 'omniseller-hub'), 'error');
        }
        $data['updated_at'] = current_time('mysql');
        if ($id) {
            $existing = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('campaigns') . ' WHERE id = %d', $id));
            if (!$existing) {
                self::redirect('osh-campaigns', __('کمپین برای ویرایش پیدا نشد.', 'omniseller-hub'), 'error');
            }
            if ($existing->status === 'running') {
                self::redirect('osh-campaigns', __('کمپین در حال اجراست؛ اول آن را پایان بده.', 'omniseller-hub'), 'error');
            }
            if (in_array($existing->status, ['ended', 'cancelled'], true)) {
                $data['status'] = 'draft';
            }
            if ($wpdb->update(self::table('campaigns'), $data, ['id' => $id]) === false) {
                self::redirect('osh-campaigns', __('ذخیره کمپین ناموفق بود.', 'omniseller-hub'), 'error');
            }
        } else {
            $data['created_at'] = current_time('mysql');
            $data['status'] = 'draft';
            if (!$wpdb->insert(self::table('campaigns'), $data) || (int) $wpdb->insert_id <= 0) {
                self::redirect('osh-campaigns', __('ثبت کمپین ناموفق بود.', 'omniseller-hub'), 'error');
            }
            $id = (int) $wpdb->insert_id;
        }
        OSH_Campaigns::setOwnershipPolicy($id, self::postHas('overwrite_owned') ? 'overwrite' : 'skip');
        if ($wpdb->delete(self::table('campaign_products'), ['campaign_id' => $id], ['%d']) === false) {
            self::redirect('osh-campaigns', __('به‌روزرسانی محصولات کمپین ناموفق بود.', 'omniseller-hub'), 'error');
        }
        foreach ($productIds as $productId) {
            if ($wpdb->insert(self::table('campaign_products'), ['campaign_id' => $id, 'product_id' => $productId, 'variation_id' => 0], ['%d', '%d', '%d']) === false) {
                self::redirect('osh-campaigns', __('ذخیره محصولات کمپین ناموفق بود.', 'omniseller-hub'), 'error');
            }
        }
        foreach ($variationPairs as [$parentId, $variationId]) {
            if ($wpdb->insert(self::table('campaign_products'), ['campaign_id' => $id, 'product_id' => $parentId, 'variation_id' => $variationId], ['%d', '%d', '%d']) === false) {
                self::redirect('osh-campaigns', __('ذخیره تنوع‌های کمپین ناموفق بود.', 'omniseller-hub'), 'error');
            }
        }
        OSH_Campaigns::flushTargetCache();
        self::audit('campaign_saved', 'campaign', $id, ['name' => $data['name'], 'products' => count($productIds), 'variations' => count($variationPairs), 'channels' => $data['channels']]);
        self::rescheduleCampaign($id);
        if (self::postInput('phase', 'save') === 'preview') {
            $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('campaigns') . ' WHERE id = %d', $id));
            set_transient('osh_campaign_preview_' . get_current_user_id(), ['campaign' => $campaign, 'rows' => OSH_Campaigns::preview($campaign)], 10 * MINUTE_IN_SECONDS);
            self::redirect('osh-campaigns', __('پیش‌نمایش آماده است.', 'omniseller-hub'));
        }
        self::redirect('osh-campaigns', __('کمپین ذخیره شد.', 'omniseller-hub'));
    }

    /** Schedules exactly the next campaign action for its current state. */
    public static function rescheduleCampaign(int $id): void
    {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('osh_campaign_start', [$id], 'omniseller-hub');
            as_unschedule_all_actions('osh_campaign_end', [$id], 'omniseller-hub');
        }
        global $wpdb;
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('campaigns') . ' WHERE id = %d', $id));
        if (!$campaign) {
            return;
        }
        $now = time();
        $start = OSH_Utils::toTimestamp($campaign->start_at);
        $end = OSH_Utils::toTimestamp($campaign->end_at);
        if ($campaign->status === 'running') {
            if ($end !== null && $end > $now) {
                as_schedule_single_action($end, 'osh_campaign_end', [$id], 'omniseller-hub');
            }
            return;
        }
        if ($campaign->status === 'scheduled' && $start !== null) {
            if ($end !== null && $end <= $now) {
                // Already expired while still scheduled: let catch-up close it truthfully.
                as_schedule_single_action($now + 1, 'osh_campaign_catchup', [], 'omniseller-hub');
                return;
            }
            as_schedule_single_action(max($now + 1, $start), 'osh_campaign_start', [$id], 'omniseller-hub');
            if ($end !== null && $end > $now) {
                // Also guard the end if the start action is delayed or lost.
                as_schedule_single_action($end, 'osh_campaign_end', [$id], 'omniseller-hub');
            }
        }
    }

    /** Ensures the server-side campaign catch-up runs even without admin page loads. */
    public static function ensureCatchupSchedule(): void
    {
        if (!function_exists('as_schedule_recurring_action') || !function_exists('as_next_scheduled_action')) {
            return;
        }
        if (as_next_scheduled_action('osh_campaign_catchup', [], 'omniseller-hub') === false) {
            as_schedule_recurring_action(time() + 60, 5 * MINUTE_IN_SECONDS, 'osh_campaign_catchup', [], 'omniseller-hub');
        }
    }

    /** Action Scheduler callback for campaign catch-up (no admin session required). */
    public static function campaignCron(): void
    {
        self::catchUpCampaigns();
    }

    public static function adminCatchUpCampaigns(): void
    {
        if (get_transient('osh_campaign_admin_catchup')) {
            return;
        }
        set_transient('osh_campaign_admin_catchup', 1, MINUTE_IN_SECONDS);
        self::catchUpCampaigns();
    }

    public static function applyCampaignHandler(): void
    {
        self::guard('osh_nonce', 'osh_apply_campaign');
        global $wpdb;
        $id = self::postInt('campaign_id', 0);
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('campaigns') . ' WHERE id = %d', $id));
        if (!$campaign) {
            self::redirect('osh-campaigns', __('کمپین پیدا نشد.', 'omniseller-hub'), 'error');
        }
        if (in_array($campaign->status, ['ended', 'cancelled'], true)) {
            self::redirect('osh-campaigns', __('کمپین پایان‌یافته یا لغوشده دوباره اعمال نمی‌شود؛ ویرایش و ذخیره آن را به پیش‌نویس برمی‌گرداند.', 'omniseller-hub'), 'error');
        }
        $now = time();
        $start = OSH_Utils::toTimestamp($campaign->start_at);
        $end = OSH_Utils::toTimestamp($campaign->end_at);
        if ($start === null || $end === null) {
            self::redirect('osh-campaigns', __('تاریخ شروع یا پایان کمپین معتبر نیست.', 'omniseller-hub'), 'error');
        }
        if ($campaign->status === 'running') {
            self::redirect('osh-campaigns', __('این کمپین در حال اجراست.', 'omniseller-hub'), 'error');
        }
        $campaignLike = $wpdb->esc_like('cmp_') . '%';
        $openRows = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM " . self::table('price_history') . " WHERE rule_id = %d AND batch_id LIKE %s AND status IN ('applied','pending','ending')", $id, $campaignLike));
        if ($openRows > 0 && $campaign->status !== 'blocked') {
            self::redirect('osh-campaigns', __('این کمپین از قبل اعمال شده است؛ اول آن را پایان بده یا بازگردانی کن.', 'omniseller-hub'), 'error');
        }
        if ($end <= $now) {
            if (in_array($campaign->status, ['scheduled', 'blocked'], true)) {
                OSH_Campaigns::expireUnapplied($campaign, 'manual_apply_expired');
                self::rescheduleCampaign($id);
            }
            self::redirect('osh-campaigns', __('زمان پایان کمپین گذشته است.', 'omniseller-hub'), 'error');
        }
        if ($start > $now) {
            $conflict = OSH_Campaigns::conflict($campaign);
            if ($conflict) {
                self::redirect('osh-campaigns', __('زمان‌بندی انجام نشد: ', 'omniseller-hub') . $conflict, 'error');
            }
            $wpdb->update(self::table('campaigns'), ['status' => 'scheduled', 'updated_at' => current_time('mysql')], ['id' => $id]);
            self::rescheduleCampaign($id);
            self::redirect('osh-campaigns', __('کمپین تا زمان شروع زمان‌بندی شد.', 'omniseller-hub'));
        }
        $result = OSH_Campaigns::apply($id);
        if (empty($result['ok'])) {
            if (!empty($result['conflict'])) {
                $wpdb->update(self::table('campaigns'), ['status' => 'blocked', 'updated_at' => current_time('mysql')], ['id' => $id]);
            }
            self::audit('campaign_failed', 'campaign', $id, ['phase' => 'apply', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            self::redirect('osh-campaigns', $result['error'] ?? __('اعمال ناموفق بود.', 'omniseller-hub'), 'error');
        }
        self::rescheduleCampaign($id);
        $type = $result['applied'] > 0 ? 'success' : 'error';
        self::redirect('osh-campaigns', sprintf(__('اعمال: %d قیمت تغییر کرد؛ %d مورد رد شد.', 'omniseller-hub'), $result['applied'], $result['skipped']), $type);
    }

    public static function endCampaignHandler(): void
    {
        self::guard('osh_nonce', 'osh_end_campaign');
        $id = self::postInt('campaign_id', 0);
        $status = self::postInput('mode', 'ended') === 'cancelled' ? 'cancelled' : 'ended';
        $result = OSH_Campaigns::end($id, $status);
        self::rescheduleCampaign($id);
        if (empty($result['ok'])) {
            self::audit('campaign_failed', 'campaign', $id, ['phase' => 'end', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان کمپین ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            self::redirect('osh-campaigns', $result['error'] ?? __('پایان کمپین ناموفق بود.', 'omniseller-hub'), 'error');
        }
        self::redirect('osh-campaigns', sprintf(__('کمپین پایان یافت: %d قیمت بازگردانده شد، %d مورد رد شد.', 'omniseller-hub'), $result['restored'], $result['skipped']));
    }

    public static function deleteCampaignHandler(): void
    {
        self::guard('osh_nonce', 'osh_delete_campaign');
        global $wpdb;
        $id = self::postInt('campaign_id', 0);
        $campaign = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('campaigns') . ' WHERE id = %d', $id));
        if (!$campaign) {
            self::redirect('osh-campaigns', __('کمپین پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $check = OSH_Campaigns::canDelete($id);
        if (!$check['ok']) {
            self::redirect('osh-campaigns', $check['reason'], 'error');
        }
        if ($wpdb->delete(self::table('campaign_products'), ['campaign_id' => $id], ['%d']) === false) {
            self::redirect('osh-campaigns', __('حذف انتخاب‌های کمپین ناموفق بود.', 'omniseller-hub'), 'error');
        }
        if ($wpdb->delete(self::table('campaigns'), ['id' => $id], ['%d']) !== 1) {
            self::redirect('osh-campaigns', __('حذف کمپین ناموفق بود.', 'omniseller-hub'), 'error');
        }
        self::audit('campaign_deleted', 'campaign', $id);
        self::rescheduleCampaign($id);
        self::redirect('osh-campaigns', __('کمپین حذف شد.', 'omniseller-hub'));
    }

    /** Safety net: applies due campaigns and closes expired ones even if the queue is not running. */
    /**
     * Cron/admin catch-up: applies due campaigns, retries blocked ones and
     * closes expired ones. Runs under one advisory lock and walks the whole
     * keyset in bounded pages with per-campaign error isolation, so one broken
     * campaign cannot stop the rest or be silently skipped by a LIMIT.
     */
    public static function catchUpCampaigns(): void
    {
        if (!self::wooActive()) {
            return;
        }
        global $wpdb;
        $lock = OSH_DB::acquireLock('campaign_catchup', 0);
        if ($lock === '') {
            return;
        }
        try {
            $table = self::table('campaigns');
            $pageSize = max(1, min(200, (int) apply_filters('osh_campaign_catchup_page_size', 50)));
            $maxPages = max(1, (int) apply_filters('osh_campaign_catchup_max_pages', 200));
            $deadline = microtime(true) + max(1, (int) apply_filters('osh_campaign_catchup_budget', 20));

            // 1. Due scheduled campaigns.
            $cursor = 0;
            for ($page = 0; $page < $maxPages && microtime(true) < $deadline; $page++) {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$table} WHERE status = 'scheduled' AND start_at <= %s AND end_at > %s AND id > %d ORDER BY id ASC LIMIT %d",
                    current_time('mysql'),
                    current_time('mysql'),
                    $cursor,
                    $pageSize
                )) ?: [];
                if (!$rows) {
                    break;
                }
                foreach ($rows as $campaign) {
                    $cursor = max($cursor, (int) $campaign->id);
                    try {
                        $result = OSH_Campaigns::apply((int) $campaign->id);
                        if (empty($result['ok'])) {
                            if (!empty($result['conflict'])) {
                                $wpdb->update($table, ['status' => 'blocked', 'updated_at' => current_time('mysql')], ['id' => (int) $campaign->id]);
                            }
                            self::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_apply', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال خودکار کمپین ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
                        }
                        self::audit('campaign_catchup_applied', 'campaign', (int) $campaign->id, $result);
                        self::rescheduleCampaign((int) $campaign->id);
                    } catch (Throwable $error) {
                        self::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_apply', 'error' => mb_substr(sanitize_text_field($error->getMessage()), 0, 200), 'isolated' => true]);
                    }
                }
                if (count($rows) < $pageSize) {
                    break;
                }
            }

            // 2. Retry blocked campaigns slowly; the conflict may have ended since.
            if (!get_transient('osh_blocked_campaign_retry')) {
                $cursor = 0;
                for ($page = 0; $page < $maxPages && microtime(true) < $deadline; $page++) {
                    $rows = $wpdb->get_results($wpdb->prepare(
                        "SELECT * FROM {$table} WHERE status = 'blocked' AND start_at <= %s AND end_at > %s AND id > %d ORDER BY id ASC LIMIT %d",
                        current_time('mysql'),
                        current_time('mysql'),
                        $cursor,
                        $pageSize
                    )) ?: [];
                    if (!$rows) {
                        break;
                    }
                    foreach ($rows as $campaign) {
                        $cursor = max($cursor, (int) $campaign->id);
                        try {
                            $result = OSH_Campaigns::apply((int) $campaign->id);
                            self::audit('campaign_blocked_retry', 'campaign', (int) $campaign->id, $result);
                            self::rescheduleCampaign((int) $campaign->id);
                        } catch (Throwable $error) {
                            self::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_retry', 'error' => mb_substr(sanitize_text_field($error->getMessage()), 0, 200), 'isolated' => true]);
                        }
                    }
                    if (count($rows) < $pageSize) {
                        break;
                    }
                }
                set_transient('osh_blocked_campaign_retry', 1, 5 * MINUTE_IN_SECONDS);
            }

            // 3. Expired scheduled/blocked/running campaigns are auto-closed; applied state is restored safely.
            $cursor = 0;
            for ($page = 0; $page < $maxPages && microtime(true) < $deadline; $page++) {
                $rows = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$table} WHERE status IN ('running','scheduled','blocked') AND end_at <= %s AND id > %d ORDER BY id ASC LIMIT %d",
                    current_time('mysql'),
                    $cursor,
                    $pageSize
                )) ?: [];
                if (!$rows) {
                    break;
                }
                foreach ($rows as $campaign) {
                    $cursor = max($cursor, (int) $campaign->id);
                    try {
                        if (in_array($campaign->status, ['scheduled', 'blocked'], true) && !OSH_Campaigns::hasAppliedState((int) $campaign->id)) {
                            $result = OSH_Campaigns::expireUnapplied($campaign, 'catchup_expired');
                            self::audit('campaign_catchup_expired', 'campaign', (int) $campaign->id, $result);
                        } else {
                            $result = OSH_Campaigns::end((int) $campaign->id, 'ended');
                            if (empty($result['ok'])) {
                                self::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_end', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان خودکار کمپین ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
                            }
                            self::audit('campaign_catchup_ended', 'campaign', (int) $campaign->id, $result);
                        }
                        self::rescheduleCampaign((int) $campaign->id);
                    } catch (Throwable $error) {
                        self::audit('campaign_failed', 'campaign', (int) $campaign->id, ['phase' => 'catchup_expire', 'error' => mb_substr(sanitize_text_field($error->getMessage()), 0, 200), 'isolated' => true]);
                    }
                }
                if (count($rows) < $pageSize) {
                    break;
                }
            }
        } finally {
            OSH_DB::releaseLock($lock);
        }
    }

    public static function campaignStart(int $id): void
    {
        global $wpdb;
        $table = self::table('campaigns');
        $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        if (!$campaign) {
            $result = OSH_Campaigns::apply($id);
            if (empty($result['ok'])) {
                self::audit('campaign_failed', 'campaign', $id, ['phase' => 'start', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            }
            self::rescheduleCampaign($id);
            self::audit('campaign_started_scheduled', 'campaign', $id, $result);
            return;
        }
        // Delayed callbacks must never apply a cancelled/ended/edited-away campaign.
        if (!in_array($campaign->status, ['scheduled', 'blocked'], true)) {
            self::audit('campaign_start_ignored', 'campaign', $id, ['status' => $campaign->status]);
            self::rescheduleCampaign($id);
            return;
        }
        $end = OSH_Utils::toTimestamp((string) $campaign->end_at);
        if ($end !== null && $end <= time()) {
            $result = OSH_Campaigns::expireUnapplied($campaign, 'scheduled_start_expired');
            if (empty($result['ok'])) {
                self::audit('campaign_failed', 'campaign', $id, ['phase' => 'start', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            }
            self::rescheduleCampaign($id);
            return;
        }
        $result = OSH_Campaigns::apply($id);
        if (empty($result['ok'])) {
            if (!empty($result['conflict'])) {
                $wpdb->update($table, ['status' => 'blocked', 'updated_at' => current_time('mysql')], ['id' => $id]);
            }
            self::audit('campaign_failed', 'campaign', $id, ['phase' => 'start', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('اعمال زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
        }
        self::rescheduleCampaign($id);
        self::audit('campaign_started_scheduled', 'campaign', $id, $result);
    }

    public static function campaignEnd(int $id): void
    {
        global $wpdb;
        $table = self::table('campaigns');
        $campaign = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        if (!$campaign) {
            $result = OSH_Campaigns::end($id, 'ended');
            if (empty($result['ok'])) {
                self::audit('campaign_failed', 'campaign', $id, ['phase' => 'end_scheduled', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
            }
            self::rescheduleCampaign($id);
            self::audit('campaign_ended_scheduled', 'campaign', $id, $result);
            return;
        }
        // A delayed end callback must not overwrite an explicit cancellation or finish a campaign that never started.
        if (in_array($campaign->status, ['cancelled', 'ended', 'draft'], true)) {
            self::audit('campaign_end_ignored', 'campaign', $id, ['status' => $campaign->status]);
            self::rescheduleCampaign($id);
            return;
        }
        if ($campaign->status === 'scheduled') {
            $end = OSH_Utils::toTimestamp((string) $campaign->end_at);
            if ($end !== null && $end <= time()) {
                $result = OSH_Campaigns::expireUnapplied($campaign, 'scheduled_end_expired');
                if (empty($result['ok'])) {
                    self::audit('campaign_failed', 'campaign', $id, ['phase' => 'end_scheduled', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
                }
                self::rescheduleCampaign($id);
                return;
            }
            self::audit('campaign_end_ignored', 'campaign', $id, ['status' => $campaign->status, 'reason' => 'not_running']);
            self::rescheduleCampaign($id);
            return;
        }
        $result = OSH_Campaigns::end($id, 'ended');
        if (empty($result['ok'])) {
            self::audit('campaign_failed', 'campaign', $id, ['phase' => 'end_scheduled', 'error' => mb_substr(sanitize_text_field((string) ($result['error'] ?? __('پایان زمان‌بندی‌شده ناموفق بود.', 'omniseller-hub'))), 0, 200)]);
        }
        self::rescheduleCampaign($id);
        self::audit('campaign_ended_scheduled', 'campaign', $id, $result);
    }

    public static function campaignBadge(): void
    {
        global $product;
        if (!$product) {
            return;
        }
        $label = (string) $product->get_meta('_osh_campaign_label');
        if ($label === '' && $product->get_parent_id()) {
            $parent = wc_get_product($product->get_parent_id());
            $label = $parent ? (string) $parent->get_meta('_osh_campaign_label') : '';
        }
        if ($label !== '') {
            echo '<span class="osh-campaign-badge">🏷 ' . esc_html($label) . '</span>';
        }
    }

    public static function frontAssets(): void
    {
        if (function_exists('is_woocommerce') && (is_woocommerce() || is_product())) {
            wp_enqueue_style('osh-front', OSH_URL . 'assets/front.css', [], OSH_VERSION);
        }
    }
    /** Hide the struck-through regular price when a campaign disables it. */
    public static function campaignSalePrice($priceHtml, $regularPrice, $salePrice)
    {
        global $product;
        if ($product && $product->get_meta('_osh_campaign_id') && !$product->get_meta('_osh_campaign_strike')) {
            return wc_price($salePrice);
        }
        return $priceHtml;
    }

    public static function pageHistory(): void
    {
        self::shell(__('تاریخچه قیمت', 'omniseller-hub'), __('همه تغییرات قیمت، کانال‌ها و تنوع‌ها', 'omniseller-hub'), function (): void {
            global $wpdb;
            $H = self::table('price_history');
            $channel = self::getKey('channel');
            $status = self::getKey('status');
            $batch = self::getText('batch');
            $paged = max(1, self::getInt('paged', 1));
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
                        <?php foreach (['applied' => __('اعمال‌شده', 'omniseller-hub'), 'undone' => __('بازگردانده', 'omniseller-hub'), 'skipped' => __('ردشده', 'omniseller-hub')] as $key => $label) : ?>
                            <option value="<?php echo esc_attr($key); ?>" <?php selected($status, $key); ?>><?php echo esc_html($label); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><?php echo esc_html__('شناسه عملیات', 'omniseller-hub'); ?><input type="text" name="batch" value="<?php echo esc_attr($batch); ?>" placeholder="<?php echo esc_attr__('شناسه عملیات', 'omniseller-hub'); ?>"></label>
                    <button class="button"><?php echo esc_html__('فیلتر', 'omniseller-hub'); ?></button>
                    <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=osh-history')); ?>"><?php echo esc_html__('پاک کردن', 'omniseller-hub'); ?></a>
                </form>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('زمان', 'omniseller-hub'); ?></th><th><?php echo esc_html__('محصول', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تنوع', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت قبل', 'omniseller-hub'); ?></th><th><?php echo esc_html__('قیمت بعد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('عملیات', 'omniseller-hub'); ?></th><th></th></tr></thead><tbody>
                <?php if (!$rows) : ?><tr class="osh-empty-row"><td colspan="9"><div class="osh-empty is-compact"><?php echo esc_html__('ردیفی با این فیلتر پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($rows as $row) : ?>
                    <?php $title = get_the_title((int) $row->product_id) ?: '#' . $row->product_id; ?>
                    <tr>
                        <td><?php echo esc_html(OSH_Utils::jdate($row->created_at)); ?></td>
                        <td><?php echo esc_html($title); ?></td>
                        <td><?php echo esc_html($row->variation_id ?: '—'); ?></td>
                        <td><?php echo esc_html(self::channelLabel((string) $row->channel_key)); ?></td>
                        <td><?php echo wp_kses_post(wc_price((float) $row->old_price)); ?></td>
                        <td><?php echo wp_kses_post(wc_price((float) $row->new_price)); ?></td>
                        <td><span class="osh-pill <?php echo $row->status === 'applied' ? 'ok' : 'muted'; ?>"><?php echo esc_html(OSH_Reports::historyStatusLabel((string) $row->status)); ?></span></td>
                        <td><code><?php echo esc_html($row->batch_id); ?></code></td>
                        <td>
                            <?php if (str_starts_with($row->batch_id, 'pb_') || str_starts_with($row->batch_id, 'bt_') || str_starts_with($row->batch_id, 'mk_')) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_undo_batch', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_undo_batch"><input type="hidden" name="batch_id" value="<?php echo esc_attr($row->batch_id); ?>"><button class="button"><?php echo esc_html__('بازگردانی دسته', 'omniseller-hub'); ?></button></form>
                            <?php elseif (str_starts_with($row->batch_id, 'ch_')) : ?>
                                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_undo_batch', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_undo_batch"><input type="hidden" name="batch_id" value="<?php echo esc_attr($row->batch_id); ?>"><button class="button"><?php echo esc_html__('بازگردانی کانال', 'omniseller-hub'); ?></button></form>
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
        self::guard('osh_nonce', 'osh_undo_batch');
        $batchId = self::postText('batch_id');
        if ($batchId === '') {
            self::redirect('osh-history', __('شناسه دسته نامعتبر است.', 'omniseller-hub'), 'error');
        }
        if (str_starts_with($batchId, 'ch_')) {
            $result = self::undoChannelBatch($batchId);
        } elseif (str_starts_with($batchId, 'pb_') || str_starts_with($batchId, 'bt_') || str_starts_with($batchId, 'mk_')) {
            $result = self::undoPriceBatch($batchId);
        } else {
            self::redirect('osh-history', __('این دسته از صفحه کمپین‌ها بازگردانی می‌شود.', 'omniseller-hub'), 'error');
            return;
        }
        self::audit('history_batch_undone', 'batch', 0, ['batch' => $batchId] + $result);
        self::redirect('osh-history', sprintf(__('بازگردانی %s: %d برگشت، %d رد شد.', 'omniseller-hub'), $batchId, $result['restored'] ?? 0, $result['skipped'] ?? 0));
    }
    public static function pageReports(): void
    {
        self::shell(__('گزارش‌ها', 'omniseller-hub'), __('تحلیل واقعی داده‌های فروشگاه و عملیات', 'omniseller-hub'), function (): void {
            global $wpdb;
            [$from, $to, $channelFilterKey, $start, $end] = self::reportFilters($_GET);
            $channelWhere = $channelFilterKey !== '' ? ' AND channel_key = %s' : '';
            $channelArgs = array_merge([$start, $end], $channelFilterKey !== '' ? [$channelFilterKey] : []);
            $channelStats = $wpdb->get_results('SELECT channel_key, COUNT(*) n, MIN(price) min_price, MAX(price) max_price, AVG(price) avg_price FROM ' . self::table('channel_prices') . ($channelFilterKey !== '' ? $wpdb->prepare(' WHERE channel_key = %s', $channelFilterKey) : '') . ' GROUP BY channel_key ORDER BY n DESC');
            $maxChannel = 1;
            foreach ($channelStats as $row) {
                $maxChannel = max($maxChannel, (int) $row->n);
            }
            $changes = $wpdb->get_results($wpdb->prepare('SELECT channel_key, status, COUNT(*) n FROM ' . self::table('price_history') . " WHERE created_at BETWEEN %s AND %s{$channelWhere} GROUP BY channel_key, status ORDER BY n DESC", ...$channelArgs));
            $totalChanges = array_sum(array_map(static fn ($row) => (int) $row->n, $changes));
            $batchStats = $wpdb->get_results($wpdb->prepare('SELECT status, COUNT(*) n, COALESCE(SUM(success),0) ok, COALESCE(SUM(failed),0) failed FROM ' . self::table('batches') . ' WHERE created_at BETWEEN %s AND %s GROUP BY status', $start, $end));
            $jobStats = $wpdb->get_results($wpdb->prepare('SELECT channel_key, status, COUNT(*) n FROM ' . self::table('jobs') . " WHERE created_at BETWEEN %s AND %s{$channelWhere} GROUP BY channel_key, status", ...$channelArgs));
            $failedJobs = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table('jobs') . " WHERE status = 'failed' AND created_at BETWEEN %s AND %s{$channelWhere} ORDER BY id DESC LIMIT 8", ...$channelArgs));
            $failedBatches = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table('batches') . ' WHERE failed > 0 AND created_at BETWEEN %s AND %s ORDER BY created_at DESC LIMIT 8', $start, $end));
            $channelCount = count($channelStats);
            $failedJobCount = 0;
            foreach ($jobStats as $row) {
                if ($row->status === 'failed') {
                    $failedJobCount += (int) $row->n;
                }
            }
            $channels = $wpdb->get_results('SELECT channel_key, label FROM ' . self::table('channels') . ' ORDER BY id');
            $salesReport = self::wooActive() ? OSH_Reports::salesReport($from, $to) : ['ok' => false, 'error' => __('ووکامرس فعال نیست.', 'omniseller-hub'), 'currencies' => [], 'orders' => 0, 'truncated' => false, 'from' => $from, 'to' => $to, 'timezone' => wp_timezone_string(), 'scanned_pages' => 0, 'max_orders' => OSH_Reports::ORDER_PAGE_SIZE * OSH_Reports::MAX_ORDER_PAGES, 'status_counts' => [], 'sources' => []];
            $campaignReport = OSH_Reports::campaignReport($from, $to, $channelFilterKey);
            $notificationSummary = OSH_Reports::notificationReport(OSH_Reports::MAX_NOTIFICATION_ROWS)['counts'];
            $campaignStatusLabels = ['draft' => __('پیش‌نویس', 'omniseller-hub'), 'scheduled' => __('زمان‌بندی‌شده', 'omniseller-hub'), 'running' => __('فعال', 'omniseller-hub'), 'blocked' => __('مسدود (تداخل)', 'omniseller-hub'), 'ended' => __('پایان‌یافته', 'omniseller-hub'), 'cancelled' => __('لغوشده', 'omniseller-hub')];
            ?>
            <form method="get" class="osh-filters">
                <input type="hidden" name="page" value="osh-reports">
                <label><?php echo esc_html__('از', 'omniseller-hub'); ?><input type="date" name="from" value="<?php echo esc_attr($from); ?>"></label>
                <label><?php echo esc_html__('تا', 'omniseller-hub'); ?><input type="date" name="to" value="<?php echo esc_attr($to); ?>"></label>
                <label><?php echo esc_html__('کانال', 'omniseller-hub'); ?><select name="channel"><option value=""><?php echo esc_html__('همه کانال‌ها', 'omniseller-hub'); ?></option><?php foreach ($channels as $channelRow) : ?><option value="<?php echo esc_attr($channelRow->channel_key); ?>" <?php selected($channelFilterKey, $channelRow->channel_key); ?>><?php echo esc_html($channelRow->label); ?></option><?php endforeach; ?></select></label>
                <button class="button"><?php echo esc_html__('اعمال فیلتر', 'omniseller-hub'); ?></button>
            </form>

            <div class="osh-tabs-nav" data-osh-tabs>
                <button type="button" class="osh-tabbtn is-active" data-osh-tab="sales"><?php echo esc_html__('فروش و منبع', 'omniseller-hub'); ?></button>
                <button type="button" class="osh-tabbtn" data-osh-tab="campaigns"><?php echo esc_html__('کمپین و اعلان', 'omniseller-hub'); ?></button>
                <button type="button" class="osh-tabbtn" data-osh-tab="prices"><?php echo esc_html__('قیمت و خروجی', 'omniseller-hub'); ?></button>
            </div>
            <div class="osh-tabpanel is-active" data-osh-panel="sales">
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
                            <div class="osh-stat stat-blue"><span><?php echo esc_html__('تعداد سفارش‌ها', 'omniseller-hub'); ?></span><strong><?php echo esc_html(number_format_i18n((int) $salesReport['orders'])); ?></strong><small><?php echo esc_html__('سفارش canonical ووکامرس', 'omniseller-hub'); ?></small></div>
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
            <div class="osh-tabpanel" data-osh-panel="campaigns">
            <section class="osh-panel">
                <h2><?php echo esc_html__('چرخه کمپین‌ها', 'omniseller-hub'); ?></h2>
                <p class="osh-help"><?php echo esc_html__('کمپین‌های دارای بازه مشترک با بازه گزارش. «اعمال‌شده فعال» ردیف‌های applied، «بازگردانده‌شده» فقط ردیف‌های undone با شاهد صریح، «ردشده» ردیف‌های skipped، «ردشده هنگام اعمال» از Audit اعمال، و «ناموفق» فقط خطاهای ثبت‌شده است. پایان یا لغو بدون شاهد بازگردانی هرگز موفق گزارش نمی‌شود و در ستون «نیازمند بررسی» با علت مشخص می‌آید. ستون‌های رویداد برای کانال انتخابی فیلتر می‌شوند، اما ستون «نیازمند بررسی» همیشه کل کمپین را در همه کانال‌ها می‌سنجد تا خطای یک کانال پنهان نماند. خطاهای Audit سطح کمپین کانال ندارند و در فیلتر کانال نیز شمرده می‌شوند.', 'omniseller-hub'); ?></p>
                <?php if (!empty($campaignReport['truncated'])) : ?><p class="osh-help"><span class="osh-pill danger"><?php echo esc_html__('فهرست محدود', 'omniseller-hub'); ?></span> <?php echo esc_html__('فقط', 'omniseller-hub'); ?> <?php echo esc_html(number_format_i18n(OSH_Reports::MAX_CAMPAIGNS)); ?> <?php echo esc_html__('کمپین اول نمایش داده شده است.', 'omniseller-hub'); ?></p><?php endif; ?>
                <table class="osh-table"><thead><tr><th><?php echo esc_html__('کمپین', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بازه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اعمال‌شده فعال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بازگردانده‌شده', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ردشده', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ردشده هنگام اعمال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ناموفق', 'omniseller-hub'); ?></th><th><?php echo esc_html__('مالکیت کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('نیازمند بررسی', 'omniseller-hub'); ?></th></tr></thead><tbody>
                <?php if (empty($campaignReport['campaigns'])) : ?><tr class="osh-empty-row"><td colspan="10"><div class="osh-empty is-compact"><?php echo esc_html__('کمپینی در این بازه پیدا نشد.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                <?php foreach ($campaignReport['campaigns'] as $campaignRow) : ?>
                    <tr>
                        <td><?php echo esc_html($campaignRow['name']); ?> <small class="muted">#<?php echo esc_html($campaignRow['id']); ?></small></td>
                        <td><span class="osh-pill <?php echo $campaignRow['status'] === 'running' ? 'ok' : 'muted'; ?>"><?php echo esc_html($campaignStatusLabels[$campaignRow['status']] ?? $campaignRow['status']); ?></span></td>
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
            <div class="osh-tabpanel" data-osh-panel="prices">
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="osh-inline">
                <?php wp_nonce_field('osh_export_price_history', 'osh_nonce'); ?>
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
                            <div class="osh-bar"><span class="osh-bar-value"><?php echo esc_html(number_format_i18n($row->n)); ?></span><svg class="osh-bar-fill" viewBox="0 0 30 100" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect x="0" y="<?php echo esc_attr(100 - $barPct); ?>" width="30" height="<?php echo esc_attr($barPct); ?>"></rect></svg><small><?php echo esc_html(self::channelLabel((string) $row->channel_key)); ?></small></div>
                        <?php endforeach; ?>
                    </div>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تعداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کمترین', 'omniseller-hub'); ?></th><th><?php echo esc_html__('میانگین', 'omniseller-hub'); ?></th><th><?php echo esc_html__('بیشترین', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php foreach ($channelStats as $row) : ?><tr><td><?php echo esc_html(self::channelLabel((string) $row->channel_key)); ?></td><td><?php echo esc_html($row->n); ?></td><td><?php echo wp_kses_post(wc_price((float) $row->min_price)); ?></td><td><?php echo wp_kses_post(wc_price((float) $row->avg_price)); ?></td><td><?php echo wp_kses_post(wc_price((float) $row->max_price)); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                </section>

                <section class="osh-panel">
                    <h2><?php echo esc_html__('تغییرات قیمت در بازه', 'omniseller-hub'); ?></h2>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تعداد', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$changes) : ?><tr class="osh-empty-row"><td colspan="3"><div class="osh-empty is-compact"><?php echo esc_html__('تغییری ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($changes as $row) : ?><tr><td><?php echo esc_html(self::channelLabel((string) $row->channel_key)); ?></td><td><span class="osh-pill <?php echo $row->status === 'applied' || $row->status === 'undone' ? 'ok' : ($row->status === 'failed' ? 'danger' : ($row->status === 'skipped' ? 'warn' : 'muted')); ?>"><?php echo esc_html(OSH_Reports::historyStatusLabel((string) $row->status)); ?></span></td><td><?php echo esc_html(number_format_i18n($row->n)); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                </section>
            </div>

            <div class="osh-grid two">
                <section class="osh-panel">
                    <h2><?php echo esc_html__('عملیات گروهی', 'omniseller-hub'); ?></h2>
                    <table class="osh-table"><thead><tr><th><?php echo esc_html__('وضعیت', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تعداد', 'omniseller-hub'); ?></th><th><?php echo esc_html__('موفق', 'omniseller-hub'); ?></th><th><?php echo esc_html__('ناموفق', 'omniseller-hub'); ?></th></tr></thead><tbody>
                    <?php if (!$batchStats) : ?><tr class="osh-empty-row"><td colspan="4"><div class="osh-empty is-compact"><?php echo esc_html__('عملیاتی ثبت نشده است.', 'omniseller-hub'); ?></div></td></tr><?php endif; ?>
                    <?php foreach ($batchStats as $row) : ?><tr><td><?php echo esc_html(self::batchStatusLabel((string) $row->status)); ?></td><td><?php echo esc_html($row->n); ?></td><td><?php echo esc_html($row->ok); ?></td><td><?php echo esc_html($row->failed); ?></td></tr><?php endforeach; ?>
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
                    <?php foreach ($jobStats as $row) : ?><tr><td><?php echo esc_html(self::channelLabel((string) $row->channel_key)); ?></td><td><?php echo esc_html(self::jobStatusLabel((string) $row->status)); ?></td><td><?php echo esc_html($row->n); ?></td></tr><?php endforeach; ?>
                    </tbody></table>
                    <?php if ($failedJobs) : ?>
                        <h3><?php echo esc_html__('خطاهای اخیر', 'omniseller-hub'); ?></h3>
                        <table class="osh-table"><thead><tr><th><?php echo esc_html__('شناسه', 'omniseller-hub'); ?></th><th><?php echo esc_html__('کانال', 'omniseller-hub'); ?></th><th><?php echo esc_html__('تلاش', 'omniseller-hub'); ?></th><th><?php echo esc_html__('خطا', 'omniseller-hub'); ?></th><th><?php echo esc_html__('اقدام', 'omniseller-hub'); ?></th></tr></thead><tbody>
                        <?php foreach ($failedJobs as $job) : ?><tr><td>#<?php echo esc_html($job->id); ?></td><td><?php echo esc_html(self::channelLabel((string) $job->channel_key)); ?></td><td><?php echo esc_html((int) $job->attempts); ?></td><td><?php echo esc_html(mb_substr((string) $job->error, 0, 120)); ?></td><td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>"><?php wp_nonce_field('osh_retry_job', 'osh_nonce'); ?><input type="hidden" name="action" value="osh_retry_job"><input type="hidden" name="job_id" value="<?php echo esc_attr($job->id); ?>"><button class="button"><?php echo esc_html__('تلاش مجدد', 'omniseller-hub'); ?></button></form></td></tr><?php endforeach; ?>
                        </tbody></table>
                    <?php endif; ?>
                </section>
            </div>
            </div>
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
        $rows = $wpdb->get_results($wpdb->prepare('SELECT id, created_at, channel_key, product_id, variation_id, old_price, new_price, status, batch_id FROM ' . self::table('price_history') . " WHERE {$where} ORDER BY id DESC LIMIT 50000", ...$args), ARRAY_A);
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
        self::guard('osh_nonce', 'osh_export_price_history');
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
        self::audit('price_history_exported', 'report', 0, ['from' => $export['from'], 'to' => $export['to'], 'channel' => $export['channel'], 'rows' => count($export['rows'])]);
        exit;
    }

    public static function saveChannelRule(): void
    {
        self::guard('osh_nonce', 'osh_save_channel_rule');
        global $wpdb;
        $channel = self::postKey('channel');
        if (!in_array($channel, ['telegram', 'bale', 'woocommerce'], true)) {
            self::redirect('osh-pricing', __('کانال نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $modeRaw = self::postInput('mode');
        $mode = in_array($modeRaw, ['percent', 'fixed', 'set'], true) ? $modeRaw : 'percent';
        $amountValue = self::postFiniteNumber('amount');
        if ($amountValue === null) {
            self::redirect('osh-pricing', __('مقدار قاعده کانال نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $amount = $mode === 'percent' ? max(-95, min(500, $amountValue)) : max(-1.0e12, min(1.0e12, $amountValue));
        $categoryId = self::postInt('category', 0);
        if ($categoryId > 0) {
            $categoryCheck = self::validatePriceCategory($categoryId);
            if (!$categoryCheck['ok']) {
                self::redirect('osh-pricing', $categoryCheck['error'], 'error');
            }
        } elseif ($categoryId < 0) {
            self::redirect('osh-pricing', __('دسته‌بندی انتخاب‌شده نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $productId = max(0, self::postInt('product', 0));
        if ($productId > 0 && (!function_exists('wc_get_product') || !wc_get_product($productId))) {
            self::redirect('osh-pricing', __('محصول انتخاب‌شده پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $inserted = $wpdb->insert(self::table('price_rules'), [
            'channel_key' => $channel,
            'category_id' => $categoryId,
            'product_id' => $productId,
            'priority' => max(0, min(1000, self::postInt('priority', 10))),
            'mode' => $mode,
            'amount' => $amount,
            'round_to' => max(1, min(1_000_000, self::postInt('round', 1000))),
            'active' => 1,
            'created_at' => current_time('mysql')
        ]);
        if (!$inserted || (int) $wpdb->insert_id <= 0) {
            self::redirect('osh-pricing', __('ثبت قاعده کانال ناموفق بود.', 'omniseller-hub'), 'error');
        }
        self::audit('channel_rule_saved', 'price_rule', (int) $wpdb->insert_id, ['channel' => $channel, 'mode' => $mode, 'amount' => $amount]);
        self::redirect('osh-pricing', __('قاعده کانال ذخیره شد.', 'omniseller-hub'));
    }

    public static function deleteChannelRule(): void
    {
        self::guard('osh_nonce', 'osh_delete_channel_rule');
        global $wpdb;
        $id = self::postInt('rule_id', 0);
        if ($id <= 0) {
            self::redirect('osh-pricing', __('قاعده کانال پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $deleted = $wpdb->delete(self::table('price_rules'), ['id' => $id], ['%d']);
        if ($deleted !== 1) {
            self::redirect('osh-pricing', __('قاعده کانال پیدا نشد یا قبلاً حذف شده است.', 'omniseller-hub'), 'error');
        }
        self::audit('channel_rule_deleted', 'price_rule', $id);
        self::redirect('osh-pricing', __('قاعده حذف شد.', 'omniseller-hub'));
    }

    public static function previewChannelRulesHandler(): void
    {
        self::guard('osh_nonce', 'osh_preview_channel_rules');
        $result = self::applyChannelRules(true, 12);
        set_transient('osh_channel_preview_' . get_current_user_id(), $result['rows'], 10 * MINUTE_IN_SECONDS);
        self::redirect('osh-pricing', sprintf(__('پیش‌نمایش %d ردیف کانال آماده است.', 'omniseller-hub'), count($result['rows'])));
    }

    public static function applyChannelRulesHandler(): void
    {
        self::guard('osh_nonce', 'osh_apply_channel_rules');
        $result = self::applyChannelRules();
        self::redirect('osh-pricing', isset($result['error']) ? $result['error'] : sprintf(__('%d قیمت کانال از %d قاعده به‌روزرسانی شد.', 'omniseller-hub'), $result['updated'], $result['rules']), isset($result['error']) ? 'error' : 'success');
    }

    /** Woo has already deducted physical stock. Retire matching main holds only. */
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
            $result = OSH_Inventory::release($order->get_id(), 'main', $item->get_product_id(), $item->get_variation_id());
            if (!$result['ok'] || $result['released']) {
                self::audit('order_settled', 'order', $order->get_id(), $result);
            }
        }
    }

    public static function releaseOrder(int $orderId): void
    {
        $result = OSH_Inventory::release($orderId);
        self::audit('order_released', 'order', $orderId, $result);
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
            self::audit('order_stock_restored', 'order', $order->get_id(), $result);
        }
    }

    public static function createManualOrderHandler(): void
    {
        self::guard('osh_nonce', 'osh_create_manual_order');
        $result = OSH_Orders::createManual($_POST);
        if (empty($result['ok'])) {
            self::redirect('osh-orders', $result['error'] ?? __('ثبت سفارش ناموفق بود.', 'omniseller-hub'), 'error');
        }
        self::audit('manual_order_created', 'order', (int) $result['order_id'], ['total' => $result['total'], 'source' => OSH_Orders::source((int) $result['order_id'])]);
        self::redirect('osh-orders', sprintf(__('سفارش دستی #%d ثبت شد.', 'omniseller-hub'), $result['order_id']));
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
        self::audit('order_refunded', 'order', $orderId, ['refund' => $refundId, 'lines' => $lines, 'release' => $release, 'sync_errors' => array_values(array_unique($errors))]);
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
        $release = $stockReduced ? OSH_Inventory::release($orderId, OSH_Inventory::PRIMARY_WAREHOUSE) : ['ok' => true, 'released' => 0];
        if (empty($release['ok'])) {
            $errors[] = $release['error'];
        }
        $result = ['ok' => !$errors, 'items' => $items, 'released' => (int) ($release['released'] ?? 0), 'stock_reduced' => $stockReduced, 'errors' => array_values(array_unique($errors))];
        self::audit('order_reconciled', 'order', $orderId, $result);
        return $result;
    }

    public static function reconcileOrderHandler(): void
    {
        self::guard('osh_nonce', 'osh_reconcile_order');
        $orderId = self::postInt('order_id', 0);
        $result = self::reconcileOrder($orderId);
        self::redirect(
            'osh-orders',
            empty($result['ok'])
                ? __('هم‌ترازی با خطا: ', 'omniseller-hub') . implode(' · ', array_slice($result['errors'], 0, 3))
                : sprintf(__('هم‌ترازی: %d قلم بررسی و %d رزرو آزاد شد.', 'omniseller-hub'), $result['items'], $result['released']),
            empty($result['ok']) ? 'error' : 'success'
        );
    }

    public static function updateOrder(): void
    {
        self::guard('osh_nonce', 'osh_update_order');
        $order = wc_get_order(self::postInt('order_id', 0));
        $status = self::postKey('status');
        if (!$order || !array_key_exists('wc-' . $status, wc_get_order_statuses())) {
            self::redirect('osh-orders', __('سفارش یا وضعیت نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $order->update_status($status, __('تغییر از OmniSeller Hub', 'omniseller-hub'));
        self::audit('order_status_changed', 'order', $order->get_id(), ['status' => $status]);
        self::redirect('osh-orders', __('وضعیت سفارش به‌روزرسانی شد.', 'omniseller-hub'));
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
        self::guard('osh_nonce', 'osh_save_automation_schedule');
        $interval = self::postKey('interval', 'off');
        if (!in_array($interval, ['off', 'hourly', 'twicedaily', 'daily'], true)) {
            $interval = 'off';
        }
        update_option('osh_automation_interval', $interval, false);
        self::scheduleAutomation();
        self::audit('automation_schedule_saved', 'rule', 0, ['interval' => $interval]);
        self::redirect('osh-automation', __('زمان‌بندی اتوماسیون ذخیره شد.', 'omniseller-hub'));
    }

    public static function saveRule(): void
    {
        self::guard('osh_nonce', 'osh_save_rule');
        global $wpdb;
        $operatorInput = self::postInput('operator');
        $operator = in_array($operatorInput, OSH_Automation::OPERATORS, true) ? $operatorInput : 'lte';
        $actionInput = self::postInput('rule_action');
        $ruleAction = in_array($actionInput, OSH_Automation::ACTIONS, true) ? $actionInput : 'notify';
        $channelKey = self::postKey('channel');
        $validChannels = array_map(static fn ($row) => (string) $row->channel_key, OSH_Automation::channels());
        if (!in_array($channelKey, $validChannels, true)) {
            self::redirect('osh-automation', __('کانال هدف قاعده نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $name = self::postText('name');
        if (trim($name) === '') {
            self::redirect('osh-automation', __('نام قاعده لازم است.', 'omniseller-hub'), 'error');
        }
        $categoryId = self::postInt('category', 0);
        if ($categoryId !== 0) {
            $categoryCheck = self::validatePriceCategory($categoryId);
            if (!$categoryCheck['ok']) {
                self::redirect('osh-automation', $categoryCheck['error'], 'error');
            }
        }
        $thresholdRaw = self::postInput('threshold');
        if ($thresholdRaw === '' || !self::postHas('threshold')) {
            self::redirect('osh-automation', __('مقدار شرط نامعتبر است.', 'omniseller-hub'), 'error');
        }
        $thresholdText = trim((string) $thresholdRaw);
        if ($thresholdText === '' || !is_numeric($thresholdText) || !is_finite((float) $thresholdText)) {
            self::redirect('osh-automation', __('مقدار شرط باید عددی باشد.', 'omniseller-hub'), 'error');
        }
        $threshold = (int) $thresholdText;
        $inserted = $wpdb->insert(self::table('rules'), [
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
            self::redirect('osh-automation', __('ثبت قاعده ناموفق بود.', 'omniseller-hub'), 'error');
        }
        self::audit('rule_saved', 'rule', (int) $wpdb->insert_id, ['operator' => $operator, 'action' => $ruleAction]);
        self::redirect('osh-automation', __('قاعده ذخیره شد.', 'omniseller-hub'));
    }

    public static function deleteRule(): void
    {
        self::guard('osh_nonce', 'osh_delete_rule');
        global $wpdb;
        $id = self::postInt('rule_id', 0);
        if ($id <= 0) {
            self::redirect('osh-automation', __('قاعده پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $rule = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('rules') . ' WHERE id = %d', $id));
        if (!$rule) {
            self::redirect('osh-automation', __('قاعده پیدا نشد یا قبلاً حذف شده است.', 'omniseller-hub'), 'error');
        }
        OSH_Automation::releaseRule($id, (string) $rule->channel_key);
        $deleted = $wpdb->delete(self::table('rules'), ['id' => $id], ['%d']);
        if ($deleted !== 1) {
            self::redirect('osh-automation', __('حذف قاعده ناموفق بود.', 'omniseller-hub'), 'error');
        }
        self::audit('rule_deleted', 'rule', $id);
        self::redirect('osh-automation', __('قاعده حذف شد.', 'omniseller-hub'));
    }

    public static function toggleRule(): void
    {
        self::guard('osh_nonce', 'osh_toggle_rule');
        global $wpdb;
        $id = self::postInt('rule_id', 0);
        $rule = $id > 0 ? $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table('rules') . ' WHERE id = %d', $id)) : null;
        if (!$rule) {
            self::redirect('osh-automation', __('قاعده پیدا نشد.', 'omniseller-hub'), 'error');
        }
        $updated = $wpdb->query($wpdb->prepare('UPDATE ' . self::table('rules') . ' SET active = 1 - active WHERE id = %d', $id));
        if ($updated !== 1) {
            self::redirect('osh-automation', __('تغییر وضعیت قاعده ناموفق بود.', 'omniseller-hub'), 'error');
        }
        if ((int) $rule->active === 1) {
            OSH_Automation::releaseRule($id, (string) $rule->channel_key);
        }
        self::audit('rule_toggled', 'rule', $id);
        self::redirect('osh-automation', __('وضعیت قاعده تغییر کرد.', 'omniseller-hub'));
    }

    public static function runRules(): void
    {
        self::guard('osh_nonce', 'osh_run_rules');
        $result = OSH_Automation::run();
        if (!empty($result['skipped'])) {
            self::redirect('osh-automation', __('اجرای خودکار دیگری در حال انجام است. لطفاً بعداً دوباره تلاش کنید.', 'omniseller-hub'), 'error');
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
        self::redirect('osh-automation', $message, !empty($result['notifications_failed']) ? 'error' : 'success');
    }

    public static function undoPricing(): void
    {
        self::guard('osh_nonce', 'osh_undo_pricing');
        if (!self::wooActive()) {
            self::redirect('osh-pricing', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $batchId = (string) get_option('osh_last_batch_id', '');
        if ($batchId === '') {
            self::redirect('osh-pricing', __('عملیاتی برای بازگردانی وجود ندارد.', 'omniseller-hub'), 'error');
        }
        $batch = OSH_Batches::get($batchId);
        if ($batch && $batch->status === 'running') {
            self::redirect('osh-pricing', __('عملیات در حال اجراست؛ پس از پایان دوباره تلاش کنید.', 'omniseller-hub'), 'error');
        }
        if ($batch && in_array($batch->status, ['pending', 'paused'], true)) {
            OSH_Batches::cancel($batchId);
        }
        $result = self::undoPriceBatch($batchId);
        delete_option('osh_last_batch_id');
        self::audit('pricing_undone', 'product_batch', 0, $result);
        self::redirect('osh-pricing', sprintf(__('بازگردانی: %d مورد برگشت، %d مورد رد شد.', 'omniseller-hub'), $result['restored'], $result['skipped']));
    }

    /**
     * Restores a batch only when the current price still equals the batch's
     * new price, so newer manual changes are never destroyed.
     *
     * @return array{batch: string, restored: int, skipped: int, total: int}
     */
    public static function undoPriceBatch(string $batchId): array
    {
        $taskId = OSH_Tasks::enqueue('undo_price', ['batch_id' => $batchId], 0);
        if ($taskId === '') {
            return ['batch' => $batchId, 'restored' => 0, 'skipped' => 0, 'total' => 0, 'error' => __('ثبت کار بازگردانی ناموفق بود.', 'omniseller-hub')];
        }
        OSH_Tasks::drain($taskId, 10000, 100);
        $task = OSH_Tasks::get($taskId);
        $state = $task ? (json_decode((string) $task->payload, true) ?: []) : [];
        return [
            'batch' => $batchId,
            'restored' => (int) ($state['restored'] ?? 0),
            'skipped' => (int) ($state['skipped'] ?? 0),
            'total' => (int) ($state['total'] ?? 0),
        ];
    }

    public static function adjustInventory(): void
    {
        self::guard('osh_nonce', 'osh_adjust_inventory');
        $productId = self::postInt('product_id', 0);
        $variationId = self::postInt('variation_id', 0);
        $warehouse = self::postKey('warehouse', 'main') ?: 'main';
        $delta = self::postInt('delta', 0);
        $reason = self::postText('reason');
        if (!$productId || !wc_get_product($productId)) {
            self::redirect('osh-inventory', __('محصول نامعتبر است.', 'omniseller-hub'), 'error');
        }
        if ($delta === 0) {
            self::redirect('osh-inventory', __('مقدار تغییر صفر است.', 'omniseller-hub'), 'error');
        }
        $result = $warehouse === OSH_Inventory::PRIMARY_WAREHOUSE
            ? OSH_Inventory::adjustWooStock($productId, $variationId, $delta, $reason)
            : OSH_Inventory::adjustStock($productId, $variationId, $warehouse, $delta, $reason);
        if (empty($result['ok'])) {
            self::redirect('osh-inventory', $result['error'] ?? __('تعدیل ناموفق بود.', 'omniseller-hub'), 'error');
        }
        self::audit('inventory_adjusted', 'product', $productId, ['variation' => $variationId, 'warehouse' => $warehouse, 'delta' => $delta, 'old' => $result['old'], 'new' => $result['new'], 'reason' => $reason]);
        self::redirect('osh-inventory', sprintf(__('انبار %s: %d → %d', 'omniseller-hub'), $warehouse, $result['old'], $result['new']));
    }

    public static function setAllocationHandler(): void
    {
        self::guard('osh_nonce', 'osh_set_allocation');
        $result = OSH_Allocations::set(
            self::postInt('product_id', 0),
            self::postInt('variation_id', 0),
            self::postKey('channel'),
            self::postInt('allocated', 0)
        );
        self::redirect('osh-inventory', empty($result['ok']) ? ($result['error'] ?? __('ثبت سهم ناموفق بود.', 'omniseller-hub')) : sprintf(__('سهم کانال: %d.', 'omniseller-hub'), $result['allocated']), empty($result['ok']) ? 'error' : 'success');
    }

    public static function deleteAllocationHandler(): void
    {
        self::guard('osh_nonce', 'osh_delete_allocation');
        $removed = OSH_Allocations::remove(self::postInt('allocation_id', 0));
        self::redirect('osh-inventory', $removed ? __('سهم کانال حذف شد.', 'omniseller-hub') : __('سهم کانال پیدا نشد.', 'omniseller-hub'), $removed ? 'success' : 'error');
    }

    public static function syncInventory(): void
    {
        self::guard('osh_nonce', 'osh_sync_inventory');
        if (!self::wooActive()) {
            self::redirect('osh-inventory', __('ووکامرس فعال نیست.', 'omniseller-hub'), 'error');
        }
        $result = OSH_Inventory::syncAll();
        self::audit('inventory_synced', 'inventory', 0, $result);
        $message = sprintf(__('موجودی %d محصول در %d صفحه بررسی شد؛ %d ردیف مطابق ووکامرس شد (رزروها حفظ شدند).', 'omniseller-hub'), $result['products'], $result['pages'], $result['rows']);
        if ($result['errors']) {
            self::redirect('osh-inventory', $message . sprintf(__(' %d مورد ناموفق بود؛ جزئیات در تاریخچه عملیات ثبت شد.', 'omniseller-hub'), $result['errors']), 'error');
        }
        self::redirect('osh-inventory', $message);
    }

}

register_activation_hook(OSH_FILE, [OSH_Plugin::class, 'activate']);
register_deactivation_hook(OSH_FILE, [OSH_Plugin::class, 'deactivate']);
// HPOS must be declared before WooCommerce fires this hook.
add_action('before_woocommerce_init', [OSH_Plugin::class, 'declareHpos']);
// These must be registered while the plugin file loads: OSH_Plugin::init() runs on
// init priority 20, so adding init callbacks from there would be too late to fire.
add_action('init', [OSH_Tracking::class, 'capture'], 5);
add_action('init', [OSH_Plugin::class, 'ensureCatchupSchedule'], 10);
// After WooCommerce has registered its product types (init 5) and statuses (init 9).
add_action('init', [OSH_Plugin::class, 'init'], 20);
