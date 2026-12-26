<?php
namespace Nabz\Orders;

defined( 'ABSPATH' ) || exit;

use Nabz\Container;
use Nabz\Events\Helpers;
use Nabz\Jobs\Dispatcher;
use Nabz\Jobs\JobManager;
use Nabz\Settings\MessageEvents;
use Nabz\Settings\Options;

/** Owns the one-shot shipment SMS lifecycle for a WooCommerce order. */
class ShipmentNotification {
    public const TRACKING_CODE_META = '_nabz_tracking_code';
    public const JOB_ID_META        = '_nabz_shipping_sms_job_id';
    public const VARIANT_META       = '_nabz_shipping_sms_variant';
    public const QUEUED_AT_META     = '_nabz_shipping_sms_queued_at';
    public const SOURCE_META        = '_nabz_shipping_sms_source';

    private Dispatcher $dispatcher;
    private JobManager $jobs;

    public function __construct( Container $c ) {
        $this->dispatcher = $c->get( Dispatcher::class );
        $this->jobs       = $c->get( JobManager::class );
    }

    /** Observe tracking records saved by WooCommerce and common shipping plugins. */
    public function register(): void {
        add_action( 'woocommerce_update_order', [ $this, 'on_order_updated' ], 80, 2 );
        add_action( 'update_order_status_after_adding_tracking', [ $this, 'on_ast_tracking_added' ], 80, 2 );
        add_action( 'pws_save_order_post_barcode', [ $this, 'on_pws_barcode_added' ], 80, 2 );
    }

    public static function sanitize_tracking_code( $raw ): string {
        return TrackingDetails::sanitize_code( $raw );
    }

    public function tracking_code( $order ): string {
        return TrackingDetails::resolve( $order )['tracking_code'];
    }

    /** @return array{tracking_code:string,shipping_method:string,tracking_url:string,source:string} */
    public function tracking_details( $order ): array {
        return TrackingDetails::resolve( $order );
    }

    public function on_order_updated( $order_id, $order = null ): void {
        $order = $this->resolve_order( $order ?: $order_id );
        $this->queue_external_tracking( $order );
    }

    public function on_ast_tracking_added( $status_shipped, $order ): void {
        $this->queue_external_tracking( $this->resolve_order( $order ) );
    }

    public function on_pws_barcode_added( $order, $barcode = '' ): void {
        $this->queue_external_tracking( $this->resolve_order( $order ) );
    }

    /**
     * Queue the notification once, or update an untouched queued job in place.
     *
     * @return int|null Local job id, including an existing one-shot job.
     */
    public function queue( $order, string $source = 'status' ): ?int {
        if ( ! $this->is_order( $order ) ) {
            return null;
        }
        $order_id = (int) $order->get_id();
        $existing = $this->job( $order );
        $customer_enabled = $this->enabled();
        $independent_admin = MessageEvents::managed( 'order_shipped' );
        $admin_enabled = $independent_admin && MessageEvents::admin_enabled( 'order_shipped' );
        if ( ! $customer_enabled && ! $admin_enabled ) {
            return $existing ? (int) $existing['id'] : null;
        }
        $phone    = Helpers::order_phone( $order );
        $details = $this->tracking_details( $order );
        $vars    = $this->parameters( $order, $phone, $details );
        if ( $admin_enabled ) {
            $this->dispatcher->queue_type_admin( 'order_shipped', $vars, self::event_key( $order_id ) );
        }
        if ( ! $customer_enabled || $phone === '' ) {
            return $existing ? (int) $existing['id'] : null;
        }
        if ( $existing ) {
            $updated = false;
            if (
                (string) ( $existing['status'] ?? '' ) === 'queued'
                && (int) ( $existing['attempts'] ?? 0 ) === 0
                && empty( $existing['first_attempted_at'] )
                && empty( $existing['lock_key'] )
            ) {
                $updated = $this->dispatcher->refresh_pending_job(
                    (int) $existing['id'],
                    'order_shipped',
                    $phone,
                    $vars
                );
                if ( $updated ) {
                    $existing = $this->jobs->find( (int) $existing['id'] ) ?: $existing;
                }
            }
            $this->remember_job( $order, $existing, $updated ? $source : '' );
            return (int) $existing['id'];
        }

        // Keep the legacy event key so pre-feature shipment jobs are adopted
        // instead of creating a second notification during an upgrade.
        $job_id = $this->dispatcher->queue(
            'order_shipped',
            $phone,
            $vars,
            self::event_key( $order_id ),
            0,
            true,
            true,
            null,
            ! $independent_admin
        );
        if ( ! $job_id ) {
            return null;
        }
        $job = $this->jobs->find( $job_id );
        if ( $job ) {
            $this->remember_job( $order, $job, $source );
        }
        return $job_id;
    }

    public function retry_failed( $order ): bool {
        if ( ! $this->enabled() ) {
            return false;
        }
        $job = $this->job( $order );
        if ( ! $job || (string) ( $job['status'] ?? '' ) !== 'dead' ) {
            return false;
        }
        $retried = $this->jobs->retry_dead( (int) $job['id'] );
        if ( $retried && $this->is_order( $order ) ) {
            $order->update_meta_data( self::SOURCE_META, 'retry' );
            $order->save_meta_data();
        }
        return $retried;
    }

    public function enabled(): bool {
        $active = Options::active_message_types();
        return Options::delivery_connected()
            && MessageEvents::customer_delivery_enabled( 'order_shipped' )
            && ( empty( $active ) || in_array( 'order_shipped', $active, true ) );
    }

