<?php
namespace Nabz\Analytics;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- The clicks table identifier is returned by the plugin-owned Schema class; the short code is prepared.

/**
 * Handles short-link redirects at /ss/{code}.
 * - Increments click_count
 * - Stores first/last click timestamps + IP + UA on first click
 * - Appends UTM params and 302s to the original target URL
 */
class RedirectController {
    public function register(): void {
        add_action( 'init', [ $this, 'add_rewrite' ] );
        add_filter( 'query_vars', static function ( $v ) {
            $v[] = 'nabz_track';
            return $v;
        } );
        add_action( 'template_redirect', [ $this, 'maybe_handle' ], 1 );
    }

    public function add_rewrite(): void {
        add_rewrite_rule( '^ss/([a-zA-Z0-9]{4,12})/?$', 'index.php?nabz_track=$matches[1]', 'top' );
    }

    public function maybe_handle(): void {
        $code = get_query_var( 'nabz_track' );
        if ( ! is_string( $code ) || $code === '' ) {
            return;
        }
        global $wpdb;
        $table = Schema::clicks_table();
        $row   = $wpdb->get_row(
            $wpdb->prepare( "SELECT id, campaign, target_url, click_count FROM {$table} WHERE short_code = %s LIMIT 1", $code ),
            ARRAY_A
        );
        if ( ! $row ) {
            wp_safe_redirect( home_url( '/' ), 302 );
            exit;
        }

        // Record click
        $now    = current_time( 'mysql' );
        $is_first = ( (int) $row['click_count'] === 0 );
        $update = [
            'click_count'     => (int) $row['click_count'] + 1,
            'last_clicked_at' => $now,
        ];
        if ( $is_first ) {
            $remote_addr = isset( $_SERVER['REMOTE_ADDR'] )
                ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) )
                : '';
            $user_agent = isset( $_SERVER['HTTP_USER_AGENT'] )
                ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) )
                : '';
            $update['first_clicked_at'] = $now;
            $update['ip']               = substr( $remote_addr, 0, 45 );
            $update['user_agent']       = substr( $user_agent, 0, 255 );
        }
        $wpdb->update( $table, $update, [ 'id' => (int) $row['id'] ] );

        // Append UTM params and redirect
        $target = (string) $row['target_url'];
        $target = add_query_arg( [
            'utm_source'   => 'sms',
            'utm_medium'   => 'sms',
            'utm_campaign' => (string) $row['campaign'],
            'utm_content'  => $code,
        ], $target );

        $target = wp_validate_redirect( $target, home_url( '/' ) );
        wp_safe_redirect( $target, 302 );
        exit;
    }
}
