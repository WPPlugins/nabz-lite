<?php
namespace Nabz\Analytics;

defined( 'ABSPATH' ) || exit;

use Nabz\Api\Client;
use Nabz\Crm\Money;
use Nabz\Jobs\Schema as JobsSchema;
use Nabz\Settings\Options;

/** Resumable, PII-free mirror of the two sources used by AnalyticsRepository. */
final class Sync {
    private const STATE = 'nabz_analytics_sync_state';
    private const LIMIT = 200;
    private Client $client;

    public function __construct( Client $client ) {
        $this->client = $client;
    }

    /** Called by the native scheduler, never on the customer redirect path. */
    public function run(): void {
        if ( ! Options::account_connected() ) {
            return;
        }
        $scope = $this->client->analytics_scope();
        $state = get_option( self::STATE, [] );
        if ( ! is_array( $state ) || ( $state['scope'] ?? '' ) !== $scope ) {
            $state = [ 'scope' => $scope, 'phase' => 'jobs', 'cursor' => 0, 'next_at' => 0 ];
        }
        if ( (int) ( $state['next_at'] ?? 0 ) > time() ) {
            return;
        }
        // Two bounded pages per worker invocation; the next minute resumes it.
        for ( $page = 0; $page < 2; $page++ ) {
            if ( empty( $state['pending'] ) ) {
                $phase = $state['phase'];
                $cursor = $phase === 'orders' ? (int) ( $state['orders_cursor'] ?? 0 ) : (int) $state['cursor'];
                $batch = $this->page( $phase, $cursor );
                $next = $state;
                $unchanged = false;
                if ( $phase === 'orders' ) {
                    // Attribution rows are inserted once per order. Resume from the
                    // last acknowledged row instead of loading old Woo orders again.
                    $next['orders_cursor'] = $batch['cursor'];
                } else {
                    $hash_key = $phase . ':' . $cursor;
                    $content = $batch['records'];
                    foreach ( $content as &$record ) {
                        unset( $record['source_updated_at'] );
                    }
                    unset( $record );
                    $hash = hash( 'sha256', wp_json_encode( $content ) );
                    $unchanged = ( $state['hashes'][ $hash_key ] ?? '' ) === $hash;
                    $next['hashes'][ $hash_key ] = $hash;
                    $next['cursor'] = $batch['cursor'];
                }
                if ( $batch['finished'] ) {
                    $next['phase'] = $this->next_phase( $phase );
                    $next['cursor'] = 0;
                    if ( $next['phase'] === 'jobs' ) {
                        $next['next_at'] = time() + 15 * MINUTE_IN_SECONDS;
                    }
                }
                if ( ! $batch['records'] || $unchanged ) {
                    $state = $next;
                } else {
                    // Persist the exact snapshot before HTTP. A lost response
                    // replays the same key/body even when clicks have changed.
                    $payload = $phase === 'orders'
                        ? [ 'clicks' => [], 'attributed_orders' => $batch['records'] ]
                        : [ 'clicks' => $batch['records'], 'attributed_orders' => [] ];
                    $state['pending'] = [
                        'payload' => $payload,
                        'key' => 'wp-analytics-' . hash( 'sha256', $scope . wp_json_encode( $payload ) ),
                        'next' => $next,
                    ];
                }
                update_option( self::STATE, $state, false );
            }
            if ( ! empty( $state['pending'] ) ) {
                $pending = $state['pending'];
                $response = $this->client->analytics_sync( $pending['payload'], $pending['key'] );
                if ( empty( $response['ok'] ) || ! is_array( $response['body'] ?? null )
                    || ! array_key_exists( 'idempotent_replay', $response['body'] ) ) {
                    // No credentials, wallet or queue mutation on analytics failure.
                    throw new \RuntimeException( 'analytics_sync_failed' );
                }
                $state = $pending['next'];
                update_option( self::STATE, $state, false );
            }
            if ( (int) ( $state['next_at'] ?? 0 ) > time() ) {
                update_option( 'nabz_analytics_last_sync', time(), false );
                break;
            }
        }
    }

