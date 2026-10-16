<?php
namespace Nabz\Events;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;
use Nabz\Support\CouponCodes;

/** One recovery discount per registered account, shared by every cart cycle. */
final class AbandonedCartCoupon {
    public const OWNER_META = '_nabz_abandoned_cart_customer';
    public const USED_META = '_nabz_abandoned_cart_discount_used';
    private const RECOVERY_SESSION = 'nabz_abandoned_cart_discount_owner';

    public function register(): void {
        add_filter( 'woocommerce_coupon_is_valid', [ $this, 'validate' ], 10, 2 );
        add_action( 'woocommerce_payment_complete', [ $this, 'remember_paid_order' ] );
        add_action( 'woocommerce_order_status_processing', [ $this, 'remember_paid_order' ] );
        add_action( 'woocommerce_order_status_completed', [ $this, 'remember_paid_order' ] );
        add_action( 'woocommerce_cart_loaded_from_session', [ $this, 'apply_recovery_discount' ], 30 );
    }

    /** Called under CartEvents' per-customer lock; never mint a second code. */
    public function for_customer( int $user_id ): string {
        $percent = max( 0, min( 100, (float) Options::get( 'abandoned_cart_discount_percent', 0 ) ) );
        $user = $user_id > 0 ? get_user_by( 'id', $user_id ) : false;
        if ( ! $user || $percent <= 0 || get_user_meta( $user_id, self::USED_META, true ) ) {
            return '';
        }
        $legacy_code = 'nbz-cart-' . substr( hash_hmac( 'sha256', (string) $user_id, wp_salt( 'nonce' ) ), 0, 20 );
        $coupon_id = (int) get_user_meta( $user_id, '_nabz_abandoned_cart_coupon_id', true );
        $coupon_id = $coupon_id ?: (int) wc_get_coupon_id_by_code( $legacy_code );
        if ( $coupon_id <= 0 ) {
            $code = CouponCodes::get_or_create( 'cart:' . $user_id, $legacy_code, static function ( \WC_Coupon $coupon ) use ( $percent, $user_id ): void {
                $coupon->set_discount_type( 'percent' );
                $coupon->set_amount( $percent );
                $coupon->set_individual_use( true );
                $coupon->set_usage_limit( 1 );
                $coupon->set_usage_limit_per_user( 1 );
                // OTP accounts can have no email; validate() binds the account.
                $coupon->set_date_expires( time() + 7 * DAY_IN_SECONDS );
                $coupon->update_meta_data( self::OWNER_META, $user_id );
            } );
            $coupon_id = (int) wc_get_coupon_id_by_code( $code );
            update_user_meta( $user_id, '_nabz_abandoned_cart_coupon_id', $coupon_id );
        }
        $coupon = new \WC_Coupon( $coupon_id );
        if ( (int) $coupon->get_meta( self::OWNER_META ) !== $user_id || $coupon->get_usage_count() > 0 ) {
            return '';
        }
        // Apply the same checks after recovering a lost user-meta pointer.
        // Reuse must never renew an offer or create a fresh allowance.
        $expiry = $coupon->get_date_expires();
        return ! $expiry || $expiry->getTimestamp() >= time() ? strtoupper( $coupon->get_code() ) : '';
    }

    /** Signed recovery links carry the already issued offer through guest login. */
    public function prepare_recovery( int $user_id ): void {
        if ( ! WC()->session || $user_id <= 0 ) {
            return;
        }
        WC()->session->set( self::RECOVERY_SESSION, $user_id );
        $this->apply_recovery_discount();
    }

    public function apply_recovery_discount(): void {
        if ( ! WC()->session || ! WC()->cart ) {
            return;
        }
        $owner = (int) WC()->session->get( self::RECOVERY_SESSION, 0 );
        if ( $owner <= 0 || get_current_user_id() !== $owner ) {
            return;
        }
        $coupon_id = (int) get_user_meta( $owner, '_nabz_abandoned_cart_coupon_id', true );
        $coupon = new \WC_Coupon( $coupon_id );
        $expiry = $coupon->get_date_expires();
        // Never mint an offer on a visit. Only the reminder sweep may issue it.
        if ( $coupon->get_id() > 0 && $coupon->get_usage_count() === 0
            && ( ! $expiry || $expiry->getTimestamp() >= time() )
            && (int) $coupon->get_meta( self::OWNER_META ) === $owner && $this->validate( true, $coupon ) ) {
            if ( ! WC()->cart->has_discount( $coupon->get_code() ) ) {
                WC()->cart->apply_coupon( $coupon->get_code() );
            }
        }
        WC()->session->__unset( self::RECOVERY_SESSION );
    }

    public function validate( $valid, $coupon ): bool {
        $owner = (int) $coupon->get_meta( self::OWNER_META );
        if ( $owner <= 0 ) {
            return (bool) $valid;
        }
        return (bool) $valid && get_current_user_id() === $owner
            && ! get_user_meta( $owner, self::USED_META, true );
    }

    public function remember_paid_order( $order_id ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! $order->is_paid() ) {
            return;
        }
        $user_id = (int) $order->get_customer_id();
        foreach ( $order->get_coupon_codes() as $code ) {
            $coupon = new \WC_Coupon( $code );
            if ( $user_id > 0 && (int) $coupon->get_meta( self::OWNER_META ) === $user_id ) {
                update_user_meta( $user_id, self::USED_META, (int) $order->get_id() );
            }
        }
    }
}
