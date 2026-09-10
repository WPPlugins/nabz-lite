<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Table names come only from $wpdb->prefix; values use prepare() and allowlisted sort clauses.

/**
 * Read-only queries against the `nabz_rfm` table for the CRM dashboard, the
 * customer-profile panel and (eventually) segment-targeted campaigns.
 */
class RfmRepository {
    /**
     * Cheap dashboard snapshot; avoids three identical full-table aggregates.
     * @return array{customers:int,total_monetary:float,last_computed_at:?string}
     */
    public function summary(): array {
        global $wpdb;
        $table = Schema::rfm_table();
        $row   = $wpdb->get_row(
            "SELECT COUNT(*) AS customers,
                    COALESCE(SUM(monetary),0) AS total_monetary,
                    MAX(computed_at) AS last_computed_at
             FROM {$table}",
            ARRAY_A
        );
        return [
            'customers'        => (int) ( $row['customers'] ?? 0 ),
            'total_monetary'   => (float) ( $row['total_monetary'] ?? 0 ),
            'last_computed_at' => ! empty( $row['last_computed_at'] ) ? (string) $row['last_computed_at'] : null,
        ];
    }

    /** Customer count per segment, including segments with zero rows. @return array<string,int> */
    public function segment_counts(): array {
        global $wpdb;
        $table = Schema::rfm_table();
        $rows  = $wpdb->get_results( "SELECT segment, COUNT(*) AS n FROM {$table} GROUP BY segment", ARRAY_A );
        $out   = array_fill_keys( Segments::keys(), 0 );
        foreach ( (array) $rows as $r ) {
            $out[ (string) $r['segment'] ] = (int) $r['n'];
        }
        return $out;
    }

    public function total_customers(): int {
        global $wpdb;
        $table = Schema::rfm_table();
        return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
    }

    public function total_monetary(): float {
        global $wpdb;
        $table = Schema::rfm_table();
        return (float) $wpdb->get_var( "SELECT COALESCE(SUM(monetary),0) FROM {$table}" );
    }

    public function last_computed_at(): ?string {
        global $wpdb;
        $table = Schema::rfm_table();
        $val   = $wpdb->get_var( "SELECT MAX(computed_at) FROM {$table}" );
        return $val ? (string) $val : null;
    }

    /** One customer's RFM row, by WP user id. Used by the profile panel. */
    public function for_customer( int $customer_id ): ?array {
        global $wpdb;
        if ( $customer_id <= 0 ) {
            return null;
        }
        $table = Schema::rfm_table();
        $row   = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE customer_id = %d LIMIT 1",
            $customer_id
        ), ARRAY_A );
        return $row ?: null;
    }

    /**
     * Paginated customer list with optional filters.
     *
     * @param array{segment?:string,tag?:string,search?:string,last_from?:string,last_to?:string,orderby?:string,order?:string,page?:int,per_page?:int} $args
     * @return array{rows:array<int,array<string,mixed>>,total:int}
     */
    public function query( array $args = [] ): array {
        global $wpdb;
        $table = Schema::rfm_table();

        $segment   = (string) ( $args['segment'] ?? '' );
        $tag       = (string) ( $args['tag'] ?? '' );
        $search    = trim( (string) ( $args['search'] ?? '' ) );
        $last_from = (string) ( $args['last_from'] ?? '' );
        $last_to   = (string) ( $args['last_to'] ?? '' );
        $page      = max( 1, (int) ( $args['page'] ?? 1 ) );
        $per_page  = max( 1, min( 200, (int) ( $args['per_page'] ?? 25 ) ) );

        $allowed_orderby = [ 'monetary', 'frequency', 'recency_days', 'last_order_at', 'r_score', 'f_score', 'm_score' ];
        $orderby = in_array( (string) ( $args['orderby'] ?? '' ), $allowed_orderby, true ) ? $args['orderby'] : 'monetary';
        $order   = strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) === 'ASC' ? 'ASC' : 'DESC';

        $where  = [ '1=1' ];
        $params = [];

        if ( $segment !== '' && Segments::exists( $segment ) ) {
            $where[]  = 'segment = %s';
            $params[] = $segment;
        }

        if ( $tag !== '' ) {
            $ids = Tags::user_ids_with( $tag );
            if ( empty( $ids ) ) {
                return [ 'rows' => [], 'total' => 0 ];
            }
            $ph       = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            $where[]  = "customer_id IN ($ph)";
            $params   = array_merge( $params, $ids );
        }

        if ( $search !== '' ) {
            $like     = '%' . $wpdb->esc_like( $search ) . '%';
            $where[]  = '(display_name LIKE %s OR phone LIKE %s OR email LIKE %s)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        // Date range on last purchase (UTC bounds).
        if ( $last_from !== '' ) {
            $where[]  = 'last_order_at >= %s';
            $params[] = $last_from;
        }
        if ( $last_to !== '' ) {
            $where[]  = 'last_order_at <= %s';
            $params[] = $last_to;
        }

        $where_sql = implode( ' AND ', $where );

        $count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
        $total     = (int) $wpdb->get_var( $params ? $wpdb->prepare( $count_sql, $params ) : $count_sql );

        $offset   = ( $page - 1 ) * $per_page;
        $list_sql = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
        $rows     = $wpdb->get_results(
            $wpdb->prepare( $list_sql, array_merge( $params, [ $per_page, $offset ] ) ),
            ARRAY_A
        );

        return [ 'rows' => is_array( $rows ) ? $rows : [], 'total' => $total ];
    }
}
