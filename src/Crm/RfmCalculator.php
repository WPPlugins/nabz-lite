<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- RFM identifiers and INSERT columns are fixed plugin-owned values; every row value is passed through prepare().

use Nabz\Events\Helpers;
use Nabz\Support\Logger;

/**
 * Computes Recency / Frequency / Monetary for every customer from WooCommerce
 * orders, turns the raw numbers into adaptive 1..5 scores, classifies each
 * customer into a {@see Segments} bucket and stores the result in `nabz_rfm`.
 * Recency follows the observed repurchase cycle rather than the relative age
 * of the current result set; see {@see RfmScoring}.
 *
 * The table is a derived cache: it is fully rebuilt on each run, so dropping a
 * row never loses anything (manual tags live in user-meta, not here). Runs from
 * the daily refresh cron and from the «recompute now» button.
 */
class RfmCalculator {
    /** Order statuses that count as a real purchase. */
    private const PAID_STATUSES = [ 'wc-completed', 'wc-processing' ];

    /** Keep a single full rebuild in flight across cron/admin requests. */
    private const LOCK_OPTION = 'nabz_rfm_recompute_lock';
    private const LOCK_TTL    = 1800;
    private const INSERT_BATCH = 250;

    private ?string $lock_token = null;

    /**
     * Rebuild the whole RFM table from scratch.
     *
     * @return array{customers:int,orders:int,cycle_days?:float,skipped?:string,failed?:string}
     * Summary for the admin notice.
     */
    public function recompute(): array {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return [ 'customers' => 0, 'orders' => 0 ];
        }

        // The admin button, init watchdog and a real cron runner can all touch
        // this method. An option-backed lock prevents two complete order scans
        // from fighting over the derived table at the same time.
        if ( ! $this->acquire_lock() ) {
            return [ 'customers' => 0, 'orders' => 0, 'skipped' => 'busy' ];
        }

