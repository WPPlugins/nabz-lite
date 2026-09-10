<?php
namespace Nabz\Security;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;

/**
 * Per-install Ed25519 identity used to bind and authenticate this WordPress
 * installation. The license key is only used during the initial bind.
 */
class InstallationIdentity {
    /** @return array{installation_id:string,public_key:string,private_key:string}|\WP_Error */
    public static function ensure() {
        $id      = trim( (string) Options::get( 'installation_id', '' ) );
        $public  = trim( (string) Options::get( 'installation_public_key', '' ) );
        $private = trim( (string) Options::get( 'installation_private_key', '' ) );

        if ( $id !== '' && $public !== '' && $private !== '' ) {
            return [
                'installation_id' => $id,
                'public_key'      => $public,
                'private_key'     => $private,
            ];
        }

        if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
            return new \WP_Error(
                'nabz_sodium_missing',
                'برای فعال‌سازی امن نبض، افزونهٔ Sodium در PHP باید فعال باشد.'
            );
        }

        try {
            $pair       = sodium_crypto_sign_keypair();
            $public_raw = sodium_crypto_sign_publickey( $pair );
            $secret_raw = sodium_crypto_sign_secretkey( $pair );
            $identity   = [
                'installation_id' => wp_generate_uuid4(),
                'public_key'      => self::base64url_encode( $public_raw ),
                'private_key'     => self::base64url_encode( $secret_raw ),
            ];
        } catch ( \Throwable $e ) {
            return new \WP_Error( 'nabz_identity_failed', 'ساخت هویت امن نصب نبض ناموفق بود.' );
        }

        Options::update( [
            'installation_id'          => $identity['installation_id'],
            'installation_public_key'  => $identity['public_key'],
            'installation_private_key' => $identity['private_key'],
        ] );
        return $identity;
    }

    /** @return array<string,string>|\WP_Error */
    public static function signed_headers( string $method, string $path, string $body ) {
        $identity = self::ensure();
        if ( is_wp_error( $identity ) ) {
            return $identity;
        }
        if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
            return new \WP_Error( 'nabz_sodium_missing', 'امضای امن درخواست در این نسخهٔ PHP در دسترس نیست.' );
        }

        $private = self::base64url_decode( $identity['private_key'] );
        if ( $private === false || strlen( $private ) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES ) {
            return new \WP_Error( 'nabz_identity_invalid', 'کلید امن نصب نامعتبر است؛ نصب را از پنل نبض تعویض کنید.' );
        }

        $timestamp = (string) time();
        try {
            $nonce = bin2hex( random_bytes( 16 ) );
        } catch ( \Throwable $e ) {
            return new \WP_Error( 'nabz_nonce_failed', 'ساخت شناسهٔ یکتای درخواست ناموفق بود.' );
        }
        $canonical = strtoupper( $method ) . "\n"
            . $path . "\n"
            . hash( 'sha256', $body ) . "\n"
            . $timestamp . "\n"
            . $nonce . "\n"
            . $identity['installation_id'];
        $signature = sodium_crypto_sign_detached( $canonical, $private );

        return [
            'X-Nabz-Installation' => $identity['installation_id'],
            'X-Nabz-Timestamp'    => $timestamp,
            'X-Nabz-Nonce'        => $nonce,
            'X-Nabz-Signature'    => self::base64url_encode( $signature ),
        ];
    }

    public static function clear_binding( bool $clear_identity = false ): void {
        $values = [
            'installation_token' => '',
            'license_hint'       => '',
        ];
        if ( $clear_identity ) {
            $values['installation_id']          = '';
            $values['installation_public_key']  = '';
            $values['installation_private_key'] = '';
        }
        Options::update( $values );
    }

    public static function base64url_encode( string $raw ): string {
        return rtrim( strtr( base64_encode( $raw ), '+/', '-_' ), '=' );
    }

    /** @return string|false */
    public static function base64url_decode( string $encoded ) {
        if ( $encoded === '' || preg_match( '/[^A-Za-z0-9_-]/', $encoded ) ) {
            return false;
        }
        $padding = strlen( $encoded ) % 4;
        if ( $padding ) {
            $encoded .= str_repeat( '=', 4 - $padding );
        }
        return base64_decode( strtr( $encoded, '-_', '+/' ), true );
    }
}
