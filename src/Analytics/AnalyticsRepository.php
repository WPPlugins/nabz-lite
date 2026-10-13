<?php
namespace Nabz\Analytics;

defined( 'ABSPATH' ) || exit;

use Nabz\Jobs\Schema as JobsSchema;

/**
 * Read-only queries for the analytics dashboard.
 *
 * Link clicks still live in nabz_clicks, while successful sends are recorded in
 * the local sms_send queue. The latter is the authoritative source for sends in
 * the current centralized-delivery contract, including messages that have no
 * trackable URL.
 */
class AnalyticsRepository {
    /**
     * Build a campaign WHERE fragment from selected category types and an optional
     * "other" bucket (campaigns not in any known group). Returns [sql, params].
     *
     * @param string[] $include    Explicit campaign values to include.
     * @param bool     $include_other Also include campaigns outside $all_known.
     * @param string[] $all_known  Every campaign that belongs to a known group.
     * @return array{0:string,1:array<int,string>}
     */
    public function campaign_filter_sql( array $include, bool $include_other, array $all_known ): array {
        $clauses = [];
        $params  = [];
        $include = array_values( array_unique( array_filter( $include, 'strlen' ) ) );
        if ( $include ) {
            $ph        = implode( ',', array_fill( 0, count( $include ), '%s' ) );
            $clauses[] = "campaign IN ($ph)";
            $params    = array_merge( $params, $include );
        }
        if ( $include_other && $all_known ) {
            $ph        = implode( ',', array_fill( 0, count( $all_known ), '%s' ) );
            $clauses[] = "campaign NOT IN ($ph)";
            $params    = array_merge( $params, $all_known );
        }
        if ( ! $clauses ) {
            return [ '1=0', [] ]; // nothing selected → match nothing
        }
        return [ '(' . implode( ' OR ', $clauses ) . ')', $params ];
    }

