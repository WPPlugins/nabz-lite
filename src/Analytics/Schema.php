<?php
namespace Nabz\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the click-tracking table used by the SMS analytics dashboard.
 * One row per outbound trackable link; click_count is incremented on each redirect.
 *
 * Also owns the revenue-attribution table ({@see attribution_table()}): one row per
 * WooCommerce order credited to an SMS send (last-touch within a window). Filled by
 * {@see Attribution} and read by the actionable sales dashboard.
 */
class Schema {
    public static function clicks_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_clicks';
    }

    public static function attribution_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_attribution';
    }

    public static function install(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        self::install_clicks( $charset );
    }

    private static function install_clicks( string $charset ): void {
        global $wpdb;
        $table = self::clicks_table();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            short_code VARCHAR(12) NOT NULL,
            campaign VARCHAR(64) NOT NULL,
            message_type VARCHAR(64) NOT NULL,
            target_url TEXT NOT NULL,
            user_id BIGINT UNSIGNED NULL,
            mobile VARCHAR(20) NULL,
            order_id BIGINT UNSIGNED NULL,
            send_key VARCHAR(64) NULL,
            sent_at DATETIME NULL DEFAULT NULL,
            first_clicked_at DATETIME NULL,
            last_clicked_at DATETIME NULL,
            click_count INT UNSIGNED NOT NULL DEFAULT 0,
            ip VARCHAR(45) NULL,
            user_agent VARCHAR(255) NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_short_code (short_code),
            KEY idx_campaign (campaign),
            KEY idx_sent_at (sent_at),
            KEY idx_message_type (message_type),
            KEY idx_send_key (send_key)
        ) {$charset};";

        dbDelta( $sql );

        // dbDelta adds send_key but does not reconcile an existing column's
        // NULL/default attributes. Preserve all historical timestamps while
        // allowing new, not-yet-sent links to remain pending.
        $sent_at = $wpdb->get_row( "SHOW COLUMNS FROM {$table} LIKE 'sent_at'", ARRAY_A );
        if ( $sent_at && ( $sent_at['Null'] !== 'YES' || $sent_at['Default'] !== null ) ) {
            if ( $wpdb->query( "ALTER TABLE {$table} MODIFY sent_at DATETIME NULL DEFAULT NULL" ) === false ) {
                throw new \RuntimeException( 'به‌روزرسانی ساختار آمار پیامک انجام نشد.' );
            }
        }
    }

}
