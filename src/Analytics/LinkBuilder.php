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
 * Each call inserts a row in nabz_clicks and returns a short URL routed
 * through RedirectController, which records the click then 302s to target_url
 * with UTM parameters appended.
 */
class LinkBuilder {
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
