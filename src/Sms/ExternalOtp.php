<?php
namespace Nabz\Sms;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;
use Nabz\Support\Logger;

/** Storefront OTP for customer-owned panels. Only a keyed hash of the code is persisted. */
final class ExternalOtp {
    public const SEND_EVENT = 'external_otp_delivery';
    private const TTL = 180;
    private const COOLDOWN = 60;

    public static function request( string $mobile, string $previous = '' ): array {
        if ( ! GatewaySettings::available() ) {
            return ExternalGateway::failure( 'اتصال پنل پیامکی شخصی فقط در نبض پریمیوم فعال است.', 403 );
        }
        $mobile = ExternalGateway::mobile( $mobile );
        if ( $mobile === '' ) { return ExternalGateway::failure( 'شمارهٔ موبایل معتبر نیست.' ); }
        return ExternalGateway::locked( 'otp|' . $mobile, static function () use ( $mobile ): array {
            $limit = 'nabz_otp_cooldown_' . hash( 'sha256', $mobile );
            $until = (int) get_transient( $limit );
            if ( $until > time() ) {
                return array_merge( ExternalGateway::failure( 'برای ارسال دوباره کمی صبر کنید.', 429 ), [ 'retry_after_seconds' => $until - time() ] );
            }
            if ( defined( 'NABZ_DEV' ) && NABZ_DEV ) {
                $test = defined( 'NABZ_DEV_TEST_NUMBER' ) ? NABZ_DEV_TEST_NUMBER : Options::get( 'dev_test_number', '' );
                if ( ExternalGateway::mobile( (string) $test ) !== $mobile ) {
                    return ExternalGateway::failure( 'در حالت توسعه فقط شمارهٔ تست مجاز است.', 403 );
                }
            }
            $id = bin2hex( random_bytes( 24 ) );
            $code = (string) random_int( 100000, 999999 );
            $challenge = [ 'mobile' => $mobile, 'hash' => self::code_hash( $id, $code ), 'expires' => time() + self::TTL,
                'attempts' => 0, 'provider' => GatewaySettings::provider(), 'sent' => false ];
            // Cooldown covers failed/uncertain provider responses too, preventing send storms.
            if ( ! set_transient( $limit, time() + self::COOLDOWN, self::COOLDOWN )
                || ! set_transient( self::key( $id ), $challenge, self::TTL ) ) {
                return ExternalGateway::failure( 'ثبت درخواست تأیید امکان‌پذیر نیست.', 503 );
            }
            $response = ExternalGateway::send( 'otp_login', $mobile, [ 'otp_code' => $code, 'site_name' => Options::site_display_name() ], 'otp|' . $id );
            $sent = ! empty( $response['ok'] );
            Logger::record( $sent ? 'info' : 'error', self::SEND_EVENT, 'نتیجهٔ ارسال کد تأیید از پنل پیامکی شخصی ثبت شد.', [
                'mobile'      => '•••• ' . substr( $mobile, -4 ),
                'send_status' => $sent ? 'sent' : ( (int) ( $response['status'] ?? 0 ) === 409 ? 'reconciliation' : 'failed' ),
            ] );
            if ( ! $sent ) { delete_transient( self::key( $id ) ); return $response; }
            $challenge['sent'] = true;
            if ( ! set_transient( self::key( $id ), $challenge, self::TTL ) ) {
                return ExternalGateway::failure( 'ثبت درخواست تأیید امکان‌پذیر نیست.', 503 );
            }
            return [ 'ok' => true, 'status' => 200, 'error' => '', 'body' => [ 'challenge_id' => $id,
                'sent' => true, 'expires_in_seconds' => self::TTL, 'retry_after_seconds' => self::COOLDOWN ] ];
        } );
    }

    public static function retry( string $id ): array {
        if ( ! GatewaySettings::available() ) {
            return ExternalGateway::failure( 'اتصال پنل پیامکی شخصی فقط در نبض پریمیوم فعال است.', 403 );
        }
        $challenge = preg_match( '/^[a-f0-9]{48}$/D', $id ) ? get_transient( self::key( $id ) ) : false;
        if ( ! is_array( $challenge ) ) { return ExternalGateway::failure( 'درخواست منقضی شده؛ دوباره کد بگیرید.', 400 ); }
        return self::request( $challenge['mobile'], $id );
    }

    public static function verify( string $id, string $code, string $mobile ): array {
        if ( ! GatewaySettings::available() ) {
            return ExternalGateway::failure( 'اتصال پنل پیامکی شخصی فقط در نبض پریمیوم فعال است.', 403 );
        }
        $mobile = ExternalGateway::mobile( $mobile );
        if ( $mobile === '' || ! preg_match( '/^[a-f0-9]{48}$/D', $id ) || ! preg_match( '/^[0-9]{6}$/D', $code ) ) {
            return ExternalGateway::failure( 'کد تأیید معتبر نیست.', 400 );
        }
        return ExternalGateway::locked( 'otp|' . $mobile, static function () use ( $id, $code, $mobile ): array {
            $key = self::key( $id );
            $challenge = get_transient( $key );
            if ( ! is_array( $challenge ) || empty( $challenge['sent'] ) || $challenge['expires'] <= time()
                || $challenge['mobile'] !== $mobile || $challenge['provider'] !== GatewaySettings::provider() || $challenge['attempts'] >= 5 ) {
                return ExternalGateway::failure( 'کد تأیید معتبر نیست یا منقضی شده است.', 400 );
            }
            $challenge['attempts']++;
            // Persist the attempt before comparison; fail closed if storage is unavailable.
            if ( ! set_transient( $key, $challenge, max( 1, $challenge['expires'] - time() ) ) ) {
                return ExternalGateway::failure( 'بررسی کد امکان‌پذیر نیست.', 503 );
            }
            if ( ! hash_equals( $challenge['hash'], self::code_hash( $id, $code ) ) ) {
                return ExternalGateway::failure( 'کد تأیید نادرست است.', 400 );
            }
            // Consume under the phone lock; a parallel request cannot reuse it.
            if ( ! delete_transient( $key ) ) { return ExternalGateway::failure( 'بررسی کد امکان‌پذیر نیست.', 503 ); }
            return [ 'ok' => true, 'status' => 200, 'error' => '', 'body' => [ 'verified' => true ] ];
        } );
    }

    private static function key( string $id ): string { return 'nabz_external_otp_' . hash( 'sha256', $id ); }
    private static function code_hash( string $id, string $code ): string { return hash_hmac( 'sha256', $id . '|' . $code, wp_salt( 'auth' ) ); }
}
