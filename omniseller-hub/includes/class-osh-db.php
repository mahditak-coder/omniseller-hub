<?php
/**
 * Small database primitives shared by transactional domains.
 *
 * @package OmniSellerHub
 */

if (!defined('ABSPATH')) {
    exit;
}

final class OSH_DB
{
    /**
     * Site-scoped MySQL advisory lock. MySQL releases it automatically if the
     * connection dies, so a crashed worker can never keep it permanently.
     */
    public static function acquireLock(string $name, int $timeout = 0): string
    {
        global $wpdb;
        $lock = 'osh_l_' . substr(md5((defined('DB_NAME') ? DB_NAME : '') . ':' . $wpdb->prefix . ':' . $name), 0, 40);
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, max(0, $timeout)));
        return (int) $got === 1 ? $lock : '';
    }

    public static function releaseLock(string $lock): void
    {
        if ($lock === '') {
            return;
        }
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }

    /**
     * Runs a callback in a transaction (or a savepoint when nested).
     * The callback returns an array merged into the successful result.
     *
     * @return array{ok: bool, error?: string}
     */
    public static function transaction(callable $operation): array
    {
        global $wpdb;
        $point = 'osh_db_' . wp_rand(1, 99999999);
        if (stripos($wpdb->db_server_info(), 'mariadb') !== false) {
            $nested = $wpdb->get_var('SELECT @@session.in_transaction');
        } else {
            // With autocommit, MySQL discards this probe savepoint immediately.
            $previous = $wpdb->suppress_errors();
            $nested = null;
            if ($wpdb->query("SAVEPOINT $point") !== false) {
                if ($wpdb->query("RELEASE SAVEPOINT $point") !== false) {
                    $nested = true;
                } elseif ($wpdb->dbh instanceof mysqli && $wpdb->dbh->errno === 1305) {
                    $nested = false;
                }
            }
            $wpdb->suppress_errors($previous);
        }
        if ($nested === null || $wpdb->query($nested ? "SAVEPOINT $point" : 'START TRANSACTION') === false) {
            return ['ok' => false, 'error' => __('شروع تراکنش پایگاه داده ممکن نیست.', 'omniseller-hub')];
        }
        try {
            $result = $operation();
            if ($wpdb->query($nested ? "RELEASE SAVEPOINT $point" : 'COMMIT') === false) {
                throw new RuntimeException(esc_html__('تأیید تراکنش پایگاه داده ناموفق بود.', 'omniseller-hub'));
            }
            return ['ok' => true] + (is_array($result) ? $result : []);
        } catch (Throwable $error) {
            $wpdb->query($nested ? "ROLLBACK TO SAVEPOINT $point" : 'ROLLBACK');
            return ['ok' => false, 'error' => get_class($error) === RuntimeException::class ? $error->getMessage() : __('خطای پایگاه داده.', 'omniseller-hub')];
        }
    }
}
