<?php
namespace Nabz\Events;

defined( 'ABSPATH' ) || exit;

class Helpers {
    /** @return string[] User-meta keys accepted as a customer mobile identity. */
    public static function phone_meta_keys(): array {
        return [ 'billing_phone', 'digits_phone', 'digits_phone_no', 'digt_phone', 'phone', 'mobile' ];
    }

    public static function order_phone( $order ): string {
        if ( ! $order || ! is_object( $order ) ) {
            return '';
        }
        $phone = method_exists( $order, 'get_billing_phone' ) ? (string) $order->get_billing_phone() : '';
        return self::normalize_phone( $phone );
    }

    public static function user_phone( int $user_id ): string {
        // WooCommerce first, then the public user-meta keys used by Digits and
        // common profile plugins. This keeps campaigns compatible even when the
        // shop retains Digits as its only registration form.
        foreach ( self::phone_meta_keys() as $key ) {
            $phone = self::normalize_phone( (string) get_user_meta( $user_id, $key, true ) );
            if ( $phone !== '' ) {
                return $phone;
            }
        }
        return '';
    }

    /** Keep staff accounts out of customer campaigns and product broadcasts. */
    public static function is_customer_user( int $user_id ): bool {
        if ( $user_id <= 0 ) {
            return false;
        }
        return ! user_can( $user_id, 'edit_posts' )
            && ! user_can( $user_id, 'manage_woocommerce' )
            && ! user_can( $user_id, 'manage_options' );
    }

    public static function normalize_phone( string $phone ): string {
        $phone = strtr( $phone, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ] );
        $phone = (string) preg_replace( '/[^0-9]/', '', $phone );
        if ( strlen( $phone ) === 14 && strpos( $phone, '0098' ) === 0 ) {
            $phone = '0' . substr( $phone, 4 );
        } elseif ( strlen( $phone ) === 12 && strpos( $phone, '98' ) === 0 ) {
            $phone = '0' . substr( $phone, 2 );
        } elseif ( strlen( $phone ) === 10 && strpos( $phone, '9' ) === 0 ) {
            $phone = '0' . $phone;
        }
        return preg_match( '/^09\d{9}$/', $phone ) ? $phone : '';
    }

    public static function customer_name( $order ): string {
        if ( ! $order || ! is_object( $order ) ) {
            return '';
        }
        $first = method_exists( $order, 'get_billing_first_name' ) ? (string) $order->get_billing_first_name() : '';
        $last  = method_exists( $order, 'get_billing_last_name' )  ? (string) $order->get_billing_last_name()  : '';
        $name  = trim( $first . ' ' . $last );
        return $name !== '' ? $name : '';
    }
}
