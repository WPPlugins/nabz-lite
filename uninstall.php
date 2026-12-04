<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;
$nabz_tables = [
    'nabz_jobs',
    'nabz_logs',
    'nabz_abandoned_carts',
    'nabz_clicks',
    'nabz_attribution',
    'nabz_rfm',
    'nabz_campaign_contacts',
    'nabz_campaign_audiences',
    'nabz_automation_runs',
    'nabz_cashback_allocations',
    'nabz_cashback_grants',
    'nabz_cashback_transactions',
    'nabz_cashback_accounts',
    // Compatibility cleanup for installations upgraded from older releases.
    'nbz_jobs',
    'nbz_logs',
    'nbz_abandoned_carts',
    'nbz_clicks',
    'nbz_attribution',
    'nbz_rfm',
    'nbz_automation_runs',
    'nbz_cashback_allocations',
    'nbz_cashback_grants',
    'nbz_cashback_transactions',
    'nbz_cashback_accounts',
    'smart_sms_jobs',
    'smart_sms_logs',
    'smart_sms_clicks',
    'smart_sms_abandoned_carts',
];
foreach ( $nabz_tables as $nabz_table_suffix ) {
    // The identifier is composed exclusively from WordPress' trusted prefix
    // and the fixed Nabz allowlist above; identifiers cannot use value placeholders.
    $nabz_table_name = $wpdb->prefix . $nabz_table_suffix;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Required one-time removal of a fixed plugin-owned table.
    $wpdb->query( "DROP TABLE IF EXISTS {$nabz_table_name}" );
}

$nabz_option_prefixes = [ 'nabz_', 'nbz_', 'smart_sms_' ];
foreach ( $nabz_option_prefixes as $nabz_option_prefix ) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Uninstall must remove every current or legacy prefixed option; the table is trusted.
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $nabz_option_prefix . '%' ) );
}

$nabz_user_meta_keys = [
    'nabz_tags',
    '_nabz_last_campaign_queued_at',
    '_nabz_wishlist',
    '_nabz_email_placeholder',
    'nbz_tags',
    '_nbz_last_campaign_queued_at',
    '_nbz_wishlist',
    '_nbz_email_placeholder',
];
foreach ( $nabz_user_meta_keys as $nabz_meta_key ) {
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bulk plugin-data deletion is intentional during uninstall.
    $wpdb->delete( $wpdb->usermeta, [ 'meta_key' => $nabz_meta_key ], [ '%s' ] );
}

$nabz_post_meta_keys = [
    '_nabz_product_audience',
    '_nabz_last_stock',
    '_nabz_views',
    '_nabz_high_views_notified',
    '_nabz_tracking_code',
    '_nabz_shipping_sms_job_id',
    '_nabz_shipping_sms_variant',
    '_nabz_shipping_sms_queued_at',
    '_nabz_shipping_sms_source',
    '_nabz_cashback_percent',
    '_nabz_cashback_expiry_days',
    '_nabz_cashback_eligible_irr',
    '_nabz_cashback_expected_irr',
    '_nabz_cashback_snapshot_disabled',
    '_nabz_cashback_earned_irr',
    '_nabz_cashback_earn_generation',
    '_nabz_cashback_expires_at',
    '_nabz_cashback_spent_irr',
    '_nabz_cashback_spend_event',
    '_nabz_cashback_spend_generation',
    '_nabz_cashback_restored_irr',
    '_nabz_cashback_revoked_irr',
    '_nabz_cashback_redeemed_irr',
    '_nabz_cashback_applied_irr',
    // Compatibility cleanup for metadata left by older releases.
    '_nbz_attribution',
    '_nbz_product_audience',
    '_nbz_last_stock',
    '_nbz_views',
    '_nbz_high_views_notified',
    '_nbz_tracking_code',
    '_nbz_shipping_method',
    '_nbz_tracking_url',
    '_nbz_shipping_sms_job_id',
    '_nbz_shipping_sms_variant',
    '_nbz_shipping_sms_queued_at',
    '_nbz_shipping_sms_source',
    '_nbz_cashback_percent',
    '_nbz_cashback_expiry_days',
    '_nbz_cashback_eligible_irr',
    '_nbz_cashback_expected_irr',
    '_nbz_cashback_earned_irr',
    '_nbz_cashback_earn_generation',
    '_nbz_cashback_expires_at',
    '_nbz_cashback_spent_irr',
    '_nbz_cashback_spend_event',
    '_nbz_cashback_spend_generation',
    '_nbz_cashback_restored_irr',
    '_nbz_cashback_revoked_irr',
    '_nbz_cashback_redeemed_irr',
    '_nbz_cashback_applied_irr',
];
$nabz_order_meta_table = $wpdb->prefix . 'wc_orders_meta';
$nabz_meta_tables      = [ $wpdb->postmeta ];
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time HPOS table discovery during uninstall.
$nabz_hpos_table       = $wpdb->get_var( $wpdb->prepare(
    'SHOW TABLES LIKE %s',
    $wpdb->esc_like( $nabz_order_meta_table )
) );
if ( $nabz_hpos_table === $nabz_order_meta_table ) {
    $nabz_meta_tables[] = $nabz_order_meta_table;
}
foreach ( $nabz_meta_tables as $nabz_meta_table ) {
    foreach ( $nabz_post_meta_keys as $nabz_meta_key ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bulk plugin-data deletion is intentional during uninstall.
        $wpdb->delete( $nabz_meta_table, [ 'meta_key' => $nabz_meta_key ], [ '%s' ] );
    }
}
