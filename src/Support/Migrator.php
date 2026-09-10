<?php
namespace Nabz\Support;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Every SQL identifier is built from a trusted WordPress table name or the fixed maps below; values still use prepare().

/**
 * One-time migration from the former smart_sms_* and three-letter nbz_*
 * identifiers to the WordPress.org-compliant nabz_* prefix.
 *
 * The migration runs before any schema installer or settings read. Every step
 * is idempotent, and the completion marker is written only after all table and
 * metadata operations succeed.
 */
class Migrator {
    private const MIGRATION_OPTION  = 'nabz_prefix_migration_version';
    private const MIGRATION_VERSION = 1;

    /** Legacy wp_options row => canonical row. */
    private const OPTION_MAP = [
        'nbz_settings'               => 'nabz_settings',
        'nbz_breaker'                => 'nabz_breaker',
        'nbz_onboarding_pending'     => 'nabz_onboarding_pending',
        'nbz_flush_rewrite_rules'    => 'nabz_flush_rewrite_rules',
        'nbz_daily_refresh_lock'     => 'nabz_daily_refresh_lock',
        'nbz_rfm_recompute_lock'     => 'nabz_rfm_recompute_lock',
        'nbz_premium_license_prompt' => 'nabz_premium_license_prompt',
        'nbz_premium_schema_version' => 'nabz_premium_schema_version',
        'smart_sms_settings'         => 'nabz_settings',
        'smart_sms_breaker'          => 'nabz_breaker',
    ];

    /** Legacy table base (without $wpdb->prefix) => canonical table base. */
    private const TABLE_MAP = [
        'nbz_jobs'                  => 'nabz_jobs',
        'nbz_logs'                  => 'nabz_logs',
        'nbz_abandoned_carts'       => 'nabz_abandoned_carts',
        'nbz_clicks'                => 'nabz_clicks',
        'nbz_attribution'           => 'nabz_attribution',
        'nbz_rfm'                   => 'nabz_rfm',
        'nbz_automation_runs'       => 'nabz_automation_runs',
        'nbz_cashback_accounts'     => 'nabz_cashback_accounts',
        'nbz_cashback_grants'       => 'nabz_cashback_grants',
        'nbz_cashback_transactions' => 'nabz_cashback_transactions',
        'nbz_cashback_allocations'  => 'nabz_cashback_allocations',
        'smart_sms_jobs'            => 'nabz_jobs',
        'smart_sms_logs'            => 'nabz_logs',
        'smart_sms_clicks'          => 'nabz_clicks',
        'smart_sms_abandoned_carts' => 'nabz_abandoned_carts',
    ];

    /** Legacy user-meta key => canonical key. */
    private const USER_META_MAP = [
        'nbz_tags'                     => 'nabz_tags',
        '_nbz_last_campaign_queued_at' => '_nabz_last_campaign_queued_at',
        '_nbz_wishlist'                => '_nabz_wishlist',
        '_nbz_email_placeholder'       => '_nabz_email_placeholder',
    ];

    /** Legacy post/order-meta key => canonical key. */
    private const POST_META_MAP = [
        '_nbz_attribution'               => '_nabz_attribution',
        '_nbz_product_audience'          => '_nabz_product_audience',
        '_nbz_last_stock'                => '_nabz_last_stock',
        '_nbz_views'                     => '_nabz_views',
        '_nbz_high_views_notified'       => '_nabz_high_views_notified',
        '_nbz_tracking_code'             => '_nabz_tracking_code',
        '_nbz_shipping_method'           => '_nabz_shipping_method',
        '_nbz_tracking_url'              => '_nabz_tracking_url',
        '_nbz_shipping_sms_job_id'       => '_nabz_shipping_sms_job_id',
        '_nbz_shipping_sms_variant'      => '_nabz_shipping_sms_variant',
        '_nbz_shipping_sms_queued_at'    => '_nabz_shipping_sms_queued_at',
        '_nbz_shipping_sms_source'       => '_nabz_shipping_sms_source',
        '_nbz_cashback_percent'          => '_nabz_cashback_percent',
        '_nbz_cashback_expiry_days'      => '_nabz_cashback_expiry_days',
        '_nbz_cashback_eligible_irr'     => '_nabz_cashback_eligible_irr',
        '_nbz_cashback_expected_irr'     => '_nabz_cashback_expected_irr',
        '_nbz_cashback_earned_irr'       => '_nabz_cashback_earned_irr',
        '_nbz_cashback_earn_generation'  => '_nabz_cashback_earn_generation',
        '_nbz_cashback_expires_at'       => '_nabz_cashback_expires_at',
        '_nbz_cashback_spent_irr'        => '_nabz_cashback_spent_irr',
        '_nbz_cashback_spend_event'      => '_nabz_cashback_spend_event',
        '_nbz_cashback_spend_generation' => '_nabz_cashback_spend_generation',
        '_nbz_cashback_restored_irr'     => '_nabz_cashback_restored_irr',
        '_nbz_cashback_revoked_irr'      => '_nabz_cashback_revoked_irr',
        '_nbz_cashback_redeemed_irr'     => '_nabz_cashback_redeemed_irr',
        '_nbz_cashback_applied_irr'      => '_nabz_cashback_applied_irr',
    ];

