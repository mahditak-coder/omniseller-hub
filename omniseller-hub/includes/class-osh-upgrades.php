<?php
/** Versioned, restartable site-local schema changes. */
defined('ABSPATH') || exit;

final class OSH_Upgrades
{
    /** Database schema revision, independent from the plugin release version. */
    public const SCHEMA_VERSION = '1.16.0';
    /** Backward-compatible alias used by existing callers/tests. */
    public const VERSION = '1.16.0';

    public static function ensure(bool $force = false): bool
    {
        global $wpdb;
        $version = (string) get_option('osh_db_version', '0');
        if ($version === self::SCHEMA_VERSION && !$force) {
            return true;
        }
        if (version_compare($version, self::SCHEMA_VERSION, '>')) {
            return false;
        }
        $failure = get_option('osh_upgrade_failure', []);
        if (!$force && ($failure['retry_at'] ?? 0) > time()) {
            return false;
        }
        // Connection-owned lock: automatically released when the connection dies.
        $lock = 'osh_' . md5(DB_NAME . ':' . $wpdb->prefix);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
            return false;
        }
        $previous = $wpdb->suppress_errors();
        try {
            $version = (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'osh_db_version'");
            if ($wpdb->last_error || version_compare($version, self::SCHEMA_VERSION, '>')) {
                return false;
            }
            // Legacy versions used the plugin version as a marker even if DDL failed.
            // Reconcile the baseline before the first managed upgrade, including 1.3.18.
            $steps = ['1.3.19' => 'inventoryLedger', '1.3.20' => 'batchQueue', '1.3.21' => 'jobQueue', '1.3.30' => 'channelAllocations', '1.4.0' => 'channelProductState', '1.5.0' => 'operationCenter', '1.6.0' => 'channelSync', '1.9.0' => 'channelPriceOwnership', '1.10.0' => 'removeRetiredChannel', '1.11.0' => 'publishTemplates', '1.11.1' => 'dedupeActiveJobs', '1.12.0' => 'taskQueue', '1.13.0' => 'queryPerformance', '1.14.0' => 'canonicalCampaignStatuses', '1.15.0' => 'campaignAnnouncements', '1.16.0' => 'announcementLinks'];
            foreach ($steps as $target => $method) {
                if (version_compare($version, $target, '>=')) {
                    continue;
                }
                self::$method();
                update_option('osh_db_version', $target, false);
                if (get_option('osh_db_version') !== $target) {
                    throw new RuntimeException('version');
                }
                $version = $target;
            }
            if ($version !== self::SCHEMA_VERSION) {
                // A release without schema changes still needs a checkpoint.
                update_option('osh_db_version', self::SCHEMA_VERSION, false);
                if (get_option('osh_db_version') !== self::SCHEMA_VERSION) {
                    throw new RuntimeException('version');
                }
            }
            delete_option('osh_upgrade_failure');
            return true;
        } catch (Throwable $e) {
            update_option('osh_upgrade_failure', ['step' => $target ?? self::SCHEMA_VERSION, 'retry_at' => time() + 60], false);
            return false;
        } finally {
            $wpdb->suppress_errors($previous);
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    public static function message(): string
    {
        if (version_compare((string) get_option('osh_db_version', '0'), self::SCHEMA_VERSION, '>')) {
            return __('نسخه پایگاه داده جدیدتر است. نسخه سازگار افزونه را نصب کنید.', 'omniseller-hub');
        }
        return __('ارتقای پایگاه داده اُمنی‌سلر کامل نشده و عملیات افزونه متوقف است. دسترسی ساخت و تغییر جدول، موتور InnoDB و کلیدهای تکراری را بررسی کنید. پس از یک دقیقه صفحه را دوباره باز کنید.', 'omniseller-hub');
    }

    public static function notice(): void
    {
        if (current_user_can('manage_woocommerce') || current_user_can('activate_plugins')) {
            echo '<div class="notice notice-error"><p>' . esc_html(self::message()) . '</p></div>';
        }
    }

    public static function applySchema(string $schema): void
    {
        // DDL is not transactional. Require a second dry pass to converge before checkpointing.
        dbDelta($schema);
        if (dbDelta($schema, false)) {
            throw new RuntimeException('schema');
        }
    }

    public static function verifyKeys(): void
    {
        global $wpdb;
        $keys = [
            'inventory' => ['product_variation_warehouse', 'product_id,variation_id,warehouse', []],
            'reservations' => ['order_product_variation_warehouse', 'order_id,product_id,variation_id,warehouse', ['order_product', 'order_product_variation']],
            'channel_prices' => ['product_variation_channel', 'product_id,variation_id,channel_key', ['product_channel']],
            'campaign_products' => ['campaign_item', 'campaign_id,product_id,variation_id', ['campaign_product']],
            'batch_items' => ['batch_item', 'batch_id,product_id,variation_id', []],
            'channel_allocations' => ['product_variation_channel', 'product_id,variation_id,channel_key', []],
            'channel_product_state' => ['product_variation_channel', 'product_id,variation_id,channel_key', []],
            'templates' => ['slug_channel', 'slug,channel_key', []],
            'jobs' => ['active_dedupe', 'active_dedupe_key', []],
            'notifications' => ['active_dedupe', 'active_dedupe_key', []],
            'campaign_announcement_parts' => ['announcement_part', 'announcement_id,channel_key,part_no', []],
        ];
        foreach ($keys as $name => [$key, $columns, $obsolete]) {
            $table = OSH_Plugin::table($name);
            $indexes = [];
            foreach ($wpdb->get_results("SHOW INDEX FROM {$table}") as $index) {
                if (!(int) $index->Non_unique && !$index->Sub_part) {
                    $indexes[$index->Key_name][$index->Seq_in_index] = $index->Column_name;
                }
            }
            $actual = $indexes[$key] ?? [];
            ksort($actual);
            if (implode(',', $actual) !== $columns) {
                throw new RuntimeException('unique');
            }
            // Only remove a superseded constraint after its replacement is in force.
            foreach ($obsolete as $legacy) {
                if (isset($indexes[$legacy]) && $wpdb->query("ALTER TABLE {$table} DROP INDEX {$legacy}") === false) {
                    throw new RuntimeException('legacy');
                }
            }
        }
    }

    private static function inventoryLedger(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $table = OSH_Plugin::table('stock_ledger');
        $charset = $wpdb->get_charset_collate();
        self::applySchema("CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            warehouse varchar(64) NOT NULL,
            event varchar(24) NOT NULL,
            qty_before int(11) NOT NULL,
            qty_after int(11) NOT NULL,
            reserved_before int(11) NOT NULL,
            reserved_after int(11) NOT NULL,
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            reason varchar(190) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY warehouse_id (warehouse, id),
            KEY stock_item (product_id, variation_id, warehouse)
        ) ENGINE=InnoDB $charset;");
        foreach (['inventory', 'reservations', 'stock_ledger'] as $name) {
            $engine = $wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', OSH_Plugin::table($name)));
            if (strtolower((string) $engine) !== 'innodb') {
                throw new RuntimeException('engine');
            }
        }
        update_option('osh_last_reconcile', OSH_Inventory::reconcile(), false);
    }

    private static function batchQueue(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('batch_items'), 0);
        if (!in_array('attempts', $columns, true) || !in_array('next_attempt_at', $columns, true)) {
            throw new RuntimeException('batch columns');
        }
    }

    private static function jobQueue(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('jobs'), 0);
        foreach (['external_id', 'next_attempt_at', 'updated_at'] as $column) {
            if (!in_array($column, $columns, true)) {
                throw new RuntimeException('job columns');
            }
        }
    }

