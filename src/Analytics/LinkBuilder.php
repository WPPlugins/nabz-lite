<?php
namespace Nabz\Analytics;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- The clicks table identifier is returned by the plugin-owned Schema class; all external values are prepared.

/**
 * Generates short SMS-friendly tracking links.
 *
 * Usage:
 *   $url = LinkBuilder::create( 'abandoned_cart', 'abandoned_cart', 'https://shop.com/cart/', [
 *       'user_id' => 42, 'mobile' => '0912...', 'order_id' => 0,
 *   ] );
 *   // → "https://site.com/ss/Xy3Q9k"
 *
 * New SMS jobs use prepare_parameters(): one stable URL per send/destination,
 * initially pending. The production shortener wraps this site's tracking URL.
 * create() remains available for legacy integrations.
 */
class LinkBuilder {
    /**
     * Wrap actionable same-site URLs before the backend shortens them. Never
     * wrap foreign destinations: doing so would hide them from its validator.
     * Both campaign aliases must resolve to exactly the same tracking URL.
     *
     * @param array<string,mixed> $parameters
     * @return array<string,mixed>
     */
    public static function prepare_parameters( string $message_type, array $parameters, string $idempotency_key, string $customer ): array {
        foreach ( $parameters as $key => $value ) {
            if ( ! is_string( $key ) || ! is_string( $value )
                || ( ! in_array( $key, [ 'link', 'tracked_url' ], true ) && substr( $key, -4 ) !== '_url' )
                || ! self::same_site_url( $value )
            ) {
                continue;
            }
            $parameters[ $key ] = self::for_send( $message_type, $value, $idempotency_key, [
                'user_id'  => (int) ( $parameters['user_id'] ?? 0 ),
                'mobile'   => $customer,
                'order_id' => (int) ( $parameters['order_id'] ?? 0 ),
            ] );
        }
        return $parameters;
    }

    private static function same_site_url( string $url ): bool {
        $home = wp_parse_url( home_url( '/' ) );
        $dest = wp_parse_url( $url );
        return is_array( $home ) && is_array( $dest )
            && in_array( strtolower( (string) ( $dest['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
            && strtolower( (string) ( $dest['scheme'] ?? '' ) ) === strtolower( (string) ( $home['scheme'] ?? '' ) )
            && strtolower( (string) ( $dest['host'] ?? '' ) ) === strtolower( (string) ( $home['host'] ?? '' ) )
            && (int) ( $dest['port'] ?? 0 ) === (int) ( $home['port'] ?? 0 )
            && empty( $dest['user'] ) && empty( $dest['pass'] );
    }

    /** A deterministic code survives timeouts, worker crashes and API replays. */
    private static function for_send( string $message_type, string $target_url, string $idempotency_key, array $meta ): string {
        global $wpdb;
        $table    = Schema::clicks_table();
        $send_key = hash( 'sha256', $idempotency_key );
        $digest   = hash( 'sha256', $send_key . '|' . $target_url, true );
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        $code     = '';
        for ( $i = 0; $i < 12; $i++ ) {
            $code .= $alphabet[ ord( $digest[ $i ] ) % 62 ];
        }

        // No mutation on replay, including the original send timestamp. The
        // unique code also makes concurrent workers converge on the same row.
        $inserted = $wpdb->query( $wpdb->prepare(
            "INSERT INTO {$table} (short_code, campaign, message_type, target_url, user_id, mobile, order_id, send_key, sent_at)
             VALUES (%s, %s, %s, %s, %d, %s, %d, %s, NULL)
             ON DUPLICATE KEY UPDATE id = id",
            $code, substr( $message_type, 0, 64 ), substr( $message_type, 0, 64 ), $target_url,
            $meta['user_id'], substr( $meta['mobile'], 0, 20 ), $meta['order_id'], $send_key
        ) );
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT target_url, send_key FROM {$table} WHERE short_code = %s", $code
        ), ARRAY_A );
        if ( $inserted === false || ! $row || $row['target_url'] !== $target_url || $row['send_key'] !== $send_key ) {
            // Fail before sending rather than silently losing analytics or
            // changing the URL (and therefore the backend request fingerprint).
            throw new \RuntimeException( 'ساخت لینک قابل‌ردیابی پیامک انجام نشد.' );
        }

        // Query routing works with plain permalinks and on upgraded sites
        // without requiring a rewrite flush or a web-server configuration edit.
        return add_query_arg( 'nabz_track', $code, home_url( '/' ) );
    }

    public static function mark_sent( string $idempotency_key ): void {
        global $wpdb;
        $table = Schema::clicks_table();
        if ( $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET sent_at = %s WHERE send_key = %s AND sent_at IS NULL",
            current_time( 'mysql' ), hash( 'sha256', $idempotency_key )
        ) ) === false ) {
            // A worker retry uses the same backend idempotency key and cannot
            // send or charge twice, but can repair this local write failure.
            throw new \RuntimeException( 'ثبت آمار ارسال پیامک انجام نشد.' );
        }
    }

    /**
     * @param array{user_id?:int,mobile?:string,order_id?:int} $meta
     */
    public static function create( string $campaign, string $message_type, string $target_url, array $meta = [] ): string {
        global $wpdb;
        if ( $target_url === '' ) {
            return '';
        }
        $table = Schema::clicks_table();
        $code  = self::unique_short_code();

        $wpdb->insert(
            $table,
            [
                'short_code'   => $code,
                'campaign'     => substr( $campaign, 0, 64 ),
                'message_type' => substr( $message_type, 0, 64 ),
                'target_url'   => $target_url,
                'user_id'      => isset( $meta['user_id'] ) ? (int) $meta['user_id'] : null,
                'mobile'       => isset( $meta['mobile'] ) ? substr( (string) $meta['mobile'], 0, 20 ) : null,
                'order_id'     => isset( $meta['order_id'] ) ? (int) $meta['order_id'] : null,
                'sent_at'      => current_time( 'mysql' ),
            ],
            [ '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s' ]
        );
        return home_url( '/ss/' . $code );
    }

    /** Generate a base62 short code that does not collide with an existing row. Retries up to 5 times. */
    private static function unique_short_code(): string {
        global $wpdb;
        $table = Schema::clicks_table();
        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        for ( $i = 0; $i < 5; $i++ ) {
            $code = '';
            for ( $j = 0; $j < 6; $j++ ) {
                $code .= $alphabet[ random_int( 0, 61 ) ];
            }
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE short_code = %s LIMIT 1", $code ) );
            if ( ! $exists ) return $code;
        }
        // fallback to longer code on extreme collision (cosmically unlikely)
        return bin2hex( random_bytes( 6 ) );
    }
}
