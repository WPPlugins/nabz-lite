<?php
namespace Nabz\Orders;

defined( 'ABSPATH' ) || exit;

use Nabz\Container;
use Nabz\Events\Helpers;
use Nabz\Jobs\Dispatcher;
use Nabz\Jobs\Schema;
use Nabz\Settings\Options;
use Nabz\Support\Dates;

/** Merchant-supplied estimate; no postal-provider lookup or invented fallback. */
final class DeliveryEstimate {
    public const DATE_META = '_nabz_delivery_eta_date';
    public const SHIPPED_META = '_nabz_delivery_shipped_at';
    private Dispatcher $dispatcher;

    public function __construct( Container $container ) {
        $this->dispatcher = $container->get( Dispatcher::class );
    }

    public function register(): void {
        add_action( 'nabz_order_shipped', [ $this, 'queue' ] );
        add_action( 'woocommerce_update_order', [ $this, 'on_order_updated' ], 90, 2 );
        add_action( 'update_order_status_after_adding_tracking', [ $this, 'on_ast_tracking_added' ], 90, 2 );
        add_action( 'pws_save_order_post_barcode', [ $this, 'on_pws_barcode_added' ], 90, 2 );
    }

    public static function sanitize_date( string $date ): string {
        $parts = explode( '-', trim( $date ) );
        return preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $date ) ) && count( $parts ) === 3
            && checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ? trim( $date ) : '';
    }

    public function on_order_updated( $order_id, $order = null ): void {
        $order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
        if ( $order && ( $order->has_status( 'shipped' ) || $order->get_meta( self::SHIPPED_META ) || TrackingDetails::resolve( $order )['tracking_code'] !== '' ) ) {
            $this->queue( $order );
        }
    }

    public function on_ast_tracking_added( $status_shipped, $order ): void {
        $this->on_order_updated( $order );
    }

    public function on_pws_barcode_added( $order, $barcode = '' ): void {
        $this->on_order_updated( $order );
    }

    public function date( $order ): string {
        $explicit = self::sanitize_date( (string) $order->get_meta( self::DATE_META ) );
        if ( $explicit !== '' ) {
            return $explicit;
        }
        $days = max( 0, min( 365, (int) Options::get( 'delivery_eta_days', 0 ) ) );
        $shipped = (int) $order->get_meta( self::SHIPPED_META );
        return $days > 0 && $shipped > 0
            ? wp_date( 'Y-m-d', $shipped + $days * DAY_IN_SECONDS, wp_timezone() ) : '';
    }

    public function queue( $order ): ?int {
        $order = $order instanceof \WC_Order ? $order : wc_get_order( $order );
        if ( ! $order ) {
            return null;
        }
        if ( $order->has_status( [ 'cancelled', 'failed', 'refunded', 'pending' ] ) ) {
            $this->discard_unattempted( $order );
            return null;
        }
        if ( ! $order->get_meta( self::SHIPPED_META ) ) {
            $order->update_meta_data( self::SHIPPED_META, time() );
            $order->save_meta_data();
        }
        $date = $this->date( $order );
        if ( $date === '' || $date < current_time( 'Y-m-d' ) ) {
            $this->discard_unattempted( $order );
            return null;
        }
        return $this->dispatcher->queue( 'delivery_eta', Helpers::order_phone( $order ), [
            'customer_name' => Helpers::customer_name( $order ),
            'order_id' => (string) $order->get_id(),
            'order_eta' => 'حدود ' . Dates::jalali_local( $date . ' 12:00:00', false ),
            'order_url' => $order->get_view_order_url(),
            'user_id' => (int) $order->get_customer_id(),
        ], 'order:' . $order->get_id() . ':delivery_eta', 0, true, true );
    }

    /** Withdraw an obsolete promise only while delivery has never been attempted. */
    private function discard_unattempted( $order ): void {
        global $wpdb;
        $signature = Dispatcher::event_signature( 'delivery_eta', 'order:' . $order->get_id() . ':delivery_eta', '', true );
        foreach ( [ 'sms_send', 'messenger_send' ] as $type ) {
            $wpdb->delete( Schema::jobs_table(), [
                'event_signature' => $signature,
                'job_type' => $type,
                'status' => 'queued',
                'attempts' => 0,
                'lock_key' => null,
                'first_attempted_at' => null,
            ] );
        }
    }
}