    private static function channelAllocations(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('channel_allocations'), 0);
        if (!in_array('allocated', $columns, true)) {
            throw new RuntimeException('allocation columns');
        }
    }

    private static function operationCenter(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        foreach (['jobs', 'batches'] as $name) {
            $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table($name), 0);
            foreach (['correlation_id', 'actor_id'] as $column) {
                if (!in_array($column, $columns, true)) {
                    throw new RuntimeException('operation columns');
                }
            }
        }
    }

    private static function channelPriceOwnership(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('channel_prices'), 0);
        foreach (['owner_type', 'owner_id'] as $column) {
            if (!in_array($column, $columns, true)) {
                throw new RuntimeException('channel owner columns');
            }
        }
        update_option('osh_last_channel_owner_backfill', OSH_Plugin::backfillChannelOwners(), false);
        // Pending jobs waiting for a retry after a 5xx were ambiguous; never resend them blindly.
        $jobs = OSH_Plugin::table('jobs');
        $marked = $wpdb->query($wpdb->prepare(
            "UPDATE {$jobs} SET status = 'unknown', next_attempt_at = NULL, updated_at = %s, error = CONCAT(COALESCE(error, ''), %s) WHERE status = 'pending' AND attempts > 0 AND error REGEXP '^HTTP 5[0-9][0-9]'",
            current_time('mysql'),
            ' [' . __('به‌روزرسانی: نتیجه مبهم بود و نیازمند تطبیق دستی است', 'omniseller-hub') . ']'
        ));
        update_option('osh_legacy_ambiguous_jobs_marked', (int) $marked, false);
    }

    private static function channelSync(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $jobs = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('jobs'), 0);
        $state = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('channel_product_state'), 0);
        if (!in_array('dedupe_key', $jobs, true) || !in_array('remote_kind', $state, true)) {
            throw new RuntimeException('channel sync columns');
        }
    }

    /** v1.10.0: removes retired channel configuration and seeds the Bale channel. */
    private static function removeRetiredChannel(): void
    {
        OSH_Plugin::installBase();
        if (OSH_Plugin::channel('torob') !== null || OSH_Plugin::channel('bale') === null) {
            throw new RuntimeException('torob removal');
        }
    }

    /** v1.11.0: editable publication templates and per-channel defaults. */
    private static function publishTemplates(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $table = OSH_Plugin::table('templates');
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$table}", 0);
        foreach (['slug', 'name', 'channel_key', 'body', 'is_system', 'is_active'] as $column) {
            if (!in_array($column, $columns, true)) {
                throw new RuntimeException('template columns');
            }
        }
        OSH_Templates::ensureDefaults();
        $system = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE is_system = 1");
        if ($system < count(OSH_Templates::defaults())) {
            throw new RuntimeException('template defaults');
        }
        foreach (OSH_Templates::CHANNELS as $channel) {
            if ((int) get_option('osh_template_default_' . $channel, 0) < 1) {
                throw new RuntimeException('template default channel');
            }
        }
    }

    /** v1.11.1: one active job per dedupe key, backfilled safely from legacy rows. */
    private static function dedupeActiveJobs(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $table = OSH_Plugin::table('jobs');
        // Recompute from scratch so a retried migration never keeps stale active keys.
        if ($wpdb->query("UPDATE {$table} SET active_dedupe_key = NULL") === false) {
            throw new RuntimeException('job dedupe reset');
        }
        $rows = $wpdb->get_results("SELECT id, dedupe_key, status FROM {$table} WHERE dedupe_key <> '' AND status IN ('pending','running','unknown') ORDER BY id ASC");
        $groups = [];
        foreach ((array) $rows as $row) {
            $groups[(string) $row->dedupe_key][] = $row;
        }
        $now = current_time('mysql');
        foreach ($groups as $key => $group) {
            $keeper = null;
            $keeperRank = PHP_INT_MAX;
            foreach ($group as $row) {
                $rank = $row->status === 'running' ? 0 : ($row->status === 'unknown' ? 1 : 2);
                if ($keeper === null || $rank < $keeperRank || ($rank === $keeperRank && (int) $row->id < (int) $keeper->id)) {
                    $keeper = $row;
                    $keeperRank = $rank;
                }
            }
            foreach ($group as $row) {
                $id = (int) $row->id;
                if ($id === (int) $keeper->id) {
                    $updated = $wpdb->query($wpdb->prepare(
                        "UPDATE {$table} SET active_dedupe_key = %s WHERE id = %d AND (active_dedupe_key IS NULL OR active_dedupe_key <> %s)",
                        $key,
                        $id,
                        $key
                    ));
                    if ($updated === false) {
                        throw new RuntimeException('job dedupe backfill');
                    }
                    continue;
                }
                if ($row->status === 'pending') {
                    $note = __('ردیف تکراری صف در ارتقا لغو شد.', 'omniseller-hub');
                    $wpdb->query($wpdb->prepare(
                        "UPDATE {$table} SET status = 'cancelled', active_dedupe_key = NULL, next_attempt_at = NULL, error = CONCAT_WS(' ', NULLIF(error, ''), %s), updated_at = %s WHERE id = %d AND status = 'pending'",
                        $note,
                        $now,
                        $id
                    ));
                } else {
                    // Preserve ambiguous/in-flight sends for manual reconciliation under a unique legacy key.
                    $legacyKey = substr('dup' . $id . ':' . $key, 0, 191);
                    $updated = $wpdb->update(
                        $table,
                        ['dedupe_key' => $legacyKey, 'active_dedupe_key' => $legacyKey],
                        ['id' => $id],
                        ['%s', '%s'],
                        ['%d']
                    );
                    if ($updated !== 1) {
                        throw new RuntimeException('job dedupe legacy');
                    }
                }
            }
        }
        $mismatch = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('pending','running','unknown') AND dedupe_key <> '' AND (active_dedupe_key IS NULL OR active_dedupe_key <> dedupe_key)");
        if ($mismatch > 0) {
            throw new RuntimeException('job dedupe active');
        }
    }

    /** v1.13.0: composite indexes for campaign evidence and date-range reports. */
    private static function queryPerformance(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $expected = [
            'audit' => ['campaign_lookup' => 'object_type,action,object_id'],
            'price_history' => ['campaign_lookup' => 'rule_id,batch_id,status', 'created_at' => 'created_at'],
            'jobs' => ['created_at' => 'created_at'],
            'batches' => ['created_at' => 'created_at'],
        ];
        foreach ($expected as $name => $keys) {
            $table = OSH_Plugin::table($name);
            $actual = [];
            foreach ($wpdb->get_results("SHOW INDEX FROM {$table}") ?: [] as $index) {
                $keyName = (string) $index->Key_name;
                if (isset($keys[$keyName])) {
                    $actual[$keyName][(int) $index->Seq_in_index] = (string) $index->Column_name;
                }
            }
            foreach ($keys as $keyName => $columns) {
                $indexColumns = $actual[$keyName] ?? [];
                ksort($indexColumns);
                if (implode(',', $indexColumns) !== $columns) {
                    throw new RuntimeException('performance index');
                }
            }
        }
    }

    /** v1.14.0: canonical uppercase campaign statuses and multi-category campaign selection. */
    private static function canonicalCampaignStatuses(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $table = OSH_Plugin::table('campaigns');
        // Normalize every legacy lowercase/unknown variant to a canonical lifecycle state.
        foreach (OSH_Campaigns::LEGACY_STATUS_MAP as $legacy => $canonical) {
            if ($wpdb->update($table, ['status' => $canonical], ['status' => $legacy], ['%s'], ['%s']) === false) {
                throw new RuntimeException('campaign status migration');
            }
        }
        foreach (OSH_Campaigns::STATUSES as $canonical) {
            if ($wpdb->update($table, ['status' => $canonical], ['status' => strtolower($canonical)], ['%s'], ['%s']) === false) {
                throw new RuntimeException('campaign status case migration');
            }
        }
        $unknown = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status NOT IN ('DRAFT','SCHEDULED','ACTIVE','COMPLETED','CANCELLED','FAILED')");
        if ($unknown > 0) {
            $wpdb->query("UPDATE {$table} SET status = 'FAILED' WHERE status NOT IN ('DRAFT','SCHEDULED','ACTIVE','COMPLETED','CANCELLED','FAILED')");
        }
        $columns = $wpdb->get_col("SHOW COLUMNS FROM {$table}", 0);
        foreach (['status', 'category_id', 'category_ids'] as $column) {
            if (!in_array($column, $columns, true)) {
                throw new RuntimeException('campaign columns');
            }
        }
        if ($wpdb->query("UPDATE {$table} SET category_ids = CAST(category_id AS CHAR) WHERE category_ids = '' AND category_id > 0") === false) {
            throw new RuntimeException('campaign category backfill');
        }
    }

    /**
     * Reverts only the schema objects introduced after $targetVersion.
     * Refuses to run without explicit confirmation because it drops the new
     * announcement tables/columns; existing product/order/settings tables are
     * never touched. Restore the previous plugin files together with this.
     *
     * @return array{ok:bool, from?:string, to?:string, changed?:bool, dropped_tables?:string[], dropped_columns?:string[], error?:string, needs_confirmation?:bool}
     */
    public static function rollbackSchema(string $targetVersion = '1.14.0', bool $confirm = false): array
    {
        global $wpdb;
        $supported = ['1.15.0', '1.14.0'];
        if (!in_array($targetVersion, $supported, true)) {
            return ['ok' => false, 'error' => __('نسخهٔ هدف بازگشت اسکیما پشتیبانی نمی‌شود.', 'omniseller-hub')];
        }
        if (!$confirm) {
            return [
                'ok' => false,
                'needs_confirmation' => true,
                'error' => __('بازگشت اسکیما عملیات بازیابی مخرب است؛ ابتدا از پایگاه داده بکاپ بگیرید و سپس با تأیید صریح اجرا کنید. جدول‌های محصول، سفارش و تنظیمات دست‌نخورده می‌مانند اما داده‌های اطلاعیه‌های کمپین از بین می‌روند.', 'omniseller-hub'),
            ];
        }
        $lock = 'osh_' . md5(DB_NAME . ':' . $wpdb->prefix);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock)) !== 1) {
            return ['ok' => false, 'error' => __('عملیات پایگاه داده در حال اجراست؛ کمی بعد دوباره تلاش کنید.', 'omniseller-hub')];
        }
        $droppedTables = [];
        $droppedColumns = [];
        try {
            $version = (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'osh_db_version'");
            if ($version === '') {
                $version = '0';
            }
            if (version_compare($version, $targetVersion, '<')) {
                return ['ok' => false, 'error' => __('بازگشت اسکیما فقط به نسخهٔ پایین‌تر مجاز است؛ در حال حاضر نسخهٔ پایگاه داده پایین‌تر از هدف است.', 'omniseller-hub'), 'from' => $version];
            }
            if (version_compare($version, $targetVersion, '==')) {
                return ['ok' => true, 'from' => $version, 'to' => $targetVersion, 'changed' => false, 'dropped_tables' => [], 'dropped_columns' => []];
            }
            if ($targetVersion === '1.15.0') {
                $annTable = OSH_Plugin::table('campaign_announcements');
                $partsTable = OSH_Plugin::table('campaign_announcement_parts');
                foreach ([[$annTable, 'link_mode'], [$partsTable, 'buttons']] as [$table, $column]) {
                    $exists = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM `' . esc_sql($table) . '` LIKE %s', $column));
                    if ($exists && $wpdb->query("ALTER TABLE `{$table}` DROP COLUMN `{$column}`") !== false) {
                        $droppedColumns[] = $table . '.' . $column;
                    }
                }
                $annColumns = $wpdb->get_col('SHOW COLUMNS FROM ' . $annTable, 0);
                $partColumns = $wpdb->get_col('SHOW COLUMNS FROM ' . $partsTable, 0);
                if (in_array('link_mode', $annColumns, true) || in_array('buttons', $partColumns, true)) {
                    throw new RuntimeException('rollback columns');
                }
            } else {
                foreach (['campaign_announcement_parts', 'campaign_announcements'] as $name) {
                    $table = OSH_Plugin::table($name);
                    $existed = self::tableExists($table);
                    if ($wpdb->query("DROP TABLE IF EXISTS `{$table}`") === false) {
                        throw new RuntimeException('rollback table');
                    }
                    if ($existed) {
                        $droppedTables[] = $table;
                    }
                }
                foreach (['campaign_announcement_parts', 'campaign_announcements'] as $name) {
                    if (self::tableExists(OSH_Plugin::table($name))) {
                        throw new RuntimeException('rollback table still exists');
                    }
                }
            }
            update_option('osh_db_version', $targetVersion, false);
            $after = (string) $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name = 'osh_db_version'");
            if ($after !== $targetVersion) {
                throw new RuntimeException('rollback version');
            }
            delete_option('osh_upgrade_failure');
            return ['ok' => true, 'from' => $version, 'to' => $targetVersion, 'changed' => true, 'dropped_tables' => $droppedTables, 'dropped_columns' => $droppedColumns];
        } catch (Throwable $error) {
            return ['ok' => false, 'error' => __('بازگشت اسکیما کامل نشد: ', 'omniseller-hub') . $error->getMessage()];
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /** Whether a table exists, using SHOW COLUMNS (transaction-safe on MySQL 8). */
    private static function tableExists(string $table): bool
    {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        $columns = $wpdb->get_col('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`', 0);
        $wpdb->suppress_errors($suppress);
        return !empty($columns);
    }

    /** v1.16.0: announcement link mode and stored inline button rows. */
    private static function announcementLinks(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $annColumns = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('campaign_announcements'), 0);
        $partColumns = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('campaign_announcement_parts'), 0);
        if (!in_array('link_mode', $annColumns, true) || !in_array('buttons', $partColumns, true)) {
            throw new RuntimeException('announcement link columns');
        }
    }

    /** v1.15.0: independent campaign announcement headers and per-channel parts. */
    private static function campaignAnnouncements(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        foreach (['campaign_announcements' => ['campaign_id', 'template', 'channels', 'status'], 'campaign_announcement_parts' => ['announcement_id', 'channel_key', 'part_no', 'parts_total', 'text', 'status', 'remote_id', 'job_id']] as $name => $columns) {
            $actual = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table($name), 0);
            foreach ($columns as $column) {
                if (!in_array($column, $actual, true)) {
                    throw new RuntimeException('announcement columns');
                }
            }
        }
        $indexes = $wpdb->get_results('SHOW INDEX FROM ' . OSH_Plugin::table('campaign_announcement_parts')) ?: [];
        $unique = false;
        foreach ($indexes as $index) {
            if ((string) $index->Key_name === 'announcement_part' && (int) $index->Non_unique === 0) {
                $unique = true;
            }
        }
        if (!$unique) {
            throw new RuntimeException('announcement index');
        }
    }

    /** v1.12.0: durable resumable background tasks and queued automation notifications. */
    private static function taskQueue(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $tasks = OSH_Plugin::table('tasks');
        $notifications = OSH_Plugin::table('notifications');
        foreach (['id', 'type', 'status', 'cursor_pos', 'payload', 'processed', 'success', 'failed', 'attempts', 'next_attempt_at'] as $column) {
            if (!in_array($column, $wpdb->get_col("SHOW COLUMNS FROM {$tasks}", 0), true)) {
                throw new RuntimeException('task columns');
            }
        }
        foreach (['rule_id', 'product_id', 'channel_key', 'recipient', 'status', 'attempts', 'next_attempt_at', 'active_dedupe_key'] as $column) {
            if (!in_array($column, $wpdb->get_col("SHOW COLUMNS FROM {$notifications}", 0), true)) {
                throw new RuntimeException('notification columns');
            }
        }
    }

    private static function channelProductState(): void
    {
        global $wpdb;
        OSH_Plugin::installBase();
        $columns = $wpdb->get_col('SHOW COLUMNS FROM ' . OSH_Plugin::table('channel_product_state'), 0);
        foreach (['product_id', 'variation_id', 'channel_key', 'remote_id', 'state', 'fingerprint', 'last_confirmed_at'] as $column) {
            if (!in_array($column, $columns, true)) {
                throw new RuntimeException('channel state columns');
            }
        }
    }
}