    /** Old cron hooks are safe to clear; current watchdogs recreate due work. */
    private const LEGACY_HOOKS = [
        'smart_sms_tick',
        'smart_sms_daily_refresh',
        'nbz_tick',
        'nbz_daily_refresh',
        'nbz_rfm_recompute',
        'nbz_rfm_currency_rebuild',
    ];

    public static function run(): void {
        global $wpdb;

        if ( (int) get_option( self::MIGRATION_OPTION, 0 ) >= self::MIGRATION_VERSION ) {
            return;
        }

        // Rename old tables before dbDelta creates empty canonical targets.
        foreach ( self::TABLE_MAP as $old => $new ) {
            $old_table = $wpdb->prefix . $old;
            $new_table = $wpdb->prefix . $new;
            if ( self::table_exists( $old_table ) && ! self::table_exists( $new_table ) ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time rename of fixed plugin-owned table identifiers.
                if ( false === $wpdb->query( "RENAME TABLE `{$old_table}` TO `{$new_table}`" ) ) {
                    return;
                }
            }
        }

        // Prefer the newest existing row, then remove superseded option names.
        foreach ( self::OPTION_MAP as $old => $new ) {
            if ( get_option( $new, null ) === null ) {
                $value = get_option( $old, null );
                if ( $value !== null ) {
                    update_option( $new, $value, false );
                }
            }
            delete_option( $old );
        }

        if ( ! self::migrate_meta_table( $wpdb->usermeta, 'user_id', self::USER_META_MAP ) ) {
            return;
        }
        if ( ! self::migrate_meta_table( $wpdb->postmeta, 'post_id', self::POST_META_MAP ) ) {
            return;
        }

        $order_meta_table = $wpdb->prefix . 'wc_orders_meta';
        if ( self::table_exists( $order_meta_table )
            && ! self::migrate_meta_table( $order_meta_table, 'order_id', self::POST_META_MAP )
        ) {
            return;
        }

        // Former transient keys are caches; deleting them is safer than copying
        // stale API, updater or analytics results under their new names.
        $transient_prefix = $wpdb->esc_like( '_transient_nbz_' ) . '%';
        $timeout_prefix   = $wpdb->esc_like( '_transient_timeout_nbz_' ) . '%';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed legacy transient prefixes in the trusted options table.
        $wpdb->query( $wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
            $transient_prefix,
            $timeout_prefix
        ) );
        delete_transient( 'smart_sms_latest_version' );

        foreach ( self::LEGACY_HOOKS as $hook ) {
            wp_clear_scheduled_hook( $hook );
        }

        // Query vars and cron identifiers changed, so rebuild rewrites once on
        // the next init after all current routes have been registered.
        update_option( 'nabz_flush_rewrite_rules', '1', false );
        update_option( self::MIGRATION_OPTION, self::MIGRATION_VERSION, false );
    }

    /** @param array<string,string> $map */
    private static function migrate_meta_table( string $table, string $object_column, array $map ): bool {
        global $wpdb;

        if ( ! self::table_exists( $table ) ) {
            return true;
        }

        foreach ( $map as $old => $new ) {
            // If both keys exist for one object, the canonical value wins.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed metadata identifiers and trusted table/column names.
            $deduplicated = $wpdb->query( $wpdb->prepare(
                "DELETE legacy FROM `{$table}` legacy INNER JOIN `{$table}` canonical ON canonical.`{$object_column}` = legacy.`{$object_column}` AND canonical.meta_key = %s WHERE legacy.meta_key = %s",
                $new,
                $old
            ) );
            if ( $deduplicated === false ) {
                return false;
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed metadata identifiers and trusted table name.
            $updated = $wpdb->query( $wpdb->prepare(
                "UPDATE `{$table}` SET meta_key = %s WHERE meta_key = %s",
                $new,
                $old
            ) );
            if ( $updated === false ) {
                return false;
            }
        }

        return true;
    }

    private static function table_exists( string $table ): bool {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time schema discovery for a trusted table identifier.
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table;
    }
}
