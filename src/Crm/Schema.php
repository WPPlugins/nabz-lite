<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the per-customer RFM table (one row per customer). Filled by
 * {@see RfmCalculator} from WooCommerce orders and read by the CRM dashboard
 * and the WooCommerce user-profile panel.
 *
 * Customers are keyed by `customer_id` (WP user id) when registered, otherwise
 * by normalized billing `email` for guests (customer_id = 0).
 */
class Schema {
    public static function rfm_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_rfm';
    }

    public static function automation_runs_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_automation_runs';
    }

    /** Upgrade only the derived snapshot; ALTER preserves all existing rows. */
    public static function ensure_transactional_storage(): bool {
        global $wpdb;
        $table = self::rfm_table();
        $read_engine = static function () use ( $wpdb, $table ): string {
            return strtoupper( (string) $wpdb->get_var( $wpdb->prepare(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
                $table
            ) ) );
        };
        $engine = $read_engine();
        if ( $engine === 'INNODB' ) {
            return true;
        }
        if ( ! in_array( $engine, [ 'MYISAM', 'ARIA' ], true ) ) {
            return false;
        }
        // Called under the RFM rebuild lock, before scanning or deleting rows.
        // If InnoDB/ALTER is unavailable, leave the previous snapshot in place.
        if ( false === $wpdb->query( "ALTER TABLE {$table} ENGINE=InnoDB" ) ) {
            return false;
        }
        return $read_engine() === 'INNODB';
    }

    public static function install(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        self::install_rfm( $charset );
    }

    private static function install_rfm( string $charset ): void {
        global $wpdb;
        $table = self::rfm_table();

        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            customer_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            email VARCHAR(190) NOT NULL DEFAULT '',
            phone VARCHAR(32) NOT NULL DEFAULT '',
            display_name VARCHAR(190) NOT NULL DEFAULT '',
            recency_days INT NOT NULL DEFAULT 0,
            frequency INT NOT NULL DEFAULT 0,
            monetary DECIMAL(20,4) NOT NULL DEFAULT 0,
            r_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
            f_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
            m_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
            segment VARCHAR(32) NOT NULL DEFAULT '',
            first_order_at DATETIME NULL,
            last_order_at DATETIME NULL,
            computed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_customer (customer_id, email),
            KEY idx_segment (segment),
            KEY idx_customer_id (customer_id),
            KEY idx_monetary (monetary),
            KEY idx_frequency (frequency),
            KEY idx_last_order_at (last_order_at)
        ) ENGINE=InnoDB {$charset};";

        dbDelta( $sql );
    }

}