    /** Returns one row of overall KPIs for the date range. */
    public function totals( string $from, string $to, string $extra_where = '', array $extra_params = [] ): array {
        global $wpdb;
        $table  = Schema::clicks_table();
        $where  = 'sent_at BETWEEN %s AND %s';
        $params = [ $from, $to ];
        if ( $extra_where !== '' ) {
            $where  .= ' AND ' . $extra_where;
            $params  = array_merge( $params, $extra_params );
        }
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT
                COUNT(DISTINCT COALESCE(send_key, short_code)) AS sent_count,
                SUM(click_count) AS click_count,
                COUNT(DISTINCT CASE WHEN click_count > 0 THEN COALESCE(send_key, short_code) END) AS unique_clicked
             FROM {$table}
             WHERE {$where}",
            $params
        ), ARRAY_A );
        $sent  = (int) ( $row['sent_count'] ?? 0 );
        $clicks = (int) ( $row['click_count'] ?? 0 );
        $unique = (int) ( $row['unique_clicked'] ?? 0 );
        $ctr   = $sent > 0 ? round( $unique / $sent * 100, 1 ) : 0;
        return [
            'sent'           => $sent,
            'clicks'         => $clicks,
            'unique_clicked' => $unique,
            'ctr'            => $ctr,
        ];
    }

    /** Breakdown by campaign for the date range. */
    public function by_campaign( string $from, string $to, string $extra_where = '', array $extra_params = [] ): array {
        global $wpdb;
        $table  = Schema::clicks_table();
        $where  = 'sent_at BETWEEN %s AND %s';
        $params = [ $from, $to ];
        if ( $extra_where !== '' ) {
            $where  .= ' AND ' . $extra_where;
            $params  = array_merge( $params, $extra_params );
        }
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT
                campaign,
                COUNT(DISTINCT COALESCE(send_key, short_code)) AS sent_count,
                SUM(click_count) AS click_count,
                COUNT(DISTINCT CASE WHEN click_count > 0 THEN COALESCE(send_key, short_code) END) AS unique_clicked,
                MAX(last_clicked_at) AS last_click
             FROM {$table}
             WHERE {$where}
             GROUP BY campaign
             ORDER BY click_count DESC, sent_count DESC",
            $params
        ), ARRAY_A );
        $out = [];
        foreach ( (array) $rows as $r ) {
            $sent   = (int) $r['sent_count'];
            $clicks = (int) $r['click_count'];
            $unique = (int) $r['unique_clicked'];
            $out[] = [
                'campaign'       => (string) $r['campaign'],
                'sent'           => $sent,
                'clicks'         => $clicks,
                'unique_clicked' => $unique,
                'ctr'            => $sent > 0 ? round( $unique / $sent * 100, 1 ) : 0,
                'last_click'     => $r['last_click'],
            ];
        }
        return $out;
    }

    /** Daily series for the range: [['date'=>'2026-05-01','sent'=>N,'clicks'=>N], ...] */
    public function daily_series( string $from, string $to, string $extra_where = '', array $extra_params = [] ): array {
        global $wpdb;
        $table = Schema::clicks_table();
        $tail  = $extra_where !== '' ? ' AND ' . $extra_where : '';
        $sent_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT DATE(sent_at) AS d, COUNT(DISTINCT COALESCE(send_key, short_code)) AS n
             FROM {$table}
             WHERE sent_at BETWEEN %s AND %s{$tail}
             GROUP BY DATE(sent_at)",
            array_merge( [ $from, $to ], $extra_params )
        ), ARRAY_A );
        $click_rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT DATE(last_clicked_at) AS d, SUM(click_count) AS n
             FROM {$table}
             WHERE sent_at IS NOT NULL AND last_clicked_at IS NOT NULL AND last_clicked_at BETWEEN %s AND %s{$tail}
             GROUP BY DATE(last_clicked_at)",
            array_merge( [ $from, $to ], $extra_params )
        ), ARRAY_A );

        $map = [];
        foreach ( (array) $sent_rows as $r ) {
            $map[ $r['d'] ]['sent'] = (int) $r['n'];
        }
        foreach ( (array) $click_rows as $r ) {
            $map[ $r['d'] ]['clicks'] = (int) $r['n'];
        }
        // Build a contiguous date series
        $out = [];
        $start = strtotime( $from );
        $end   = strtotime( $to );
        for ( $t = $start; $t <= $end; $t += DAY_IN_SECONDS ) {
            $d = gmdate( 'Y-m-d', $t );
            $out[] = [
                'date'   => $d,
                'sent'   => $map[ $d ]['sent']   ?? 0,
                'clicks' => $map[ $d ]['clicks'] ?? 0,
            ];
        }
        return $out;
    }

    /**
     * Return successful SMS jobs grouped by message type and local calendar day.
     *
     * Jobs store UTC timestamps, whereas the click table and dashboard range use
     * the WordPress site's local timezone. Convert the query bounds to UTC and
     * convert each completed job back to local time before grouping it.
     *
     * @param string[] $include Explicit message types to include.
     * @param bool     $include_other Include types outside $all_known.
     * @param string[] $all_known Every type belonging to a known group.
     * @return array{total:int,by_campaign:array<string,int>,daily:array<string,int>}
     */
    public function sent_summary( string $from, string $to, array $include = [], bool $include_other = false, array $all_known = [] ): array {
        global $wpdb;

        $from_utc = $this->local_to_utc( $from );
        $to_utc   = $this->local_to_utc( $to );
        $table    = JobsSchema::jobs_table();
        $rows     = $wpdb->get_results( $wpdb->prepare(
            "SELECT payload, updated_at
             FROM {$table}
             WHERE job_type = 'sms_send'
               AND status = 'completed'
               AND updated_at BETWEEN %s AND %s
             ORDER BY id ASC",
            $from_utc,
            $to_utc
        ), ARRAY_A );

        $include  = array_values( array_unique( array_filter( array_map( 'strval', $include ), 'strlen' ) ) );
        $all_known = array_values( array_unique( array_filter( array_map( 'strval', $all_known ), 'strlen' ) ) );
        $summary  = [
            'total'        => 0,
            'by_campaign'  => [],
            'daily'        => [],
        ];

        foreach ( (array) $rows as $row ) {
            $payload = json_decode( (string) ( $row['payload'] ?? '' ), true );
            if ( ! is_array( $payload ) ) {
                continue;
            }
            if ( ! empty( $payload['delivery']['simulated'] ) ) {
                continue;
            }
            $message_type = trim( (string) ( $payload['message_type'] ?? '' ) );
            if ( ! $this->message_type_selected( $message_type, $include, $include_other, $all_known ) ) {
                continue;
            }
            // A completed queue row represents an accepted send. Keep this
            // guard for old rows that may have persisted a definitive failure
            // in their delivery metadata before Sender normalized the outcome.
            $delivery_status = strtolower( trim( (string) ( $payload['delivery']['status'] ?? '' ) ) );
            if ( in_array( $delivery_status, [ 'failed', 'failed_final' ], true ) ) {
                continue;
            }

            $date = $this->local_date( (string) ( $row['updated_at'] ?? '' ) );
            if ( $date === '' ) {
                continue;
            }
            $summary['total']++;
            $summary['by_campaign'][ $message_type ] = ( $summary['by_campaign'][ $message_type ] ?? 0 ) + 1;
            $summary['daily'][ $date ] = ( $summary['daily'][ $date ] ?? 0 ) + 1;
        }

        return $summary;
    }

    /** Merge sent-job counts into the click-based KPI without double counting. */
    public function merge_totals( array $click_totals, array $sent_summary ): array {
        $sent = max( (int) ( $click_totals['sent'] ?? 0 ), (int) ( $sent_summary['total'] ?? 0 ) );
        $unique = (int) ( $click_totals['unique_clicked'] ?? 0 );
        $clicks = (int) ( $click_totals['clicks'] ?? 0 );
        return [
            'sent'           => $sent,
            'clicks'         => $clicks,
            'unique_clicked' => $unique,
            'ctr'            => $sent > 0 ? round( $unique / $sent * 100, 1 ) : 0,
        ];
    }

    /** Merge per-campaign sent counts, retaining click metrics from nabz_clicks. */
    public function merge_by_campaign( array $click_rows, array $sent_summary ): array {
        $rows = [];
        foreach ( $click_rows as $row ) {
            $campaign = (string) ( $row['campaign'] ?? '' );
            if ( $campaign === '' ) {
                continue;
            }
            $rows[ $campaign ] = $row;
        }
        foreach ( (array) ( $sent_summary['by_campaign'] ?? [] ) as $campaign => $sent ) {
            $campaign = (string) $campaign;
            if ( $campaign === '' ) {
                continue;
            }
            if ( ! isset( $rows[ $campaign ] ) ) {
                $rows[ $campaign ] = [
                    'campaign'       => $campaign,
                    'sent'           => 0,
                    'clicks'         => 0,
                    'unique_clicked' => 0,
                    'ctr'            => 0,
                    'last_click'     => null,
                ];
            }
            // A trackable send is present in both sources. max() keeps it one
            // send while still surfacing non-trackable sends from the queue.
            $rows[ $campaign ]['sent'] = max( (int) ( $rows[ $campaign ]['sent'] ?? 0 ), (int) $sent );
        }
        foreach ( $rows as &$row ) {
            $sent = (int) ( $row['sent'] ?? 0 );
            $row['clicks'] = (int) ( $row['clicks'] ?? 0 );
            $row['unique_clicked'] = (int) ( $row['unique_clicked'] ?? 0 );
            $row['ctr'] = $sent > 0 ? round( $row['unique_clicked'] / $sent * 100, 1 ) : 0;
            $row['last_click'] = $row['last_click'] ?? null;
        }
        unset( $row );
        usort( $rows, static function ( array $a, array $b ): int {
            return ( (int) $b['clicks'] <=> (int) $a['clicks'] )
                ?: ( (int) $b['sent'] <=> (int) $a['sent'] );
        } );
        return array_values( $rows );
    }

    /** Merge sent-job counts into the contiguous daily click series. */
    public function merge_daily_series( array $daily, array $sent_summary ): array {
        $sent_by_day = (array) ( $sent_summary['daily'] ?? [] );
        foreach ( $daily as &$row ) {
            $date = (string) ( $row['date'] ?? '' );
            $row['sent'] = max( (int) ( $row['sent'] ?? 0 ), (int) ( $sent_by_day[ $date ] ?? 0 ) );
            $row['clicks'] = (int) ( $row['clicks'] ?? 0 );
        }
        unset( $row );
        return $daily;
    }

    private function message_type_selected( string $message_type, array $include, bool $include_other, array $all_known ): bool {
        if ( $message_type === '' ) {
            return false;
        }
        if ( in_array( $message_type, $include, true ) ) {
            return true;
        }
        return $include_other && ! in_array( $message_type, $all_known, true );
    }

    private function local_to_utc( string $local ): string {
        if ( function_exists( 'get_gmt_from_date' ) ) {
            return (string) get_gmt_from_date( $local );
        }
        return $local;
    }

    private function local_date( string $utc ): string {
        $utc = trim( $utc );
        if ( $utc === '' || $utc === '0000-00-00 00:00:00' ) {
            return '';
        }
        try {
            $source_tz = new \DateTimeZone( 'UTC' );
            $target_tz = function_exists( 'wp_timezone' ) ? wp_timezone() : $source_tz;
            return ( new \DateTimeImmutable( $utc, $source_tz ) )->setTimezone( $target_tz )->format( 'Y-m-d' );
        } catch ( \Exception $e ) {
            return '';
        }
    }
}
