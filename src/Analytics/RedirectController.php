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
        nocache_headers();
        global $wpdb;
        $table = Schema::clicks_table();
        $row   = $wpdb->get_row(
            $wpdb->prepare( "SELECT id, campaign, target_url FROM {$table} WHERE short_code = %s LIMIT 1", $code ),
            ARRAY_A
        );
        if ( ! $row ) {
            wp_safe_redirect( home_url( '/' ), 302 );
            exit;
        }

        // HEAD requests and declared browser prefetches are not user clicks.
        $purpose = (string) ( $_SERVER['HTTP_SEC_PURPOSE'] ?? '' ) . ' ' . (string) ( $_SERVER['HTTP_PURPOSE'] ?? '' );
        if ( ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) === 'GET' && ! preg_match( '/\bprefetch\b/i', $purpose ) ) {
            $this->record_click( (int) $row['id'] );
        }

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

    /** Increment in one database operation so concurrent clicks cannot be lost. */
    public function record_click( int $id ): void {
        global $wpdb;
        $table = Schema::clicks_table();
        $now   = current_time( 'mysql' );
        $ip    = sanitize_text_field( wp_unslash( (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) ) );
        $ua    = sanitize_text_field( wp_unslash( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ) );
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET
                ip = CASE WHEN click_count = 0 THEN %s ELSE ip END,
                user_agent = CASE WHEN click_count = 0 THEN %s ELSE user_agent END,
                first_clicked_at = COALESCE(first_clicked_at, %s),
                last_clicked_at = %s,
                click_count = click_count + 1
             WHERE id = %d",
            substr( $ip, 0, 45 ), substr( $ua, 0, 255 ), $now, $now, $id
        ) );
    }
}