    /** Locate the referenced job, with a signature fallback for older orders. */
    public function job( $order ): ?array {
        if ( ! $this->is_order( $order ) ) {
            return null;
        }
        $job_id = (int) $order->get_meta( self::JOB_ID_META, true );
        if ( $job_id > 0 ) {
            $job = $this->jobs->find( $job_id );
            if ( $job && $this->is_shipping_job( $job, (int) $order->get_id() ) ) {
                return $job;
            }
        }
        $stable_signature = Dispatcher::event_signature(
            'order_shipped',
            self::event_key( (int) $order->get_id() ),
            '',
            true
        );
        $job = $this->jobs->find_by_signature( 'sms_send', $stable_signature );
        if ( $job && $this->is_shipping_job( $job, (int) $order->get_id() ) ) {
            return $job;
        }

        $phone = Helpers::order_phone( $order );
        if ( $phone !== '' ) {
            $legacy_signature = Dispatcher::event_signature(
                'order_shipped',
                self::event_key( (int) $order->get_id() ),
                $phone
            );
            $job = $this->jobs->find_by_signature( 'sms_send', $legacy_signature );
            if ( $job && $this->is_shipping_job( $job, (int) $order->get_id() ) ) {
                return $job;
            }
        }
        $job = $this->jobs->find_sms_by_order( 'order_shipped', (int) $order->get_id() );
        return $job && $this->is_shipping_job( $job, (int) $order->get_id() ) ? $job : null;
    }

    public static function event_key( int $order_id ): string {
        return 'order:' . $order_id . ':status:shipped';
    }

    public static function variant_from_job( ?array $job ): string {
        return self::tracking_code_from_job( $job ) !== '' ? 'tracking' : ( $job ? 'standard' : '' );
    }

    public static function tracking_code_from_job( ?array $job ): string {
        if ( ! $job ) {
            return '';
        }
        $payload    = json_decode( (string) ( $job['payload'] ?? '' ), true );
        $parameters = is_array( $payload ) && is_array( $payload['parameters'] ?? null )
            ? $payload['parameters']
            : [];
        return self::sanitize_tracking_code( $parameters['tracking_code'] ?? '' );
    }

    /** @param array{tracking_code:string,shipping_method:string,tracking_url:string,source:string} $details */
    private function parameters( $order, string $phone, array $details ): array {
        $parameters = [
            'customer_name' => Helpers::customer_name( $order ),
            'order_id'      => (string) $order->get_id(),
            'order_total'   => (string) $order->get_total(),
            'order_url'     => self::order_url( $order ),
            'user_id'       => (int) $order->get_user_id(),
            'mobile'        => $phone,
        ];
        if ( $details['tracking_code'] !== '' ) {
            $parameters['shipping_method'] = $details['shipping_method'];
            $parameters['tracking_code'] = $details['tracking_code'];
            $parameters['tracking_url'] = $details['tracking_url'];
            $parameters['tracking_source'] = $details['source'];
        }
        return $parameters;
    }

    private function queue_external_tracking( $order ): void {
        if ( ! $this->is_order( $order ) || ! Options::get( 'order_tracking_auto_send', true ) ) {
            return;
        }
        if ( $this->tracking_code( $order ) === '' ) {
            return;
        }
        $this->queue( $order, 'tracking' );
    }

    private function remember_job( $order, array $job, string $source ): void {
        if ( ! $this->is_order( $order ) || empty( $job['id'] ) ) {
            return;
        }
        $order->update_meta_data( self::JOB_ID_META, (int) $job['id'] );
        $order->update_meta_data( self::VARIANT_META, self::variant_from_job( $job ) );
        if ( trim( (string) $order->get_meta( self::QUEUED_AT_META, true ) ) === '' ) {
            $order->update_meta_data(
                self::QUEUED_AT_META,
                (string) ( $job['created_at'] ?? current_time( 'mysql', true ) )
            );
        }
        if ( $source !== '' ) {
            $allowed = [ 'status', 'tracking', 'manual', 'retry' ];
            $order->update_meta_data(
                self::SOURCE_META,
                in_array( $source, $allowed, true ) ? $source : 'manual'
            );
        }
        $order->save_meta_data();
    }

    private function is_shipping_job( array $job, int $order_id ): bool {
        if ( (string) ( $job['job_type'] ?? '' ) !== 'sms_send' ) {
            return false;
        }
        $payload = json_decode( (string) ( $job['payload'] ?? '' ), true );
        $parameters = is_array( $payload ) && is_array( $payload['parameters'] ?? null )
            ? $payload['parameters']
            : [];
        return is_array( $payload )
            && (string) ( $payload['message_type'] ?? '' ) === 'order_shipped'
            && (int) ( $parameters['order_id'] ?? 0 ) === $order_id;
    }

    private function is_order( $order ): bool {
        return is_object( $order )
            && method_exists( $order, 'get_id' )
            && method_exists( $order, 'get_meta' )
            && method_exists( $order, 'update_meta_data' );
    }

    private function resolve_order( $value ) {
        if ( $this->is_order( $value ) ) {
            return $value;
        }
        $order_id = is_object( $value ) && isset( $value->ID ) ? (int) $value->ID : (int) $value;
        return $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
    }

    private static function order_url( $order ): string {
        $url = method_exists( $order, 'get_view_order_url' )
            ? (string) $order->get_view_order_url()
            : '';
        return $url !== '' ? $url : home_url( '/' );
    }
}
