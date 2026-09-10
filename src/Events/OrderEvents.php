<?php
namespace Nabz\Events;

defined( 'ABSPATH' ) || exit;

use Nabz\Container;
use Nabz\Jobs\Dispatcher;
use Nabz\Settings\Options;

class OrderEvents {
    private Dispatcher $dispatcher;

    public function __construct( Container $c ) {
        $this->dispatcher = $c->get( Dispatcher::class );
    }

    public function register(): void {
        add_action( 'woocommerce_order_status_changed', [ $this, 'on_status_changed' ], 10, 4 );
        add_action( 'woocommerce_payment_complete',     [ $this, 'on_payment_complete' ], 10, 1 );
        add_action( 'woocommerce_order_status_failed',  [ $this, 'on_payment_failed' ], 10, 1 );
    }

    public function on_status_changed( $order_id, $from, $to, $order ): void {
        $type_map = [
            'processing' => 'order_processing',
            'completed'  => 'order_completed',
            'cancelled'  => 'order_cancelled',
            'on-hold'    => 'order_on_hold',
            'refunded'   => 'order_refunded',
        ];
        if ( $to === 'shipped' ) {
            // Shipment delivery is an extension point owned by Nabz Premium.
            // Lite deliberately emits no message when no paid runtime listens.
            do_action( 'nabz_order_shipped', $order );
            return;
        }
        if ( ! isset( $type_map[ $to ] ) ) {
            return;
        }
        // پیامک سفارش جدید برای مدیر (سفارش‌های نقدی/بانکی که payment_complete ندارند).
        if ( in_array( $to, [ 'processing', 'on-hold' ], true ) ) {
            $this->notify_admin_new_order( $order );
        }
        $phone = Helpers::order_phone( $order );
        if ( $phone === '' ) {
            return;
        }
        $this->dispatcher->queue(
            $type_map[ $to ],
            $phone,
            [
                'customer_name' => Helpers::customer_name( $order ),
                'order_id'      => (string) $order_id,
                'order_total'   => (string) $order->get_total(),
                'order_url'     => self::order_url( $order ),
                'user_id'       => (int) $order->get_user_id(),
                'mobile'        => $phone,
            ],
            'order:' . $order_id . ':status:' . $to
        );
    }

    public function on_payment_complete( $order_id ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order ) { return; }
        $this->notify_admin_new_order( $order );
        $phone = Helpers::order_phone( $order );
        if ( $phone === '' ) { return; }
        $this->dispatcher->queue(
            'payment_success',
            $phone,
            [
                'customer_name' => Helpers::customer_name( $order ),
                'order_id'      => (string) $order_id,
                'order_total'   => (string) $order->get_total(),
                'order_url'     => self::order_url( $order ),
                'user_id'       => (int) $order->get_user_id(),
                'mobile'        => $phone,
            ],
            'order:' . $order_id . ':payment_success'
        );
    }

    public function on_payment_failed( $order_id ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order ) { return; }
        $phone = Helpers::order_phone( $order );
        if ( $phone === '' ) { return; }
        $this->dispatcher->queue(
            'payment_failed',
            $phone,
            [
                'customer_name' => Helpers::customer_name( $order ),
                'order_id'      => (string) $order_id,
                'order_total'   => (string) $order->get_total(),
                'order_url'     => self::order_url( $order ),
                'user_id'       => (int) $order->get_user_id(),
                'mobile'        => $phone,
            ],
            'order:' . $order_id . ':payment_failed'
        );
    }

    /**
     * Notify the store admin of a new order. Deduped per order, so online
     * (payment_complete) and offline (processing/on-hold) paths never double-send.
     */
    private function notify_admin_new_order( $order ): void {
        if ( ! $order || ! is_object( $order ) ) {
            return;
        }
        $order_id = $order->get_id();
        $customer = Helpers::customer_name( $order );
        if ( $customer === '' ) {
            $customer = Helpers::order_phone( $order );
        }
        $message = sprintf(
            'سفارش جدید #%s به مبلغ %s تومان در %s ثبت شد. مشتری: %s',
            (string) $order_id,
            (string) $order->get_total(),
            (string) ( get_option( 'blogname' ) ?: '' ),
            $customer
        );
        $this->dispatcher->queue_admin( $message, 'order:' . $order_id . ':admin_new' );
    }

    private static function order_url( $order ): string {
        if ( ! is_object( $order ) ) return home_url( '/' );
        $url = method_exists( $order, 'get_view_order_url' ) ? (string) $order->get_view_order_url() : '';
        return $url !== '' ? $url : home_url( '/' );
    }

    public static function generate_or_reuse_coupon( string $prefix, string $phone ): string {
        $code = strtoupper( $prefix . '-' . substr( md5( $phone . '|' . wp_date( 'Y-m' ) ), 0, 6 ) );
        if ( ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
            return $code;
        }
        $existing = wc_get_coupon_id_by_code( $code );
        if ( $existing ) {
            return $code;
        }
        $coupon = new \WC_Coupon();
        $coupon->set_code( $code );
        $coupon->set_discount_type( 'percent' );
        $coupon->set_amount( 10 );
        $coupon->set_individual_use( true );
        $coupon->set_usage_limit( 1 );
        $coupon->set_date_expires( time() + 30 * DAY_IN_SECONDS );
        $coupon->save();
        return $code;
    }
}
