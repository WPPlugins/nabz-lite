<?php
namespace Nabz\Sms;

defined( 'ABSPATH' ) || exit;

/** Direct HTTPS adapters for customer-owned panels; there is no cross-provider fallback. */
final class ExternalGateway {
    public static function failure( string $error, int $status = 422 ): array {
        return [ 'ok' => false, 'status' => $status, 'body' => null, 'error' => $error ];
    }

    public static function send( string $type, string $mobile, array $parameters, string $key ): array {
        $base_type = preg_replace( '/_admin$/', '', $type );
        if ( ! \Nabz\Product\Features::premium_active() && ! in_array( $base_type, array_merge( MessageGroups::free_types(), [ 'otp_login', 'admin_notice' ] ), true ) ) {
            return self::failure( 'این نوع پیام به نبض پریمیوم نیاز دارد.', 403 );
        }
        if ( ! GatewaySettings::ready() ) { return self::failure( 'اطلاعات پنل پیامکی کامل نیست.' ); }
        $mobile = self::mobile( $mobile );
        if ( $mobile === '' ) { return self::failure( 'شمارهٔ موبایل معتبر نیست.' ); }
        $provider = GatewaySettings::provider();
        $profile = GatewaySettings::profile();
        $spec_type = $type;
        if ( $type === 'order_shipped' && ! empty( $parameters['tracking_code'] ) ) {
            $spec_type = 'order_shipped_tracking_code_only';
        }
        try {
            $parameters = LocalTemplates::prepare_parameters( $type, $parameters );
            $message = LocalTemplates::render( $spec_type, $parameters, true );
            $pattern = $profile['patterns'][ $spec_type ] ?? [];
            $code = trim( $pattern['code'] ?? '' );
            if ( $type === 'otp_login' && $code === '' ) {
                return self::failure( 'الگوی تأییدشدهٔ کد ورود را در تنظیمات پنل ثبت کنید.' );
            }
            $mapped = [];
            if ( $code !== '' ) {
                foreach ( explode( ',', $pattern['params'] ?? '' ) as $entry ) {
                    $pair = array_map( 'trim', explode( '=', trim( $entry ), 2 ) );
                    $target = $pair[0];
                    $source = $pair[1] ?? $target;
                    if ( $target === '' || ! isset( $parameters[ $source ] ) || ! is_scalar( $parameters[ $source ] ) ) {
                        throw new \InvalidArgumentException( 'نگاشت متغیرهای الگو کامل نیست.' );
                    }
                    if ( isset( $mapped[ $target ] ) ) { throw new \InvalidArgumentException( 'نام متغیر الگو تکراری است.' ); }
                    $mapped[ $target ] = (string) $parameters[ $source ];
                }
            }
        } catch ( \InvalidArgumentException $e ) { return self::failure( $e->getMessage() ); }

        try { [ $url, $args ] = GatewayAdapters::request( $provider, $profile, $mobile, $message, $code, $mapped ); }
        catch ( \InvalidArgumentException $e ) { return self::failure( $e->getMessage() ); }

        // Lock and journal before crossing the network. A crashed/uncertain call must never be sent again.
        $identity = hash( 'sha256', 'external-sms|' . ( $key ?: wp_generate_uuid4() ) );
        $fingerprint = hash_hmac( 'sha256', wp_json_encode( [ $provider, $mobile, $spec_type, $parameters, $code, $mapped, $profile['sender'] ] ), wp_salt( 'auth' ) );
        return self::locked( $identity, static function () use ( $identity, $fingerprint, $provider, $profile, $mobile, $type, $message, $code, $mapped, $url, $args ): array {
            $cache = 'nabz_sms_result_' . $identity;
            $previous = get_transient( $cache );
            if ( is_array( $previous ) ) {
                if ( ! hash_equals( (string) ( $previous['fingerprint'] ?? '' ), $fingerprint ) ) {
                    return self::failure( 'این پیام قبلاً با تنظیمات دیگری پردازش شده است؛ گزارش پنل را بررسی کنید.', 409 );
                }
                return $previous['result'];
            }
            $uncertain = self::failure( 'نتیجهٔ ارسال قطعی نیست؛ برای جلوگیری از پیامک تکراری، گزارش پنل را بررسی کنید.', 409 );
            $record = [ 'fingerprint' => $fingerprint, 'result' => $uncertain ];
            if ( ! set_transient( $cache, $record, 90 * DAY_IN_SECONDS ) ) {
                return self::failure( 'ثبت وضعیت ارسال امکان‌پذیر نیست.', 503 );
            }
            // Server-side test seam; no endpoint can be supplied by a browser or saved configuration.
            $url = apply_filters( 'nabz_external_sms_endpoint', $url, $provider );
            $raw = wp_remote_post( $url, array_merge( $args, [ 'timeout' => 12, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 65536 ] ) );
            $result = $uncertain;
            if ( ! is_wp_error( $raw ) ) {
                $status = (int) wp_remote_retrieve_response_code( $raw );
                $data = json_decode( wp_remote_retrieve_body( $raw ), true );
                $receipt = GatewayAdapters::receipt( $provider, is_array( $data ) ? $data : [], $code !== '' );
                if ( $status >= 200 && $status < 300 && $receipt['id'] !== '' ) {
                    $result = [ 'ok' => true, 'status' => 200, 'error' => '', 'body' => [ 'status' => 'sent', 'provider' => $provider,
                        'provider_message_id' => $receipt['id'] ] ];
                    // OTP must never be exposed in a response, a log or the idempotency journal.
                    if ( $type !== 'otp_login' && $code === '' ) { $result['body']['message'] = $message; }
                    if ( $type !== 'otp_login' && $code !== '' ) { $result['body']['pattern_code'] = $code; }
                } elseif ( $status === 429 || ( $status < 500 && $receipt['rate_limited'] ) ) {
                    delete_transient( $cache );
                    return self::failure( 'محدودیت موقت تعداد درخواست‌های پنل پیامکی.', 429 );
                } elseif ( ( $status >= 400 && $status < 500 ) || ( $status >= 200 && $status < 300 && $receipt['rejected'] ) ) {
                    // Do not relay arbitrary provider bodies: they may echo credentials or the OTP.
                    $result = self::failure( 'پنل پیامکی درخواست را رد کرد؛ اعتبار، خط ارسال و تأیید الگو را در پنل بررسی کنید.' );
                }
            }
            set_transient( $cache, [ 'fingerprint' => $fingerprint, 'result' => $result ], 90 * DAY_IN_SECONDS );
            return $result;
        } );
    }

    public static function mobile( string $number ): string {
        $number = preg_replace( '/[\s()-]/', '', $number );
        $number = preg_replace( '/^(?:\+98|0098|98)/', '0', $number );
        return preg_match( '/^09[0-9]{9}$/D', $number ) ? $number : '';
    }

    public static function locked( string $identity, callable $operation ): array {
        global $wpdb;
        $lock = 'nabz_sms_' . substr( hash( 'sha256', $wpdb->prefix . $identity ), 0, 48 );
        if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) !== '1' ) {
            return self::failure( 'درخواست قبلی هنوز در حال پردازش است.', 429 );
        }
        try { return $operation(); }
        finally { $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); }
    }
}
