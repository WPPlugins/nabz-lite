<?php
namespace Nabz\Events;

defined( 'ABSPATH' ) || exit;

use Nabz\Cashback\Service;
use Nabz\Container;
use Nabz\Events\Helpers;
use Nabz\Jobs\Dispatcher;
use Nabz\Settings\Options;
use Nabz\Support\Dates;
use Nabz\Support\Logger;

/**
 * SMS notifications for the Lite cashback wallet.
 *
 * The free plugin owns every balance change. This listener only consumes the
 * post-commit domain actions and queues provider-agnostic parameters; message
 * bodies and SignalAds pattern identifiers remain on the Nabz backend.
 */
final class CashbackNotifications {
    private Dispatcher $dispatcher;
    private Service $cashback;

    public function __construct( Container $container ) {
        $this->dispatcher = $container->get( Dispatcher::class );
        $this->cashback   = $container->get( Service::class );
    }

    public function register(): void {
        add_action( 'nabz_cashback_earned', [ $this, 'earned' ], 10, 6 );
        add_action( 'nabz_cashback_redeemed', [ $this, 'redeemed' ], 10, 5 );
        add_action( 'nabz_cashback_expiring', [ $this, 'expiring' ], 10, 4 );
    }

    /**
     * Queue the post-purchase credit notification.
     *
     * The array form is accepted as a forward-compatible bridge for ledger
     * implementations that publish a single structured payload. The positional
     * form remains the public contract used by the free Cashback service.
     *
     * @param int|array<string,mixed> $user_id
     * @param int|float|string        $amount_irr
     * @param int|float|string        $balance_irr
     * @param int|float|string        $generation
     */
    public function earned( $user_id, $amount_irr = 0, $balance_irr = 0, $expires_at = '', $order_id = 0, $generation = 0 ): void {
        $fallback = [
            'amount_irr'  => $amount_irr,
            'balance_irr' => $balance_irr,
            'expires_at'  => $expires_at,
            'order_id'    => $order_id,
        ];
        if ( func_num_args() >= 6 ) {
            $fallback['generation'] = $generation;
        }
        $payload = $this->event_payload( $user_id, $fallback );
        $user_id = (int) ( $payload['user_id'] ?? 0 );
        $order_id = (int) ( $payload['order_id'] ?? 0 );
        $generation = $this->order_generation( $order_id, $payload, '_nabz_cashback_earn_generation' );
        $amount_irr = $this->positive_rials( $payload['amount_irr'] ?? 0 );
        if ( $user_id <= 0 || $order_id <= 0 || $amount_irr <= 0 ) {
            return;
        }

        $parameters = $this->common_parameters( $user_id, (int) ( $payload['balance_irr'] ?? 0 ) );
        if ( $parameters === null ) {
            return;
        }
        $parameters['cashback_percent'] = $this->cashback_percent( $order_id, $payload );
        $parameters['cashback_amount']  = $this->toman( $amount_irr );
        $parameters['expires_at']       = $this->expiry_label( (string) ( $payload['expires_at'] ?? '' ) );
        $parameters['order_id']         = (string) $order_id;

        $this->queue_safely(
            'cashback_earned',
            (string) $parameters['mobile'],
            $parameters,
            'order:' . $order_id . ':g' . $generation . ':cashback_earned'
        );
    }

    /**
     * Queue the wallet-redemption confirmation.
     *
     * @param int|array<string,mixed> $user_id
     * @param int|float|string        $amount_irr
     * @param int|float|string        $balance_irr
     * @param int|float|string        $generation
     */
    public function redeemed( $user_id, $amount_irr = 0, $balance_irr = 0, $order_id = 0, $generation = 0 ): void {
        $fallback = [
            'amount_irr'  => $amount_irr,
            'balance_irr' => $balance_irr,
            'order_id'    => $order_id,
        ];
        if ( func_num_args() >= 5 ) {
            $fallback['generation'] = $generation;
        }
        $payload = $this->event_payload( $user_id, $fallback );
        $user_id = (int) ( $payload['user_id'] ?? 0 );
        $order_id = (int) ( $payload['order_id'] ?? 0 );
        $generation = $this->order_generation( $order_id, $payload, '_nabz_cashback_spend_generation' );
        $amount_irr = $this->positive_rials( $payload['amount_irr'] ?? 0 );
        if ( $user_id <= 0 || $order_id <= 0 || $amount_irr <= 0 ) {
            return;
        }

        $parameters = $this->common_parameters( $user_id, (int) ( $payload['balance_irr'] ?? 0 ) );
        if ( $parameters === null ) {
            return;
        }
        $parameters['cashback_amount'] = $this->toman( $amount_irr );
        $parameters['order_id']        = (string) $order_id;

        $this->queue_safely(
            'cashback_redeemed',
            (string) $parameters['mobile'],
            $parameters,
            'order:' . $order_id . ':g' . $generation . ':cashback_redeemed'
        );
    }