    private function next_phase( string $phase ): string {
        if ( $phase === 'jobs' ) {
            return 'links';
        }
        if ( $phase === 'links' && function_exists( 'wc_get_order' ) && get_option( 'nabz_premium_schema_version', 0 ) ) {
            return 'orders';
        }
        return 'jobs';
    }

    /** @return array{records:array,cursor:int,finished:bool} */
    private function page( string $phase, int $cursor ): array {
        if ( $phase === 'orders' ) {
            return $this->order_page( $cursor );
        }
        global $wpdb;
        $now = gmdate( 'Y-m-d\TH:i:s\Z' );
        $records = [];
        if ( $phase === 'jobs' ) {
            $table = JobsSchema::jobs_table();
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT id, payload, updated_at FROM {$table}
                 WHERE job_type = 'sms_send' AND status = 'completed' AND id > %d ORDER BY id LIMIT %d",
                $cursor, self::LIMIT
            ), ARRAY_A );
            $this->check_query();
            foreach ( (array) $rows as $row ) {
                $cursor = (int) $row['id'];
                $payload = json_decode( (string) $row['payload'], true );
                if ( ! is_array( $payload ) || empty( $payload['message_type'] ) || ! empty( $payload['delivery']['simulated'] )
                    || in_array( strtolower( trim( (string) ( $payload['delivery']['status'] ?? '' ) ) ), [ 'failed', 'failed_final' ], true ) ) {
                    continue;
                }
                $record = [
                    'external_click_id' => 'wp-job:' . hash( 'sha256', 'job:' . $row['id'] ),
                    'campaign_key' => substr( (string) $payload['message_type'], 0, 64 ),
                    'message_type' => substr( (string) $payload['message_type'], 0, 64 ),
                    'click_count' => 0,
                    'sent_at' => $this->utc( (string) $row['updated_at'], false ),
                    'source_updated_at' => $now,
                ];
                $campaign = (string) ( $payload['parameters']['campaign_key'] ?? '' );
                if ( $record['message_type'] === 'campaign' && preg_match( '/^[a-f0-9]{40}$/D', $campaign ) ) {
                    $status = strtolower( trim( (string) ( $payload['delivery']['status'] ?? '' ) ) );
                    if ( in_array( $status, [ 'sent', 'delivered' ], true ) ) {
                        $record['campaign_key'] = 'wp:' . $campaign;
                        if ( ! empty( $payload['idempotency_key'] ) ) {
                            $record['message_idempotency_key'] = 'wp-send:' . hash( 'sha256', (string) $payload['idempotency_key'] );
                        }
                    } elseif ( $status !== '' ) {
                        $record['campaign_key'] = 'wp-unconfirmed';
                    }
                }
                $records[] = $record;
            }
        } else {
            $table = Schema::clicks_table();
            $rows = $wpdb->get_results( $wpdb->prepare(
                "SELECT MIN(id) AS id, COALESCE(send_key, short_code) AS send_group, campaign, message_type,
                    SUM(click_count) AS click_count, MIN(sent_at) AS sent_at,
                    MIN(first_clicked_at) AS first_clicked_at, MAX(last_clicked_at) AS last_clicked_at
                 FROM {$table} WHERE sent_at IS NOT NULL
                 GROUP BY COALESCE(send_key, short_code), campaign, message_type
                 HAVING MIN(id) > %d ORDER BY MIN(id) LIMIT %d",
                $cursor, self::LIMIT
            ), ARRAY_A );
            $this->check_query();
            foreach ( (array) $rows as $row ) {
                $cursor = (int) $row['id'];
                $record = [
                    'external_click_id' => $this->link_id( $row ),
                    'campaign_key' => (string) $row['campaign'],
                    'message_type' => (string) $row['message_type'],
                    'click_count' => (int) $row['click_count'],
                    'sent_at' => $this->utc( (string) $row['sent_at'], true ),
                    'first_clicked_at' => $this->utc( $row['first_clicked_at'], true ),
                    'last_clicked_at' => $this->utc( $row['last_clicked_at'], true ),
                    'source_updated_at' => $now,
                ];
                if ( $row['message_type'] === 'campaign' && preg_match( '/^[a-f0-9]{64}$/D', $row['send_group'] ) ) {
                    $record['message_idempotency_key'] = 'wp-send:' . $row['send_group'];
                }
                $records[] = $record;
            }
        }
        return [ 'records' => $records, 'cursor' => $cursor, 'finished' => count( (array) $rows ) < self::LIMIT ];
    }

    private function order_page( int $cursor ): array {
        global $wpdb;
        if ( ! function_exists( 'wc_get_order' ) || ! get_option( 'nabz_premium_schema_version', 0 ) ) {
            return [ 'records' => [], 'cursor' => $cursor, 'finished' => true ];
        }
        $attribution = Schema::attribution_table();
        $clicks = Schema::clicks_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT a.id, a.order_id, a.campaign, a.message_type, a.revenue, a.attributed_at,
                    COALESCE(c.send_key, c.short_code) AS send_group, c.campaign AS click_campaign,
                    c.message_type AS click_type
             FROM {$attribution} a LEFT JOIN {$clicks} c ON c.id = a.click_id
             WHERE a.id > %d ORDER BY a.id LIMIT %d",
            $cursor, self::LIMIT
        ), ARRAY_A );
        $this->check_query();
        $records = [];
        $now = time();
        $updated_at = gmdate( 'Y-m-d\TH:i:s\Z', $now );
        $oldest = gmdate( 'Y-m-d\TH:i:s\Z', $now - ( 10 * 365 - 1 ) * DAY_IN_SECONDS );
        $latest = gmdate( 'Y-m-d\TH:i:s\Z', $now + 4 * MINUTE_IN_SECONDS );
        foreach ( (array) $rows as $row ) {
            $cursor = (int) $row['id'];
            $order = wc_get_order( (int) $row['order_id'] );
            $revenue = $order instanceof \WC_Order ? Money::to_rials( (float) $row['revenue'], $order->get_currency() ) : null;
            $attributed_at = $this->utc( $row['attributed_at'], true );
            if ( $revenue === null || $revenue < 0 || $revenue > 10000000000000 || ! $attributed_at
                || $attributed_at < $oldest || $attributed_at > $latest ) {
                continue;
            }
            $records[] = [
                'external_order_id' => 'wp-order:' . hash( 'sha256', (string) $row['order_id'] ),
                'external_click_id' => $row['send_group'] !== null ? $this->link_id( [
                    'send_group' => $row['send_group'], 'campaign' => $row['click_campaign'], 'message_type' => $row['click_type'],
                ] ) : null,
                'campaign_key' => $row['campaign'],
                'message_type' => $row['message_type'],
                'revenue_irr' => (int) round( $revenue ),
                'currency' => 'IRR',
                'attributed_at' => $attributed_at,
                'source_updated_at' => $updated_at,
            ];
        }
        return [ 'records' => $records, 'cursor' => $cursor, 'finished' => count( (array) $rows ) < self::LIMIT ];
    }

    private function link_id( array $row ): string {
        return 'wp-link:' . hash( 'sha256', wp_json_encode( [ $row['send_group'], $row['campaign'], $row['message_type'] ] ) );
    }

    private function check_query(): void {
        global $wpdb;
        if ( $wpdb->last_error !== '' ) {
            throw new \RuntimeException( 'analytics_sync_query_failed' );
        }
    }

    private function utc( ?string $value, bool $local ): ?string {
        if ( ! $value || $value === '0000-00-00 00:00:00' ) {
            return null;
        }
        $utc = $local ? get_gmt_from_date( $value ) : $value;
        return str_replace( ' ', 'T', $utc ) . 'Z';
    }
}
