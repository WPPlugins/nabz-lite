<?php
namespace Nabz\Cashback;

defined( 'ABSPATH' ) || exit;

/**
 * Database schema for the free, store-owned cashback wallet.
 *
 * Money is stored as whole Iranian rials. The account row is the lock and the
 * fast balance snapshot; grants retain expiry/FIFO state; transactions are the
 * immutable audit trail; allocations link every debit to the grants it spent.
 */
final class Schema {
    public static function accounts_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_cashback_accounts';
    }

    public static function grants_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_cashback_grants';
    }

    public static function transactions_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_cashback_transactions';
    }

    public static function allocations_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_cashback_allocations';
    }

    /** Install or upgrade all cashback tables without deleting customer data. */
    public static function install(): void {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset      = $wpdb->get_charset_collate();
        $accounts     = self::accounts_table();
        $grants       = self::grants_table();
        $transactions = self::transactions_table();
        $allocations  = self::allocations_table();

        $sql_accounts = "CREATE TABLE {$accounts} (
            user_id BIGINT UNSIGNED NOT NULL,
            balance_irr BIGINT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (user_id),
            KEY idx_updated_at (updated_at)
        ) ENGINE=InnoDB {$charset};";

        $sql_transactions = "CREATE TABLE {$transactions} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            event_key VARCHAR(191) NOT NULL,
            transaction_type VARCHAR(24) NOT NULL,
            amount_irr BIGINT NOT NULL,
            order_id BIGINT UNSIGNED NULL,
            refund_id BIGINT UNSIGNED NULL,
            metadata LONGTEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_user_event (user_id, event_key),
            KEY idx_user_created (user_id, created_at),
            KEY idx_order (order_id),
            KEY idx_refund (refund_id),
            KEY idx_type_created (transaction_type, created_at)
        ) ENGINE=InnoDB {$charset};";

        $sql_grants = "CREATE TABLE {$grants} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            credit_transaction_id BIGINT UNSIGNED NOT NULL,
            amount_irr BIGINT UNSIGNED NOT NULL,
            remaining_irr BIGINT UNSIGNED NOT NULL,
            revoked_irr BIGINT UNSIGNED NOT NULL DEFAULT 0,
            expired_revoke_irr BIGINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at DATETIME NULL,
            expiry_notice_sent_at DATETIME NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_credit_transaction (credit_transaction_id),
            KEY idx_user_fifo (user_id, status, expires_at, id),
            KEY idx_expiry (status, expires_at),
            KEY idx_expiry_notice (expiry_notice_sent_at, status, expires_at)
        ) ENGINE=InnoDB {$charset};";

        $sql_allocations = "CREATE TABLE {$allocations} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            transaction_id BIGINT UNSIGNED NOT NULL,
            grant_id BIGINT UNSIGNED NOT NULL,
            amount_irr BIGINT UNSIGNED NOT NULL,
            restored_irr BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY uniq_transaction_grant (transaction_id, grant_id),
            KEY idx_grant (grant_id),
            KEY idx_transaction (transaction_id)
        ) ENGINE=InnoDB {$charset};";

        // Accounts and transactions are created first because grants and
        // allocations refer to their identifiers conceptually. Foreign keys are
        // intentionally omitted: WordPress's dbDelta and multisite prefix changes
        // are safer when plugin-owned tables can be upgraded independently.
        dbDelta( $sql_accounts );
        dbDelta( $sql_transactions );
        dbDelta( $sql_grants );
        dbDelta( $sql_allocations );
    }
}