    /**
     * Queue one reminder for a credit tranche approaching expiry.
     *
     * @param int|array<string,mixed> $user_id
     * @param int|float|string        $amount_irr
     */
    public function expiring( $user_id, $amount_irr = 0, $expires_at = '', $context = [] ): void {
        $payload = $this->event_payload( $user_id, array_merge( [
            'amount_irr' => $amount_irr,
            'expires_at' => $expires_at,
        ], is_array( $context ) ? $context : [] ) );
        $user_id = (int) ( $payload['user_id'] ?? 0 );
        $amount_irr = $this->positive_rials( $payload['amount_irr'] ?? 0 );
        $expires_at = trim( (string) ( $payload['expires_at'] ?? '' ) );
        if ( $user_id <= 0 || $amount_irr <= 0 || $expires_at === '' ) {
            return;
        }

        $balance_irr = isset( $payload['balance_irr'] ) ? (int) $payload['balance_irr'] : $amount_irr;
        $parameters = $this->common_parameters( $user_id, $balance_irr );
        if ( $parameters === null ) {
            return;
        }
        $parameters['cashback_amount'] = $this->toman( $amount_irr );
        $parameters['expires_at']      = $this->expiry_label( $expires_at );

        $window    = sanitize_key( (string) ( $payload['window'] ?? 'default' ) );
        $grant_ids = array_values( array_unique( array_filter(
            array_map( 'intval', (array) ( $payload['grant_ids'] ?? [] ) ),
            static fn ( int $grant_id ): bool => $grant_id > 0
        ) ) );
        sort( $grant_ids, SORT_NUMERIC );
        $identity = $grant_ids
            ? 'grants:' . implode( ',', $grant_ids )
            : 'amount:' . $amount_irr;
        $event_key = 'cashback-expiring:' . $user_id . ':' . sha1(
            $expires_at . '|' . $identity . '|' . ( $window !== '' ? $window : 'default' )
        );

        $queued = $this->queue_safely(
            'cashback_expiring',
            (string) $parameters['mobile'],
            $parameters,
            $event_key,
            true
        );
        if ( ! $queued ) {
            return;
        }
        if ( ! $grant_ids ) {
            return;
        }

        try {
            $marked = $this->cashback->mark_expiry_notices( $grant_ids );
        } catch ( \Throwable $error ) {
            $marked = false;
        }
        if ( ! $marked ) {
            // The durable queue row is authoritative. Its stable signature and
            // refresh mode return that same row on retry, after which the whole
            // grant group can be claimed atomically without a second SMS.
            Logger::warn( 'cashback_sms', 'یادآور کش‌بک صف شد اما وضعیت اعلان اعتبار ثبت نشد.', [
                'event_key' => $event_key,
                'grant_ids' => $grant_ids,
                'user_id'   => $user_id,
                'error'     => isset( $error ) ? $error->getMessage() : 'atomic_claim_failed',
            ] );
        }
    }

    /**
     * Normalize a positional event or a single structured event payload.
     *
     * @param int|array<string,mixed> $user_or_payload
     * @param array<string,mixed>     $fallback
     * @return array<string,mixed>
     */
    private function event_payload( $user_or_payload, array $fallback ): array {
        if ( is_array( $user_or_payload ) ) {
            return $user_or_payload;
        }
        $fallback['user_id'] = (int) $user_or_payload;
        return $fallback;
    }

