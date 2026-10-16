<?php
namespace Nabz\Support;

defined( 'ABSPATH' ) || exit;

/** Short customer-facing coupons with stable offer identities and legacy reuse. */
final class CouponCodes {
    private const IDENTITY_META = '_nabz_coupon_identity';
    private const LETTERS = 'ABCDEFGHJKMNPQRSTUVWXYZ';
    private const DIGITS = '23456789';

    public static function get_or_create( string $offer_identity, string $legacy_code, callable $configure ): string {
        if ( ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
            return '';
        }
        global $wpdb;
        // Serialize all Nabz issuers so two identities cannot claim the same
        // short code between the availability check and WooCommerce's save.
        $lock = 'nabz_coupon_' . sha1( $wpdb->prefix );
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) !== '1' ) {
            throw new \RuntimeException( 'Could not acquire the Nabz coupon issuance lock.' );
        }
        try {
            $id = (int) wc_get_coupon_id_by_code( $legacy_code );
            if ( $id > 0 ) {
                return strtoupper( ( new \WC_Coupon( $id ) )->get_code() );
            }
            $identity = hash( 'sha256', $offer_identity );
            $ids = get_posts( [
                'post_type' => 'shop_coupon', 'post_status' => 'any',
                'posts_per_page' => 1, 'fields' => 'ids',
                'meta_key' => self::IDENTITY_META, 'meta_value' => $identity,
            ] );
            if ( $ids ) {
                // Never refresh the amount, expiry or usage allowance on reuse.
                return strtoupper( ( new \WC_Coupon( (int) $ids[0] ) )->get_code() );
            }
            foreach ( [ 5, 7 ] as $length ) {
                for ( $attempt = 0; $attempt < 20; ++$attempt ) {
                    $code = self::candidate( $identity, $length, $attempt );
                    if ( wc_get_coupon_id_by_code( $code ) ) {
                        continue;
                    }
                    $coupon = new \WC_Coupon();
                    $coupon->set_code( $code );
                    $configure( $coupon );
                    $coupon->update_meta_data( self::IDENTITY_META, $identity );
                    if ( ! $coupon->save() ) {
                        throw new \RuntimeException( 'Could not save the Nabz coupon.' );
                    }
                    return strtoupper( $coupon->get_code() );
                }
            }
            throw new \RuntimeException( 'Could not allocate a unique short Nabz coupon.' );
        } finally {
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
        }
    }

    private static function candidate( string $identity, int $length, int $attempt ): string {
        $bytes = hash_hmac( 'sha256', $identity . '|' . $length . '|' . $attempt, wp_salt( 'nonce' ), true );
        $alphabet = self::LETTERS . self::DIGITS;
        $code = '';
        for ( $i = 0; $i < $length; ++$i ) {
            $code .= $alphabet[ ord( $bytes[ $i ] ) % strlen( $alphabet ) ];
        }
        if ( ! preg_match( '/[A-Z]/', $code ) ) {
            $code[0] = self::LETTERS[ ord( $bytes[8] ) % strlen( self::LETTERS ) ];
        }
        if ( ! preg_match( '/[2-9]/', $code ) ) {
            $code[ $length - 1 ] = self::DIGITS[ ord( $bytes[9] ) % strlen( self::DIGITS ) ];
        }
        return $code;
    }
}
