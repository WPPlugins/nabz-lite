<?php
namespace Nabz\Events;

defined( 'ABSPATH' ) || exit;

use Nabz\Jobs\Schema;
use Nabz\Support\Logger;

/**
 * One-click cart links handled at /nbz-cart/{action}/{id}/{sig}:
 *
 *  - reorder  → rebuild the cart from a past order's line items (consumable
 *               re-purchase, idea ۵.۲).
 *  - restore  → rebuild the cart from a stored abandoned cart (frictionless
 *               cart recovery — one click to pay, idea ۵.۱).
 *
 * Both actions empty the visitor's current cart, add the saved items and 302 to
 * checkout, so a single SMS tap lands the customer on a filled, ready-to-pay
 * checkout — even as a guest or on a new device. Links are signed with
 * {@see token()} (site-salt HMAC) so ids can't be enumerated.
 */
class CartLinkController {
    public function register(): void {
        add_action( 'init', [ $this, 'add_rewrite' ] );
        add_filter( 'query_vars', static function ( $v ) {
            $v[] = 'nabz_cart_action';
            $v[] = 'nabz_cart_id';
            $v[] = 'nabz_cart_sig';
            return $v;
        } );
        add_action( 'template_redirect', [ $this, 'maybe_handle' ], 1 );
    }

    public function add_rewrite(): void {
        add_rewrite_rule(
            '^nbz-cart/(reorder|restore)/([0-9]+)/([a-f0-9]{32,64})/?$',
            'index.php?nabz_cart_action=$matches[1]&nabz_cart_id=$matches[2]&nabz_cart_sig=$matches[3]',
            'top'
        );
    }

    /** Stable signature for an action+id link (site-salt based, no secret to manage). */
    public static function token( string $action, int $id ): string {
        return wp_hash( 'nabz_cart:' . $action . ':' . $id );
    }

    /** Build a one-click cart URL for the given action + id. */
    public static function url( string $action, int $id ): string {
        return home_url( '/nbz-cart/' . $action . '/' . $id . '/' . self::token( $action, $id ) );
    }

    public function maybe_handle(): void {
        $action = (string) get_query_var( 'nabz_cart_action' );
        $id     = (int) get_query_var( 'nabz_cart_id' );
        $sig    = (string) get_query_var( 'nabz_cart_sig' );
        if ( $action === '' || $id <= 0 ) {
            return;
        }
        if ( ! hash_equals( self::token( $action, $id ), $sig ) ) {
            wp_safe_redirect( home_url( '/' ), 302 );
            exit;
        }
        if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
            wp_safe_redirect( home_url( '/' ), 302 );
            exit;
        }

        $items = $action === 'reorder' ? $this->items_from_order( $id ) : $this->items_from_cart( $id );
        if ( empty( $items ) ) {
            wp_safe_redirect( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ), 302 );
            exit;
        }

        global $wpdb;
        $owner = $action === 'restore' ? (int) $wpdb->get_var( $wpdb->prepare(
            'SELECT customer_id FROM ' . Schema::carts_table() . ' WHERE id=%d', $id
        ) ) : 0;
        $added = $this->rebuild_cart( $items, $action === 'restore', $owner );
        Logger::info( 'cart_link', 'One-click cart link used', [ 'action' => $action, 'id' => $id, 'added' => $added ] );

        $target = $added > 0 && function_exists( 'wc_get_checkout_url' )
            ? wc_get_checkout_url()
            : ( function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' ) );
        wp_safe_redirect( $target, 302 );
        exit;
    }

    /** Replaying a recovery link continues the already-reminded cart cycle. */
    public function rebuild_cart( array $items, bool $restore = false, int $recovery_customer_id = 0 ): int {
        $preserve_reminder = static function (): bool { return true; };
        if ( $restore ) {
            add_filter( 'nabz_restoring_cart', $preserve_reminder );
        }
        try {
            WC()->cart->empty_cart();
            $added = 0;
            foreach ( $items as $it ) {
                $ok = WC()->cart->add_to_cart(
                    (int) $it['product_id'],
                    max( 1, (int) $it['quantity'] ),
                    (int) ( $it['variation_id'] ?? 0 )
                );
                if ( $ok ) {
                    $added++;
                }
            }
        } finally {
            if ( $restore ) {
                remove_filter( 'nabz_restoring_cart', $preserve_reminder );
            }
        }
        // Track only the final restored contents, preserving the existing marker.
        if ( $restore && $added > 0 ) {
            ( new AbandonedCartCoupon() )->prepare_recovery( $recovery_customer_id );
            do_action( 'woocommerce_cart_updated' );
        }
        return $added;
    }

    /**
     * Line items of a past order as [product_id, variation_id, quantity].
     *
     * @return array<int,array{product_id:int,variation_id:int,quantity:int}>
     */
    private function items_from_order( int $order_id ): array {
        if ( ! function_exists( 'wc_get_order' ) ) {
            return [];
        }
        $order = wc_get_order( $order_id );
        if ( ! $order instanceof \WC_Order ) {
            return [];
        }
        $out = [];
        foreach ( $order->get_items() as $item ) {
            if ( ! method_exists( $item, 'get_product_id' ) ) {
                continue;
            }
            $pid = (int) $item->get_product_id();
            if ( $pid <= 0 ) {
                continue;
            }
            $out[] = [
                'product_id'   => $pid,
                'variation_id' => (int) $item->get_variation_id(),
                'quantity'     => (int) $item->get_quantity(),
            ];
        }
        return $out;
    }

    /**
     * Stored items of an abandoned cart row.
     *
     * @return array<int,array{product_id:int,variation_id:int,quantity:int}>
     */
    private function items_from_cart( int $cart_id ): array {
        global $wpdb;
        $table = Schema::carts_table();
        $json = $wpdb->get_var( $wpdb->prepare(
            "SELECT cart_items FROM {$table} WHERE id = %d LIMIT 1",
            $cart_id
        ) );
        $items = $json ? json_decode( (string) $json, true ) : [];
        if ( ! is_array( $items ) ) {
            return [];
        }
        $out = [];
        foreach ( $items as $it ) {
            $pid = (int) ( $it['product_id'] ?? 0 );
            if ( $pid <= 0 ) {
                continue;
            }
            $out[] = [
                'product_id'   => $pid,
                'variation_id' => (int) ( $it['variation_id'] ?? 0 ),
                'quantity'     => (int) ( $it['quantity'] ?? 1 ),
            ];
        }
        return $out;
    }
}
