<?php
namespace Nabz\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the plugin's custom tables. Called from the activation hook.
 */
class Schema {
    public static function jobs_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_jobs';
    }

    public static function logs_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_logs';
    }

    public static function carts_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_abandoned_carts';
    }

    public static function install(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $jobs   = self::jobs_table();
        $logs   = self::logs_table();

        $sql_jobs = "CREATE TABLE {$jobs} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            job_type VARCHAR(64) NOT NULL,
            payload LONGTEXT NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'queued',
            attempts INT NOT NULL DEFAULT 0,
            max_attempts INT NOT NULL DEFAULT 5,
            available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            locked_at DATETIME NULL,
            first_attempted_at DATETIME NULL,
            lock_key VARCHAR(64) NULL,
            event_signature CHAR(40) NOT NULL DEFAULT '',
            last_error TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_event (job_type, event_signature),
            KEY idx_runnable (status, available_at),
            KEY idx_lock (lock_key)
        ) {$charset};";

        $sql_logs = "CREATE TABLE {$logs} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            level VARCHAR(16) NOT NULL DEFAULT 'info',
            event VARCHAR(64) NOT NULL DEFAULT '',
            message TEXT NOT NULL,
            context LONGTEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY idx_event (event),
            KEY idx_created (created_at)
        ) {$charset};";

        dbDelta( $sql_jobs );
        dbDelta( $sql_logs );
        $carts = self::carts_table();
        dbDelta( "CREATE TABLE {$carts} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            email VARCHAR(190) NOT NULL DEFAULT '',
            phone VARCHAR(32) NOT NULL DEFAULT '',
            cart_total DECIMAL(20,4) NOT NULL DEFAULT 0,
            cart_items LONGTEXT NULL,
            cart_hash CHAR(40) NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            notified_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_cart (cart_hash),
            KEY idx_phone (phone)
        ) {$charset};" );
    }
}
