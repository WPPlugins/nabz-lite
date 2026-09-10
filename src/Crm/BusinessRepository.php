<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Query fragments are internal constants and all variable values are prepared.

use Nabz\Analytics\Schema as AnalyticsSchema;

/**
 * Read-only queries that turn the RFM snapshot + the attribution table + raw
 * WooCommerce sales into the actionable business KPIs shown on the sales
 * dashboard (P1): total sales, repeat rate, LTV, churn, the «درآمدی که نبض ساخت»
 * (SMS-attributed revenue) headline, and acquisition-cohort retention.
 */
class BusinessRepository {
    /**
     * Customer-base snapshot derived from the RFM table (not date-ranged — it is
     * the current state of every customer).
     *
     * @return array{customers:int,repeat_customers:int,repeat_rate:float,avg_ltv:float,total_ltv:float,churn_customers:int,churn_rate:float}
     */
    public function snapshot(): array {
        global $wpdb;
        $table = Schema::rfm_table();

        $row = $wpdb->get_row(
            "SELECT
                COUNT(*) AS customers,
                SUM(CASE WHEN frequency > 1 THEN 1 ELSE 0 END) AS repeat_customers,
                COALESCE(AVG(monetary),0) AS avg_ltv,
                COALESCE(SUM(monetary),0) AS total_ltv
             FROM {$table}",
            ARRAY_A
        );
        $customers = (int) ( $row['customers'] ?? 0 );
        $repeat    = (int) ( $row['repeat_customers'] ?? 0 );

        // Churn = customers that have gone quiet (at-risk + dormant segments).
        $churn = (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$table} WHERE segment IN (%s,%s)",
            'at_risk',
            'dormant'
        ) );

        return [
            'customers'        => $customers,
            'repeat_customers' => $repeat,
            'repeat_rate'      => $customers > 0 ? round( $repeat / $customers * 100, 1 ) : 0.0,
            'avg_ltv'          => (float) ( $row['avg_ltv'] ?? 0 ),
            'total_ltv'        => (float) ( $row['total_ltv'] ?? 0 ),
            'churn_customers'  => $churn,
            'churn_rate'       => $customers > 0 ? round( $churn / $customers * 100, 1 ) : 0.0,
        ];
    }

    /**
     * SMS-attributed revenue for a local date range, plus a per-campaign split.
     *
     * @return array{revenue:float,orders:int,by_campaign:array<int,array{campaign:string,revenue:float,orders:int}>}
     */
    public function attributed( string $from_local, string $to_local ): array {
        global $wpdb;
        $table = AnalyticsSchema::attribution_table();
        if ( ! $this->table_exists( $table ) ) {
            return [ 'revenue' => 0.0, 'orders' => 0, 'by_campaign' => [] ];
        }

        $top = $wpdb->get_row( $wpdb->prepare(
            "SELECT COALESCE(SUM(revenue),0) AS revenue, COUNT(*) AS orders
             FROM {$table} WHERE attributed_at BETWEEN %s AND %s",
            $from_local,
            $to_local
        ), ARRAY_A );

        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT campaign, COALESCE(SUM(revenue),0) AS revenue, COUNT(*) AS orders
             FROM {$table} WHERE attributed_at BETWEEN %s AND %s
             GROUP BY campaign ORDER BY revenue DESC",
            $from_local,
            $to_local
        ), ARRAY_A );

        $by_campaign = [];
        foreach ( (array) $rows as $r ) {
            $by_campaign[] = [
                'campaign' => (string) $r['campaign'],
                'revenue'  => (float) $r['revenue'],
                'orders'   => (int) $r['orders'],
            ];
        }

        return [
            'revenue'     => (float) ( $top['revenue'] ?? 0 ),
            'orders'      => (int) ( $top['orders'] ?? 0 ),
            'by_campaign' => $by_campaign,
        ];
    }

    /**
     * Total paid WooCommerce sales for a local date range (HPOS-aware). Cached
     * for an hour by default because it scans order storage; live consumers such
     * as Nabzak can explicitly bypass that cache.
     *
     * @return array{sales:float,orders:int}
     */
    public function range_sales( string $from_local, string $to_local, bool $use_cache = true ): array {
        $cache_key = 'nabz_sales_' . md5( $from_local . '|' . $to_local );
        if ( $use_cache ) {
            $cached = get_transient( $cache_key );
            if ( is_array( $cached ) ) {
                return $cached;
            }
        }

        global $wpdb;
        $from_gmt = get_gmt_from_date( $from_local );
        $to_gmt   = get_gmt_from_date( $to_local );
        $statuses = [ 'wc-completed', 'wc-processing' ];
        $ph       = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );

        if ( $this->hpos_enabled() ) {
            $orders_table = $wpdb->prefix . 'wc_orders';
            $sql = "SELECT COALESCE(SUM(total_amount),0) AS sales, COUNT(*) AS orders
                    FROM {$orders_table}
                    WHERE type = 'shop_order' AND status IN ($ph)
                      AND date_created_gmt BETWEEN %s AND %s";
            $params = array_merge( $statuses, [ $from_gmt, $to_gmt ] );
        } else {
            $sql = "SELECT COALESCE(SUM(pm.meta_value),0) AS sales, COUNT(*) AS orders
                    FROM {$wpdb->posts} p
                    INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_order_total'
                    WHERE p.post_type = 'shop_order' AND p.post_status IN ($ph)
                      AND p.post_date_gmt BETWEEN %s AND %s";
            $params = array_merge( $statuses, [ $from_gmt, $to_gmt ] );
        }

        $row = $wpdb->get_row( $wpdb->prepare( $sql, $params ), ARRAY_A );
        $out = [
            'sales'  => (float) ( $row['sales'] ?? 0 ),
            'orders' => (int) ( $row['orders'] ?? 0 ),
        ];
        if ( $use_cache ) {
            set_transient( $cache_key, $out, HOUR_IN_SECONDS );
        }
        return $out;
    }

    /**
     * Acquisition cohorts from the RFM snapshot: customers grouped by the month
     * of their first order, with the share that became repeat buyers — a cheap,
     * snapshot-only retention signal (no full order-history scan).
     *
     * @return array<int,array{month:string,total:int,repeat:int,repeat_rate:float}>
     */
    public function cohorts( int $months = 12 ): array {
        global $wpdb;
        $table = Schema::rfm_table();
        $rows  = $wpdb->get_results( $wpdb->prepare(
            "SELECT DATE_FORMAT(first_order_at, '%%Y-%%m') AS ym,
                    COUNT(*) AS total,
                    SUM(CASE WHEN frequency > 1 THEN 1 ELSE 0 END) AS repeat_cust
             FROM {$table}
             WHERE first_order_at IS NOT NULL
             GROUP BY ym
             ORDER BY ym DESC
             LIMIT %d",
            max( 1, $months )
        ), ARRAY_A );

        $out = [];
        foreach ( (array) $rows as $r ) {
            $total  = (int) $r['total'];
            $repeat = (int) $r['repeat_cust'];
            $out[]  = [
                'month'       => (string) $r['ym'],
                'total'       => $total,
                'repeat'      => $repeat,
                'repeat_rate' => $total > 0 ? round( $repeat / $total * 100, 1 ) : 0.0,
            ];
        }
        // Return chronological (oldest → newest) for the chart.
        return array_reverse( $out );
    }

    private function hpos_enabled(): bool {
        return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
    }

    private function table_exists( string $table ): bool {
        global $wpdb;
        return $wpdb->get_var(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
        ) === $table;
    }
}