    /**
     * Values shared by all three backend patterns.
     *
     * @return array<string,string>|null
     */
    private function common_parameters( int $user_id, int $balance_irr ): ?array {
        $phone = Helpers::user_phone( $user_id );
        if ( $phone === '' ) {
            return null;
        }

        return [
            'customer_name'     => $this->customer_name( $user_id ),
            'cashback_balance'  => $this->toman( max( 0, $balance_irr ) ),
            'wallet_url'        => $this->wallet_url( $user_id ),
            'shop_url'          => function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'shop' ) : home_url( '/' ),
            // These two fields are operational context consumed by analytics
            // and privacy tooling; server patterns do not have to render them.
            'user_id'           => (string) $user_id,
            'mobile'            => $phone,
        ];
    }

    /** @param mixed $value */
    private function positive_rials( $value ): int {
        return max( 0, (int) round( (float) $value ) );
    }

    /** @param array<string,mixed> $payload */
    private function order_generation( int $order_id, array $payload, string $meta_key ): int {
        if ( array_key_exists( 'generation', $payload ) ) {
            return max( 0, (int) $payload['generation'] );
        }
        if ( $order_id > 0 && function_exists( 'wc_get_order' ) ) {
            $order = wc_get_order( $order_id );
            if ( $order && is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
                return max( 0, (int) $order->get_meta( $meta_key, true ) );
            }
        }
        return 0;
    }

    /** SignalAds cashback copy is denominated in toman. */
    private function toman( int $amount_irr ): string {
        return (string) max( 0, (int) round( $amount_irr / 10 ) );
    }

    /** @param array<string,mixed> $payload */
    private function cashback_percent( int $order_id, array $payload ): string {
        $percent = isset( $payload['cashback_percent'] ) ? (float) $payload['cashback_percent'] : 0.0;
        if ( $percent <= 0 && function_exists( 'wc_get_order' ) ) {
            $order = wc_get_order( $order_id );
            if ( $order && is_object( $order ) && method_exists( $order, 'get_meta' ) ) {
                foreach ( [ '_nabz_cashback_percent' ] as $key ) {
                    $stored = (float) $order->get_meta( $key, true );
                    if ( $stored > 0 ) {
                        $percent = $stored;
                        break;
                    }
                }
            }
        }
        if ( $percent <= 0 ) {
            $percent = (float) Options::get( 'cashback_percent', 0 );
        }
        $percent = max( 0.0, min( 100.0, $percent ) );
        return rtrim( rtrim( number_format( $percent, 2, '.', '' ), '0' ), '.' );
    }

    private function expiry_label( string $expires_at ): string {
        $expires_at = trim( $expires_at );
        if ( $expires_at === '' ) {
            return '';
        }
        $label = Dates::jalali( $expires_at, false );
        return $label !== '' ? $label : $expires_at;
    }

    private function customer_name( int $user_id ): string {
        $first = trim( (string) get_user_meta( $user_id, 'first_name', true ) );
        $last  = trim( (string) get_user_meta( $user_id, 'last_name', true ) );
        $name  = trim( $first . ' ' . $last );
        if ( $name !== '' ) {
            return $name;
        }
        $user = get_userdata( $user_id );
        if ( $user && isset( $user->display_name ) ) {
            $name = trim( wp_strip_all_tags( (string) $user->display_name ) );
        }
        return $name !== '' ? $name : 'مشتری';
    }

    private function wallet_url( int $user_id ): string {
        $url = function_exists( 'wc_get_account_endpoint_url' )
            ? (string) wc_get_account_endpoint_url( 'cashback' )
            : home_url( '/my-account/' );
        return (string) apply_filters( 'nabz_cashback_wallet_url', $url, $user_id );
    }

    /** @param array<string,string> $parameters */
    private function queue_safely( string $message_type, string $phone, array $parameters, string $event_key, bool $refresh_pending = false ): bool {
        try {
            // stable_event=true makes the order/grant identity authoritative;
            // correcting a customer's phone later cannot mint a second SMS.
            $job_id = $this->dispatcher->queue( $message_type, $phone, $parameters, $event_key, 0, $refresh_pending, true );
            return (int) $job_id > 0;
        } catch ( \Throwable $error ) {
            // Cashback has already committed when its domain event is emitted.
            // A notification failure must never roll the purchase back.
            Logger::warn( 'cashback_sms', 'پیامک کش‌بک به صف اضافه نشد.', [
                'message_type' => $message_type,
                'event_key'    => $event_key,
                'user_id'      => (int) ( $parameters['user_id'] ?? 0 ),
                'error'        => $error->getMessage(),
            ] );
            return false;
        }
    }
}
