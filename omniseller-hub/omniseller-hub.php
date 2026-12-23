<?php
/**
 * Plugin Name: OmniSeller Hub
 * Plugin URI:  https://github.com/mahditak-coder
 * Description: مرکز فرماندهی چندکاناله برای مدیریت محصول، قیمت، موجودی، انتشار و سفارش‌های ووکامرس همراه با اتصال تلگرام و بله.
 * Version:     1.17.0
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

define('OSH_VERSION', '1.17.0');
define('OSH_FILE', __FILE__);
define('OSH_DIR', plugin_dir_path(__FILE__));
define('OSH_URL', plugin_dir_url(__FILE__));

require_once OSH_DIR . 'includes/class-osh-pricing.php';
require_once OSH_DIR . 'includes/class-osh-db.php';
require_once OSH_DIR . 'includes/class-osh-connectors.php';
require_once OSH_DIR . 'includes/class-osh-upgrades.php';
require_once OSH_DIR . 'includes/class-osh-inventory.php';
require_once OSH_DIR . 'includes/class-osh-orders.php';
require_once OSH_DIR . 'includes/class-osh-channel-state.php';
require_once OSH_DIR . 'includes/class-osh-operations.php';
require_once OSH_DIR . 'includes/class-osh-automation.php';
require_once OSH_DIR . 'includes/class-osh-campaigns.php';
require_once OSH_DIR . 'includes/class-osh-batches.php';
require_once OSH_DIR . 'includes/class-osh-tasks.php';
require_once OSH_DIR . 'includes/class-osh-publication.php';
require_once OSH_DIR . 'includes/class-osh-campaign-announcements.php';
require_once OSH_DIR . 'includes/class-osh-utils.php';
require_once OSH_DIR . 'includes/class-osh-reports.php';
require_once OSH_DIR . 'includes/class-osh-tracking.php';
require_once OSH_DIR . 'includes/class-osh-templates.php';
require_once OSH_DIR . 'includes/class-osh-media.php';
require_once OSH_DIR . 'includes/class-osh-admin-ui.php';
require_once OSH_DIR . 'includes/class-osh-admin-products.php';
require_once OSH_DIR . 'includes/class-osh-admin-campaigns.php';
require_once OSH_DIR . 'includes/class-osh-admin-reports.php';
require_once OSH_DIR . 'includes/class-osh-admin-channels.php';
require_once OSH_DIR . 'includes/class-osh-admin-operations.php';
require_once OSH_DIR . 'includes/class-osh-queue.php';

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
        if (get_option('osh_legacy_secrets_cleaned') !== '1') {
            self::scrubLegacyChannelSecrets();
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
        add_action('admin_post_osh_sync_repair', [self::class, 'syncRepairHandler']);
        add_action('admin_post_osh_sync_retry_jobs', [self::class, 'syncRetryJobsHandler']);
        add_action('admin_post_osh_sync_recover', [self::class, 'syncRecoverHandler']);
        add_action('admin_post_osh_publication_preview', [OSH_Publication::class, 'previewHandler']);
        add_action('admin_post_osh_publication_start', [OSH_Publication::class, 'startHandler']);
        add_action('admin_post_osh_publication_auto', [OSH_Publication::class, 'autoHandler']);
        add_action('admin_post_osh_publication_task', [OSH_Publication::class, 'taskHandler']);
        add_action('admin_post_osh_announcement_preview', [OSH_Campaign_Announcements::class, 'previewHandler']);
        add_action('admin_post_osh_announcement_publish', [OSH_Campaign_Announcements::class, 'publishHandler']);
        add_action('admin_post_osh_announcement_retry', [OSH_Campaign_Announcements::class, 'retryHandler']);
        add_action('admin_post_osh_announcement_policy', [OSH_Campaign_Announcements::class, 'policyHandler']);
        add_action('transition_post_status', [OSH_Publication::class, 'transitionPostStatus'], 20, 3);
        add_action('woocommerce_new_product', [OSH_Publication::class, 'autoPublishNewProductHook'], 30, 2);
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
            if (!current_user_can(self::CAP)) {
                return;
            }
            OSH_Batches::recover();
        });
        add_action('admin_init', static function (): void {
            if (!current_user_can(self::CAP)) {
                return;
            }
            OSH_Tasks::recover();
        });
        add_action('admin_init', static function (): void {
            if (!current_user_can(self::CAP)) {
                return;
            }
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
        self::loadTranslations();
        if (!OSH_Upgrades::ensure(true)) {
            wp_die(esc_html(OSH_Upgrades::message()));
        }
        self::scrubLegacyChannelSecrets();
        OSH_Queue::reschedulePending();
        OSH_Admin_Operations::scheduleAutomation();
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
            category_ids varchar(190) NOT NULL DEFAULT '',
            show_label tinyint(1) NOT NULL DEFAULT 1,
            show_strikethrough tinyint(1) NOT NULL DEFAULT 1,
            status varchar(20) NOT NULL DEFAULT 'DRAFT',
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
        ) $charset;
        CREATE TABLE {$p}campaign_announcements (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            campaign_id bigint(20) unsigned NOT NULL,
            template varchar(32) NOT NULL DEFAULT 'before_after',
            channels varchar(190) NOT NULL DEFAULT '',
            link_mode varchar(20) NOT NULL DEFAULT 'channel',
            status varchar(20) NOT NULL DEFAULT 'pending',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY campaign (campaign_id),
            KEY status (status)
        ) $charset;
        CREATE TABLE {$p}campaign_announcement_parts (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            announcement_id bigint(20) unsigned NOT NULL,
            channel_key varchar(64) NOT NULL,
            part_no int(11) NOT NULL DEFAULT 1,
            parts_total int(11) NOT NULL DEFAULT 1,
            text longtext NULL,
            buttons longtext NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            remote_id varchar(190) NOT NULL DEFAULT '',
            job_id bigint(20) unsigned NOT NULL DEFAULT 0,
            error text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY announcement_part (announcement_id, channel_key, part_no),
            KEY status (status)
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

    public static function seedChannels(): void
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

    /** Version string for module classes and templates. */
    public static function version(): string
    {
        return OSH_VERSION;
    }

    /** URL of an asset inside the runtime plugin directory. */
    public static function assetUrl(string $path): string
    {
        return OSH_URL . 'assets/' . ltrim($path, '/');
    }

    /** Reads a scalar request value with WordPress slashes removed; array-shaped input never leaks through. */
    public static function scalarInput(array $source, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $source) || !is_scalar($source[$key])) {
            return $default;
        }
        return (string) wp_unslash((string) $source[$key]);
    }

    public static function arrayInput(array $source, string $key): array
    {
        return array_key_exists($key, $source) && is_array($source[$key]) ? $source[$key] : [];
    }

    public static function hasInput(array $source, string $key): bool
    {
        return array_key_exists($key, $source) && is_scalar($source[$key]);
    }

    public static function getInput(string $key, string $default = ''): string
    {
        return self::scalarInput($_GET, $key, $default);
    }

    public static function postInput(string $key, string $default = ''): string
    {
        return self::scalarInput($_POST, $key, $default);
    }

    public static function getText(string $key, string $default = ''): string
    {
        return sanitize_text_field(self::getInput($key, $default));
    }

    public static function postText(string $key, string $default = ''): string
    {
        return sanitize_text_field(self::postInput($key, $default));
    }

    public static function getKey(string $key, string $default = ''): string
    {
        return sanitize_key(self::getInput($key, $default));
    }

    public static function postKey(string $key, string $default = ''): string
    {
        return sanitize_key(self::postInput($key, $default));
    }

    public static function getInt(string $key, int $default = 0): int
    {
        return (int) self::getInput($key, (string) $default);
    }

    public static function postInt(string $key, int $default = 0): int
    {
        return (int) self::postInput($key, (string) $default);
    }

    /** Rejects array-shaped numeric input instead of silently substituting a valid default. */
    public static function postFiniteNumber(string $key, float $default = 0.0): ?float
    {
        if (!array_key_exists($key, $_POST)) {
            return is_finite($default) ? $default : null;
        }
        return self::parseFiniteNumber(self::postInput($key));
    }

    public static function getAbsint(string $key, int $default = 0): int
    {
        return absint(self::getInput($key, (string) $default));
    }

    public static function postAbsint(string $key, int $default = 0): int
    {
        return absint(self::postInput($key, (string) $default));
    }

    public static function postArray(string $key): array
    {
        return self::arrayInput($_POST, $key);
    }

    public static function postHas(string $key): bool
    {
        return self::hasInput($_POST, $key);
    }

    public static function postBool(string $key): bool
    {
        return (bool) self::postInput($key);
    }

    public static function hasUpload(string $field): bool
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
    public static function postIdList(string $key): array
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
    public static function postKeyList(string $key): array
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
        $details = self::sanitizeAuditDetails($details);
        $wpdb->insert(self::table('audit'), [
            'created_at' => current_time('mysql'),
            'user_id' => get_current_user_id(),
            'action' => $action,
            'object_type' => $objectType,
            'object_id' => $objectId,
            'details' => wp_json_encode($details, JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Removes sensitive keys/values from audit details before persistence.
     * Connector errors are already token-redacted; this is defense in depth for
     * any caller that accidentally passes credentials or pasted secrets.
     */
    public static function sanitizeAuditDetails($value, string $key = '')
    {
        if ($key !== '' && !str_starts_with($key, 'has_') && preg_match('/(^|_)(token|password|passwd|secret|api_key|apikey|authorization|auth_key|cookie|access_token|refresh_token|chat_id)($|_)/i', $key)) {
            return '[REDACTED]';
        }
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && !str_starts_with($k, 'has_') && preg_match('/(^|_)(token|password|passwd|secret|api_key|apikey|authorization|auth_key|cookie|access_token|refresh_token|chat_id)($|_)/i', $k)) {
                    $clean[$k] = '[REDACTED]';
                    continue;
                }
                $clean[$k] = self::sanitizeAuditDetails($v, is_string($k) ? $k : '');
            }
            return $clean;
        }
        if (is_string($value)) {
            $value = preg_replace('/\b\d{6,12}:[A-Za-z0-9_-]{20,}\b/u', '[REDACTED]', $value) ?? $value;
            $value = preg_replace('/bot\d+:[A-Za-z0-9_-]+/i', 'bot[REDACTED]', $value) ?? $value;
            $value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i', 'Bearer [REDACTED]', $value) ?? $value;
            $value = preg_replace('/\benc:[A-Za-z0-9+\/=]{20,}/', 'enc:[REDACTED]', $value) ?? $value;
            return mb_substr($value, 0, 500);
        }
        return $value;
    }

    public static function key(): string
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
        $raw = base64_decode(substr($stored, 4), true);
        $macBytes = defined('SODIUM_CRYPTO_SECRETBOX_MACBYTES') ? (int) SODIUM_CRYPTO_SECRETBOX_MACBYTES : 16;
        if (!is_string($raw) || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + $macBytes) {
            return '';
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        try {
            $plain = sodium_crypto_secretbox_open($box, $nonce, self::key());
        } catch (Throwable $error) {
            return '';
        }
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

    /**
     * Removes legacy plaintext or undecryptable channel tokens and deactivates
     * those channels. Runs once after upgrade/activation.
     *
     * @return string[] channel keys that were cleaned
     */
    public static function scrubLegacyChannelSecrets(): array
    {
        $changed = [];
        foreach (['telegram', 'bale'] as $key) {
            $channel = self::channel($key);
            if (!$channel) {
                continue;
            }
            $settings = json_decode((string) $channel->settings, true);
            $settings = is_array($settings) ? $settings : [];
            $token = (string) ($settings['token'] ?? '');
            if ($token === '') {
                continue;
            }
            $invalid = !str_starts_with($token, 'enc:');
            if (!$invalid && function_exists('sodium_crypto_secretbox_open') && self::key() !== '') {
                $invalid = self::decrypt($token) === '';
            }
            if ($invalid) {
                unset($settings['token']);
                self::updateChannel($key, $settings, 'inactive');
                delete_option('osh_' . $key . '_verification');
                $changed[] = $key;
            }
        }
        update_option('osh_legacy_secrets_cleaned', '1', false);
        if ($changed) {
            self::audit('legacy_channel_secrets_removed', 'channel', 0, ['channels' => $changed]);
        }
        return $changed;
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

    /** Outputs a nonce field with a unique DOM id so multiple forms on one page stay valid HTML. */
    public static function nonceField(string $action, string $name = 'osh_nonce'): void
    {
        static $counter = 0;
        $counter++;
        echo '<input type="hidden" id="' . esc_attr($name . '_' . $counter) . '" name="' . esc_attr($name) . '" value="' . esc_attr(wp_create_nonce($action)) . '" />';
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


    /** Persian label for a channel key shown anywhere in the admin UI. */
    /** Persian label for a WooCommerce stock status. */
    public static function stockStatusLabel(string $status): string
    {
        return match ($status) {
            'instock' => __('موجود', 'omniseller-hub'),
            'outofstock' => __('ناموجود', 'omniseller-hub'),
            'onbackorder' => __('پیش‌سفارش', 'omniseller-hub'),
            default => $status,
        };
    }

    /** Persian label for a WooCommerce product status. */
    public static function productStatusLabel(string $status): string
    {
        return match ($status) {
            'publish' => __('منتشرشده', 'omniseller-hub'),
            'draft' => __('پیش‌نویس', 'omniseller-hub'),
            'pending' => __('در انتظار', 'omniseller-hub'),
            'private' => __('خصوصی', 'omniseller-hub'),
            'future' => __('زمان‌بندی‌شده', 'omniseller-hub'),
            default => $status,
        };
    }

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
            'channel_published' => __('انتشار در کانال', 'omniseller-hub'),
            'channel_publish_failed' => __('خطای انتشار در کانال', 'omniseller-hub'),
            'channel_synced' => __('همگام‌سازی پیام کانال', 'omniseller-hub'),
            'channel_sync_failed' => __('خطای همگام‌سازی کانال', 'omniseller-hub'),
            'channel_message_deleted' => __('حذف پیام کانال', 'omniseller-hub'),
            'channel_message_delete_failed' => __('خطای حذف پیام کانال', 'omniseller-hub'),
            'channel_state_changed' => __('تغییر وضعیت کانال', 'omniseller-hub'),
            'channel_unpublish_queued' => __('صف حذف پیام کانال', 'omniseller-hub'),
            'job_cancelled' => __('لغو ارسال', 'omniseller-hub'),
            'jobs_marked_unknown' => __('نامشخص‌شدن ارسال‌های ناتمام', 'omniseller-hub'),
            'telegram_saved' => __('ذخیره تنظیمات تلگرام', 'omniseller-hub'),
            'bale_saved' => __('ذخیره تنظیمات بله', 'omniseller-hub'),
            'telegram_test' => __('آزمایش اتصال تلگرام', 'omniseller-hub'),
            'bale_test' => __('آزمایش اتصال بله', 'omniseller-hub'),
            'telegram_publish_queued' => __('صف انتشار در تلگرام', 'omniseller-hub'),
            'bale_publish_queued' => __('صف انتشار در بله', 'omniseller-hub'),
            'product_media_saved' => __('ذخیره رسانه محصول', 'omniseller-hub'),
            'product_media_rejected' => __('رد رسانه محصول', 'omniseller-hub'),
            'general_saved' => __('ذخیره تنظیمات عمومی', 'omniseller-hub'),
            'history_batch_undone' => __('بازگردانی دسته قیمت', 'omniseller-hub'),
            'inventory_adjusted' => __('تعدیل موجودی', 'omniseller-hub'),
            'inventory_synced' => __('همگام‌سازی موجودی', 'omniseller-hub'),
            'job_processed' => __('پردازش ارسال', 'omniseller-hub'),
            'job_finalize_warning' => __('هشدار تکمیل رزرو ارسال', 'omniseller-hub'),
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
            'automation_notify_recovered' => __('بازیابی اعلان ایمیل نیمه‌کاره', 'omniseller-hub'),
            'automation_run' => __('اجرای قواعد خودکار', 'omniseller-hub'),
            'automation_unblocked' => __('رفع مسدودی خودکار', 'omniseller-hub'),
            'campaign_applied' => __('اعمال کمپین', 'omniseller-hub'),
            'campaign_announcement_created' => __('ایجاد اطلاعیه کمپین', 'omniseller-hub'),
            'campaign_announcement_end_failed' => __('خطای پایان اطلاعیه کمپین', 'omniseller-hub'),
            'campaign_announcement_end_policy' => __('اعمال سیاست پایان اطلاعیه', 'omniseller-hub'),
            'campaign_announcement_policy' => __('ذخیره سیاست اطلاعیه کمپین', 'omniseller-hub'),
            'campaign_announcement_retry' => __('تلاش مجدد اطلاعیه کمپین', 'omniseller-hub'),
            'publication_auto_saved' => __('ذخیره انتشار خودکار محصول جدید', 'omniseller-hub'),
            'publication_bulk_queued' => __('صف انتشار گروهی', 'omniseller-hub'),
            'publication_task_action' => __('اقدام کار انتشار گروهی', 'omniseller-hub'),
            'legacy_channel_secrets_removed' => __('حذف توکن‌های قدیمی ناامن کانال‌ها', 'omniseller-hub'),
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
            'announce_campaign' => __('انتشار اطلاعیه کمپین', 'omniseller-hub'),
            'announce_campaign_edit' => __('ویرایش اطلاعیه کمپین', 'omniseller-hub'),
            'noop' => __('آزمایشی', 'omniseller-hub'),
        ][$action] ?? $action;
    }

    /** Persian label for an internal batch type. */
    public static function batchTypeLabel(string $type): string
    {
        return ['price' => __('قیمت گروهی', 'omniseller-hub'), 'inventory' => __('موجودی گروهی', 'omniseller-hub')][$type] ?? __('عملیات گروهی', 'omniseller-hub');
    }


    /* ---------- admin shell ---------- */









    /* ---------- pages ---------- */




















    /* ---------- publication templates ---------- */












    /* ---------- queue ---------- */
































    /* ---------- handlers ---------- */









    /** @return string[] */
    public static function messagingChannelKeys(): array
    {
        return ['telegram', 'bale'];
    }
























    /** Safety net: applies due campaigns and closes expired ones even if the queue is not running. */






































    public static function adminBodyClass($classes)
    {
        return OSH_Admin_UI::adminBodyClass($classes);
    }

    public static function menuParent($parentFile)
    {
        return OSH_Admin_UI::menuParent($parentFile);
    }

    public static function menuSubmenu($submenuFile)
    {
        return OSH_Admin_UI::menuSubmenu($submenuFile);
    }

    public static function menu(): void
    {
        OSH_Admin_UI::menu();
    }

    public static function assets(string $hook): void
    {
        OSH_Admin_UI::assets($hook);
    }

    public static function wooNotice(): void
    {
        OSH_Admin_UI::wooNotice();
    }

    public static function notice(): void
    {
        OSH_Admin_UI::notice();
    }

    public static function shell(string $title, string $subtitle, callable $render): void
    {
        OSH_Admin_UI::shell($title, $subtitle, $render);
    }

    public static function pageDashboard(): void
    {
        OSH_Admin_UI::pageDashboard();
    }

    public static function pageSettings(): void
    {
        OSH_Admin_UI::pageSettings();
    }

    public static function saveGeneral(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_general');
        OSH_Admin_UI::saveGeneral();
    }

    public static function pageGuide(): void
    {
        OSH_Admin_UI::pageGuide();
    }

    public static function pagePricing(): void
    {
        OSH_Admin_Products::pagePricing();
    }

    public static function saveProductMedia(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_product_media');
        OSH_Admin_Products::saveProductMedia();
    }

    public static function ajaxProductSearch(): void
    {
        OSH_Admin_Products::ajaxProductSearch();
    }

    public static function pageInventory(): void
    {
        OSH_Admin_Products::pageInventory();
    }

    public static function applyPricing(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_apply_pricing');
        OSH_Admin_Products::applyPricing();
    }

    public static function applyPriceBatch(array $options): array
    {
        return OSH_Admin_Products::applyPriceBatch($options);
    }

    /** @param int|int[] $category */
    public static function validatePriceCategory($category): array
    {
        return OSH_Admin_Products::validatePriceCategory($category);
    }

    public static function parseFiniteNumber($raw): ?float
    {
        return OSH_Admin_Products::parseFiniteNumber($raw);
    }

    public static function batchStatusData(int $limit = 8): array
    {
        return OSH_Admin_Products::batchStatusData($limit);
    }

    public static function ajaxBatchStatus(): void
    {
        OSH_Admin_Products::ajaxBatchStatus();
    }

    public static function batchRetryHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_batch_retry');
        OSH_Admin_Products::batchRetryHandler();
    }

    public static function batchAction(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_batch_action');
        OSH_Admin_Products::batchAction();
    }

    public static function saveChannelRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_channel_rule');
        OSH_Admin_Products::saveChannelRule();
    }

    public static function deleteChannelRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_delete_channel_rule');
        OSH_Admin_Products::deleteChannelRule();
    }

    public static function previewChannelRulesHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_preview_channel_rules');
        OSH_Admin_Products::previewChannelRulesHandler();
    }

    public static function applyChannelRulesHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_apply_channel_rules');
        OSH_Admin_Products::applyChannelRulesHandler();
    }

    public static function undoPricing(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_undo_pricing');
        OSH_Admin_Products::undoPricing();
    }

    public static function undoPriceBatch(string $batchId): array
    {
        return OSH_Admin_Products::undoPriceBatch($batchId);
    }

    public static function adjustInventory(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_adjust_inventory');
        OSH_Admin_Products::adjustInventory();
    }

    public static function syncInventory(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_sync_inventory');
        OSH_Admin_Products::syncInventory();
    }

    public static function applyChannelRules(bool $dryRun = false, int $limit = 0): array
    {
        return OSH_Admin_Products::applyChannelRules($dryRun, $limit);
    }

    public static function channelPrice(int $productId, string $channel, int $variationId = 0): ?float
    {
        return OSH_Admin_Products::channelPrice($productId, $channel, $variationId);
    }

    public static function channelPriceRow(int $productId, string $channel, int $variationId = 0): ?object
    {
        return OSH_Admin_Products::channelPriceRow($productId, $channel, $variationId);
    }

    public static function backfillChannelOwners(): array
    {
        return OSH_Admin_Products::backfillChannelOwners();
    }

    public static function channelRulePrice(int $productId, int $variationId, string $channel): ?array
    {
        return OSH_Admin_Products::channelRulePrice($productId, $variationId, $channel);
    }

    public static function channelCaption($product, string $channel, int $templateId = 0, string $override = ''): string
    {
        return OSH_Admin_Products::channelCaption($product, $channel, $templateId, $override);
    }

    public static function telegramCaption($product): string
    {
        return OSH_Admin_Products::telegramCaption($product);
    }

    public static function channelPriceText($product, string $channel): string
    {
        return OSH_Admin_Products::channelPriceText($product, $channel);
    }

    public static function undoChannelBatch(string $batchId): array
    {
        return OSH_Admin_Products::undoChannelBatch($batchId);
    }

    public static function undoChannelPricesHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_undo_channel_prices');
        OSH_Admin_Products::undoChannelPricesHandler();
    }

    public static function pageCampaigns(): void
    {
        OSH_Admin_Campaigns::pageCampaigns();
    }

    public static function parseCampaignVariations($raw): array
    {
        return OSH_Admin_Campaigns::parseCampaignVariations($raw);
    }

    public static function saveCampaign(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_campaign');
        OSH_Admin_Campaigns::saveCampaign();
    }

    public static function rescheduleCampaign(int $id): void
    {
        OSH_Admin_Campaigns::rescheduleCampaign($id);
    }

    public static function ensureCatchupSchedule(): void
    {
        OSH_Admin_Campaigns::ensureCatchupSchedule();
    }

    public static function campaignCron(): void
    {
        OSH_Admin_Campaigns::campaignCron();
    }

    public static function adminCatchUpCampaigns(): void
    {
        OSH_Admin_Campaigns::adminCatchUpCampaigns();
    }

    public static function applyCampaignHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_apply_campaign');
        OSH_Admin_Campaigns::applyCampaignHandler();
    }

    public static function endCampaignHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_end_campaign');
        OSH_Admin_Campaigns::endCampaignHandler();
    }

    public static function deleteCampaignHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_delete_campaign');
        OSH_Admin_Campaigns::deleteCampaignHandler();
    }

    public static function catchUpCampaigns(): void
    {
        OSH_Admin_Campaigns::catchUpCampaigns();
    }

    public static function campaignStart(int $id): void
    {
        OSH_Admin_Campaigns::campaignStart($id);
    }

    public static function campaignEnd(int $id): void
    {
        OSH_Admin_Campaigns::campaignEnd($id);
    }

    public static function campaignBadge(): void
    {
        OSH_Admin_Campaigns::campaignBadge();
    }

    public static function frontAssets(): void
    {
        OSH_Admin_Campaigns::frontAssets();
    }

    public static function campaignSalePrice($priceHtml, $regularPrice, $salePrice)
    {
        return OSH_Admin_Campaigns::campaignSalePrice($priceHtml, $regularPrice, $salePrice);
    }

    public static function pageReports(): void
    {
        OSH_Admin_Reports::pageReports();
    }

    public static function reportFilters(array $input): array
    {
        return OSH_Admin_Reports::reportFilters($input);
    }

    public static function csvSafeCell($value): string
    {
        return OSH_Admin_Reports::csvSafeCell($value);
    }

    public static function priceHistoryExport(array $input): array
    {
        return OSH_Admin_Reports::priceHistoryExport($input);
    }

    public static function exportPriceHistory(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_export_price_history');
        OSH_Admin_Reports::exportPriceHistory();
    }

    public static function pageHistory(): void
    {
        OSH_Admin_Reports::pageHistory();
    }

    public static function undoBatchHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_undo_batch');
        OSH_Admin_Reports::undoBatchHandler();
    }

    public static function pageChannels(): void
    {
        OSH_Admin_Channels::pageChannels();
    }

    public static function pageTemplates(): void
    {
        OSH_Admin_Channels::pageTemplates();
    }

    public static function saveTemplateHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_template');
        OSH_Admin_Channels::saveTemplateHandler();
    }

    public static function previewTemplateHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_preview_template');
        OSH_Admin_Channels::previewTemplateHandler();
    }

    public static function deleteTemplateHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_delete_template');
        OSH_Admin_Channels::deleteTemplateHandler();
    }

    public static function duplicateTemplateHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_duplicate_template');
        OSH_Admin_Channels::duplicateTemplateHandler();
    }

    public static function setTemplateDefaultHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_set_template_default');
        OSH_Admin_Channels::setTemplateDefaultHandler();
    }

    public static function restoreTemplatesHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_restore_templates');
        OSH_Admin_Channels::restoreTemplatesHandler();
    }

    public static function saveTemplateSettings(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_template_settings');
        OSH_Admin_Channels::saveTemplateSettings();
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
        OSH_Admin_Channels::previewMessaging($key);
    }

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
        self::guard('osh_nonce', 'osh_save_' . $key);
        OSH_Admin_Channels::saveMessagingChannel($key);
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
        OSH_Admin_Channels::testMessagingChannel($key);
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
        OSH_Admin_Channels::publishMessagingChannel($key);
    }

    public static function canPublish(int $productId, string $channel, bool $checkTemplate = true, int $templateId = 0): array
    {
        return OSH_Admin_Channels::canPublish($productId, $channel, $checkTemplate, $templateId);
    }

    public static function readiness(int $productId, string $channel, int $templateId = 0): array
    {
        return OSH_Admin_Channels::readiness($productId, $channel, $templateId);
    }

    public static function pageSync(): void
    {
        OSH_Admin_Operations::pageSync();
    }

    public static function syncRepairHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_sync_repair');
        OSH_Admin_Operations::syncRepairHandler();
    }

    public static function syncRepair(): array
    {
        return OSH_Admin_Operations::syncRepair();
    }

    public static function syncRetryJobsHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_sync_retry_jobs');
        OSH_Admin_Operations::syncRetryJobsHandler();
    }

    public static function syncRetryJobs(int $limit = 20): int
    {
        return OSH_Admin_Operations::syncRetryJobs($limit);
    }

    public static function syncRecoverHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_sync_recover');
        OSH_Admin_Operations::syncRecoverHandler();
    }

    public static function syncRecover(): array
    {
        return OSH_Admin_Operations::syncRecover();
    }

    public static function pageOrders(): void
    {
        OSH_Admin_Operations::pageOrders();
    }

    public static function pageAutomation(): void
    {
        OSH_Admin_Operations::pageAutomation();
    }

    public static function attributeOrder($order): void
    {
        OSH_Admin_Operations::attributeOrder($order);
    }

    public static function settleOrder($order): void
    {
        OSH_Admin_Operations::settleOrder($order);
    }

    public static function releaseOrder(int $orderId): void
    {
        OSH_Admin_Operations::releaseOrder($orderId);
    }

    public static function releaseOrderStock($order): void
    {
        OSH_Admin_Operations::releaseOrderStock($order);
    }

    public static function createManualOrderHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_create_manual_order');
        OSH_Admin_Operations::createManualOrderHandler();
    }

    public static function refundOrder(int $orderId, int $refundId): void
    {
        OSH_Admin_Operations::refundOrder($orderId, $refundId);
    }

    public static function reconcileOrder(int $orderId): array
    {
        return OSH_Admin_Operations::reconcileOrder($orderId);
    }

    public static function reconcileOrderHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_reconcile_order');
        OSH_Admin_Operations::reconcileOrderHandler();
    }

    public static function updateOrder(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_update_order');
        OSH_Admin_Operations::updateOrder();
    }

    public static function scheduleAutomation(): void
    {
        OSH_Admin_Operations::scheduleAutomation();
    }

    public static function saveAutomationSchedule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_automation_schedule');
        OSH_Admin_Operations::saveAutomationSchedule();
    }

    public static function saveRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_save_rule');
        OSH_Admin_Operations::saveRule();
    }

    public static function deleteRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_delete_rule');
        OSH_Admin_Operations::deleteRule();
    }

    public static function toggleRule(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_toggle_rule');
        OSH_Admin_Operations::toggleRule();
    }

    public static function runRules(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_run_rules');
        OSH_Admin_Operations::runRules();
    }

    public static function enqueue(string $channel, string $action, array $payload = [], string $dedupeKey = '', int $excludeJobId = 0): int
    {
        return OSH_Queue::enqueue($channel, $action, $payload, $dedupeKey, $excludeJobId);
    }

    public static function processJob(int $id): void
    {
        OSH_Queue::processJob($id);
    }

    public static function retryJob(int $id): array
    {
        return OSH_Queue::retryJob($id);
    }

    public static function retryJobHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_retry_job');
        OSH_Queue::retryJobHandler();
    }

    public static function reconcileJob(int $id, string $outcome, string $remoteId = '', string $note = ''): array
    {
        return OSH_Queue::reconcileJob($id, $outcome, $remoteId, $note);
    }

    public static function reconcileJobHandler(): void
    {
        OSH_Plugin::guard('osh_nonce', 'osh_reconcile_job');
        OSH_Queue::reconcileJobHandler();
    }

    public static function recoverJobs(): int
    {
        return OSH_Queue::recoverJobs();
    }

    public static function cancelJob(int $id): bool
    {
        return OSH_Queue::cancelJob($id);
    }

    public static function forgetProductOperations(int $postId): void
    {
        OSH_Queue::forgetProductOperations($postId);
    }

    public static function queueChannelSync(int $productId): void
    {
        OSH_Queue::queueChannelSync($productId);
    }

    public static function queueCampaignChannelSync(int $campaignId): void
    {
        OSH_Queue::queueCampaignChannelSync($campaignId);
    }

    public static function runTask(string $type, array $payload, int $cursor, int $limit): array
    {
        return OSH_Queue::runTask($type, $payload, $cursor, $limit);
    }

    public static function processTaskHook($id): void
    {
        OSH_Queue::processTaskHook($id);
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