        try {
            return $this->recompute_locked();
        } finally {
            $this->release_lock();
        }
    }

    /** Perform the rebuild after the cross-request lock has been acquired. */
    private function recompute_locked(): array {

        $now_utc = time();
        $stats   = []; // key => aggregate row
        $orders_seen = 0;
        $offset = 0;
        $per_page = 200;

        do {
            // Use the CRUD query API's explicit offset (supported by both the
            // posts data store and HPOS). The old date-ordered/paged scan did
            // not guarantee stable pages when many orders shared a timestamp,
            // while `paginate=true` adds a SQL_CALC_FOUND_ROWS count query to
            // every page. Offset + a unique ID order gives stable, bounded
            // reads without that extra count.
            $orders = wc_get_orders( [
                'status'  => function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : self::PAID_STATUSES,
                'type'    => 'shop_order',
                'limit'   => $per_page,
                'offset'  => $offset,
                // IDs are unique and monotonic. Ordering by date alone is not
                // stable when a busy store has many orders with the same
                // second-level timestamp: offset pagination can then repeat or
                // skip rows between pages and corrupt customer frequency.
                // Uppercase ID is understood by the legacy WP_Query data store
                // (lowercase `id` falls back to post_date there); HPOS accepts
                // the same canonical field as well.
                'orderby' => 'ID',
                'order'   => 'ASC',
            ] );
            $orders = (array) $orders;
            foreach ( $orders as $order ) {
                $this->fold_order( $order, $stats );
                $orders_seen++;
            }
            $offset += count( $orders );
        } while ( count( $orders ) === $per_page );

        // Resolve registered display names in one query per 500 IDs instead of
        // calling get_user_by() once for every distinct customer in the order
        // history. Billing names remain the fallback for guests.
        $this->merge_registered_guest_orders( $stats );
        $this->hydrate_user_names( $stats );

        // ── adaptive RFM scoring ──
        $recency = $frequency = $monetary = [];
        foreach ( $stats as $key => $row ) {
            $recency[ $key ] = max(
                0,
                (int) floor( ( $now_utc - $row['last_ts'] ) / DAY_IN_SECONDS )
            );
            $frequency[ $key ] = $row['frequency'];
            $monetary[ $key ]  = $row['monetary'];
        }
        $store_cycle_days = RfmScoring::store_cycle_days( $stats );
        $f_scores         = RfmScoring::frequency_scores( $frequency );
        $m_scores         = RfmScoring::quantile_scores( $monetary, true );

        // ── persist ──
        global $wpdb;
        $engine = $wpdb->get_var( $wpdb->prepare(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',
            Schema::rfm_table()
        ) );
        if ( strtoupper( (string) $engine ) !== 'INNODB' ) {
            // Legacy nontransactional tables must keep their previous snapshot
            // rather than silently losing it on an interrupted publication.
            return [ 'customers' => 0, 'orders' => $orders_seen, 'failed' => 'storage_engine' ];
        }
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return [ 'customers' => 0, 'orders' => $orders_seen, 'failed' => 'transaction' ];
        }
        $committed = false;
        try {
            if ( false === $wpdb->query( 'DELETE FROM ' . Schema::rfm_table() ) ) {
                return [ 'customers' => 0, 'orders' => $orders_seen, 'failed' => 'persist' ];
            }
            $persisted = 0;
            $batch     = [];
            $computed_at = current_time( 'mysql', true );
            foreach ( $stats as $key => $row ) {
                $expected_cycle = RfmScoring::expected_cycle_days( $row, $store_cycle_days );
                $r = RfmScoring::recency_score( $recency[ $key ], $expected_cycle );
                $f = $f_scores[ $key ];
                $m = $m_scores[ $key ];
                $segment = Segments::classify( $r, $f, $m, $row['frequency'] );
                $batch[] = [
                    'customer_id'    => $row['customer_id'],
                    'email'          => $row['email'],
                    'phone'          => $row['phone'],
                    'display_name'   => $row['display_name'],
                    'recency_days'   => $recency[ $key ],
                    'frequency'      => $row['frequency'],
                    'monetary'       => $row['monetary'],
                    'r_score'        => $r,
                    'f_score'        => $f,
                    'm_score'        => $m,
                    'segment'        => $segment,
                    'first_order_at' => gmdate( 'Y-m-d H:i:s', $row['first_ts'] ),
                    'last_order_at'  => gmdate( 'Y-m-d H:i:s', $row['last_ts'] ),
                ];
                if ( count( $batch ) >= self::INSERT_BATCH ) {
                    $inserted = $this->insert_rows( $batch, $computed_at );
                    if ( $inserted !== count( $batch ) ) {
                        return [ 'customers' => $persisted, 'orders' => $orders_seen, 'failed' => 'persist' ];
                    }
                    $persisted += $inserted;
                    $batch = [];
                }
            }
            if ( ! empty( $batch ) ) {
                $inserted = $this->insert_rows( $batch, $computed_at );
                if ( $inserted !== count( $batch ) ) {
                    return [ 'customers' => $persisted, 'orders' => $orders_seen, 'failed' => 'persist' ];
                }
                $persisted += $inserted;
            }

            if ( false === $wpdb->query( 'COMMIT' ) ) {
                return [ 'customers' => 0, 'orders' => $orders_seen, 'failed' => 'commit' ];
            }
            $committed = true;

            Logger::info( 'rfm_recompute', 'RFM recomputed', [
                'customers' => $persisted,
                'orders'    => $orders_seen,
                'cycle_days' => round( $store_cycle_days, 1 ),
            ] );

            return [
                'customers'  => $persisted,
                'orders'     => $orders_seen,
                'cycle_days' => round( $store_cycle_days, 1 ),
            ];
        } finally {
            if ( ! $committed ) {
                $wpdb->query( 'ROLLBACK' );
            }
        }
    }

    /** Fold a single order into the per-customer aggregate map. */
    private function fold_order( $order, array &$stats ): void {
        $customer_id = (int) $order->get_customer_id();
        $email       = strtolower( sanitize_email( (string) $order->get_billing_email() ) );
        $key         = $customer_id > 0 ? 'u:' . $customer_id : ( $email !== '' ? 'e:' . $email : '' );
        if ( $key === '' ) {
            return; // no way to identify the customer
        }

        $paid           = is_callable( [ $order, 'get_date_paid' ] )
            ? $order->get_date_paid()
            : null;
        $created        = $order->get_date_created();
        $order_date     = $paid ?: $created;
        $ts             = $order_date ? $order_date->getTimestamp() : time();
        $order_currency = is_callable( [ $order, 'get_currency' ] )
            ? (string) $order->get_currency()
            : '';
        $refunded       = is_callable( [ $order, 'get_total_refunded' ] )
            ? (float) $order->get_total_refunded()
            : 0.0;
        $net_total      = max( 0.0, (float) $order->get_total() - $refunded );
        $total          = Money::to_store_currency( $net_total, $order_currency );
        $phone          = Helpers::order_phone( $order );

        if ( ! isset( $stats[ $key ] ) ) {
            $stats[ $key ] = [
                'customer_id'  => $customer_id,
                'email'        => $email,
                'phone'        => $phone,
                'display_name' => $this->name_for( $customer_id, $order ),
                'frequency'    => 0,
                'monetary'     => 0.0,
                'first_ts'     => $ts,
                'last_ts'      => $ts,
            ];
        }

        $stats[ $key ]['frequency']++;
        $stats[ $key ]['monetary'] += $total;
        $stats[ $key ]['first_ts']  = min( $stats[ $key ]['first_ts'], $ts );
        $stats[ $key ]['last_ts']   = max( $stats[ $key ]['last_ts'], $ts );

        // Backfill phone/email/name if a later order carries data the first lacked.
        if ( $stats[ $key ]['phone'] === '' ) {
            $stats[ $key ]['phone'] = $phone;
        }
        if ( $stats[ $key ]['email'] === '' && $email !== '' ) {
            $stats[ $key ]['email'] = $email;
        }
    }

    private function name_for( int $customer_id, $order ): string {
        $name = Helpers::customer_name( $order );
        return $name !== '' ? $name : ( $customer_id > 0 ? '#' . $customer_id : 'مهمان' );
    }

    /** Match earlier guest purchases to accounts without changing order ownership. */
    private function merge_registered_guest_orders( array &$stats ): void {
        global $wpdb;
        $emails = [];
        foreach ( $stats as $row ) {
            if ( (int) $row['customer_id'] === 0 && $row['email'] !== '' ) {
                $emails[] = $row['email'];
            }
        }
        foreach ( array_chunk( array_unique( $emails ), 500 ) as $chunk ) {
            $placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
            $users = $wpdb->get_results( $wpdb->prepare(
                "SELECT ID, user_email FROM {$wpdb->users} WHERE user_email IN ({$placeholders})", $chunk
            ), ARRAY_A );
            $matches = [];
            foreach ( (array) $users as $user ) {
                $email = strtolower( (string) $user['user_email'] );
                $matches[ $email ][] = (int) $user['ID'];
            }
            foreach ( $matches as $email => $ids ) {
                // An ambiguous imported email must not combine two accounts.
                $guest_key = 'e:' . $email;
                if ( count( $ids ) !== 1 || ! isset( $stats[ $guest_key ] ) ) {
                    continue;
                }
                $guest = $stats[ $guest_key ];
                $registered_key = 'u:' . $ids[0];
                if ( ! isset( $stats[ $registered_key ] ) ) {
                    $guest['customer_id'] = $ids[0];
                    $stats[ $registered_key ] = $guest;
                } else {
                    $registered = &$stats[ $registered_key ];
                    $registered['frequency'] += $guest['frequency'];
                    $registered['monetary'] += $guest['monetary'];
                    $registered['first_ts'] = min( $registered['first_ts'], $guest['first_ts'] );
                    $registered['last_ts'] = max( $registered['last_ts'], $guest['last_ts'] );
                    foreach ( [ 'email', 'phone' ] as $field ) {
                        if ( $registered[ $field ] === '' ) {
                            $registered[ $field ] = $guest[ $field ];
                        }
                    }
                    unset( $registered );
                }
                unset( $stats[ $guest_key ] );
            }
        }
    }

    /** Fill registered customer names with bounded bulk user queries. */
    private function hydrate_user_names( array &$stats ): void {
        if ( ! function_exists( 'get_users' ) || empty( $stats ) ) {
            return;
        }

        $ids = [];
        foreach ( $stats as $row ) {
            $id = (int) ( $row['customer_id'] ?? 0 );
            if ( $id > 0 ) {
                $ids[ $id ] = true;
            }
        }
        if ( empty( $ids ) ) {
            return;
        }

        $names = [];
        foreach ( array_chunk( array_keys( $ids ), 500 ) as $chunk ) {
            $users = get_users( [
                'include' => array_map( 'intval', $chunk ),
                'fields'  => [ 'ID', 'display_name' ],
                'number'  => count( $chunk ),
            ] );
            foreach ( (array) $users as $user ) {
                $name = isset( $user->display_name ) ? trim( (string) $user->display_name ) : '';
                if ( $name !== '' ) {
                    $names[ (int) $user->ID ] = $name;
                }
            }
        }

        foreach ( $stats as &$row ) {
            $id = (int) ( $row['customer_id'] ?? 0 );
            if ( $id > 0 && isset( $names[ $id ] ) ) {
                $row['display_name'] = $names[ $id ];
            }
        }
        unset( $row );
    }

    /** Insert a bounded batch, reducing one database round-trip per customer. */
    private function insert_rows( array $rows, string $computed_at ): int {
        global $wpdb;
        if ( empty( $rows ) ) {
            return 0;
        }

        $table = Schema::rfm_table();
        $cols  = [
            'customer_id', 'email', 'phone', 'display_name', 'recency_days',
            'frequency', 'monetary', 'r_score', 'f_score', 'm_score', 'segment',
            'first_order_at', 'last_order_at', 'computed_at',
        ];
        $format = '(%d,%s,%s,%s,%d,%d,%f,%d,%d,%d,%s,%s,%s,%s)';
        $values = [];
        $params = [];
        foreach ( $rows as $row ) {
            $values[] = $format;
            $params   = array_merge( $params, [
                (int) $row['customer_id'],
                (string) $row['email'],
                (string) $row['phone'],
                (string) $row['display_name'],
                (int) $row['recency_days'],
                (int) $row['frequency'],
                (float) $row['monetary'],
                (int) $row['r_score'],
                (int) $row['f_score'],
                (int) $row['m_score'],
                (string) $row['segment'],
                (string) $row['first_order_at'],
                (string) $row['last_order_at'],
                $computed_at,
            ] );
        }

        $sql = 'INSERT INTO ' . $table . ' (' . implode( ',', $cols ) . ') VALUES ' . implode( ',', $values );
        $result = $wpdb->query( $wpdb->prepare( $sql, $params ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        if ( false === $result ) {
            Logger::error( 'rfm_recompute_insert', 'RFM batch insert failed', [ 'rows' => count( $rows ) ] );
            return 0;
        }
        return count( $rows );
    }

    /** Acquire a small persistent lock; add_option is atomic at the DB layer. */
    private function acquire_lock(): bool {
        if ( ! function_exists( 'get_option' ) || ! function_exists( 'add_option' ) ) {
            return true;
        }
        $now      = time();
        $existing = get_option( self::LOCK_OPTION, false );
        if ( is_array( $existing ) && (int) ( $existing['expires'] ?? 0 ) > $now ) {
            return false;
        }
        if ( false !== $existing && function_exists( 'delete_option' ) ) {
            delete_option( self::LOCK_OPTION );
        }
        $token = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'nabz_rfm_', true );
        if ( ! add_option( self::LOCK_OPTION, [ 'token' => $token, 'expires' => $now + self::LOCK_TTL ], '', 'no' ) ) {
            return false;
        }
        $this->lock_token = $token;
        return true;
    }

    private function release_lock(): void {
        if ( $this->lock_token === null || ! function_exists( 'get_option' ) || ! function_exists( 'delete_option' ) ) {
            return;
        }
        $current = get_option( self::LOCK_OPTION, false );
        if ( is_array( $current ) && (string) ( $current['token'] ?? '' ) === $this->lock_token ) {
            delete_option( self::LOCK_OPTION );
        }
        $this->lock_token = null;
    }
}
