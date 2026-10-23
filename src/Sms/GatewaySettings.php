<?php
namespace Nabz\Sms;

defined( 'ABSPATH' ) || exit;

use Nabz\Product\Features;

/** Customer-owned gateway configuration. Secrets never enter Nabz telemetry. */
final class GatewaySettings {
    private const OPTION = 'nabz_sms_gateways';

    public static function available(): bool {
        return Features::available( Features::PERSONAL_SMS_GATEWAYS );
    }

    public static function providers(): array {
        return [
            'melipayamak' => 'ملی‌پیامک',
            'faraz' => 'فراز اس‌ام‌اس (IPPanel Edge)',
            'kavenegar' => 'کاوه‌نگار',
            'smsir' => 'SMS.ir',
            'ghasedak' => 'قاصدک',
        ];
    }

    public static function default_mapping( string $provider, array $parameters ): string {
        if ( $provider !== 'kavenegar' ) { return implode( ',', $parameters ); }
        $tokens = [ 'token', 'token10', 'token20', 'token2', 'token3' ];
        $mapped = [];
        foreach ( array_slice( $parameters, 0, count( $tokens ) ) as $i => $source ) { $mapped[] = $tokens[ $i ] . '=' . $source; }
        return implode( ',', $mapped );
    }

    public static function all(): array {
        $value = get_option( self::OPTION, [] );
        return is_array( $value ) ? $value : [];
    }

    public static function provider(): string {
        // Keep encrypted profiles on downgrade; only Premium may route to them.
        if ( ! self::available() ) { return 'nabz'; }
        $provider = self::all()['provider'] ?? 'nabz';
        return isset( self::providers()[ $provider ] ) ? $provider : 'nabz';
    }

    public static function external(): bool { return self::provider() !== 'nabz'; }

    public static function profile( string $provider = '' ): array {
        $profile = self::all()[ $provider ?: self::provider() ] ?? [];
        return is_array( $profile ) ? $profile : [];
    }

    public static function ready(): bool {
        if ( ! self::external() ) { return false; }
        $profile = self::profile();
        return trim( $profile['sender'] ?? '' ) !== ''
            && self::secret( self::provider() ) !== ''
            && ( self::provider() !== 'melipayamak' || trim( $profile['username'] ?? '' ) !== '' );
    }

    public static function secret( string $provider ): string {
        if ( ! self::available() ) { return ''; }
        $encoded = self::profile( $provider )['secret'] ?? '';
        if ( ! is_string( $encoded ) || ! function_exists( 'openssl_decrypt' ) ) { return ''; }
        $raw = base64_decode( $encoded, true );
        if ( $raw === false || strlen( $raw ) < 29 ) { return ''; }
        $plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA,
            substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
        return is_string( $plain ) ? $plain : '';
    }

    private static function key(): string { return hash( 'sha256', wp_salt( 'auth' ) . '|nabz-sms-gateway-v1', true ); }

    /** Validate the complete form before writing anything; blank passwords preserve existing values. */
    public static function save( array $input ): void {
        if ( ! self::available() ) {
            throw new \LogicException( 'اتصال پنل پیامکی شخصی فقط در نبض پریمیوم فعال است.', 403 );
        }
        $next = self::all();
        $provider = (string) ( $input['provider'] ?? 'nabz' );
        if ( $provider !== 'nabz' && ! isset( self::providers()[ $provider ] ) ) {
            throw new \InvalidArgumentException( 'پنل پیامکی معتبر نیست.' );
        }
        foreach ( self::providers() as $name => $label ) {
            if ( ! array_key_exists( $name, $input ) ) { continue; }
            $fields = is_array( $input[ $name ] ?? null ) ? $input[ $name ] : [];
            $profile = self::profile( $name );
            $profile['username'] = sanitize_text_field( (string) ( $fields['username'] ?? '' ) );
            $profile['sender'] = trim( (string) ( $fields['sender'] ?? '' ) );
            if ( $profile['sender'] !== '' && ! preg_match( '/^\+?[0-9]{3,20}$/D', $profile['sender'] ) ) {
                throw new \InvalidArgumentException( 'شمارهٔ خط ارسال فقط باید شامل ارقام و علامت + ابتدای شماره باشد.' );
            }
            $secret = (string) ( $fields['password'] ?? '' );
            if ( $secret !== '' ) {
                if ( preg_match( '/[\r\n\x00]/', $secret ) ) { throw new \InvalidArgumentException( 'کلید پنل نباید شامل خط جدید یا کاراکتر کنترلی باشد.' ); }
                if ( strlen( $secret ) > 2048 || ! function_exists( 'openssl_encrypt' ) ) {
                    throw new \RuntimeException( 'امکان ذخیرهٔ امن کلید پنل وجود ندارد؛ OpenSSL را بررسی کنید.' );
                }
                $iv = random_bytes( 12 );
                $tag = '';
                $cipher = openssl_encrypt( $secret, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
                if ( $cipher === false ) { throw new \RuntimeException( 'ذخیرهٔ امن کلید پنل ناموفق بود.' ); }
                $profile['secret'] = base64_encode( $iv . $tag . $cipher );
            }
            $profile['patterns'] = [];
            foreach ( LocalTemplates::all() as $type => $spec ) {
                $row = is_array( $fields['patterns'][ $type ] ?? null ) ? $fields['patterns'][ $type ] : [];
                $code = trim( (string) ( $row['code'] ?? '' ) );
                $code_rule = in_array( $name, [ 'melipayamak', 'smsir' ], true ) ? '/^[0-9]{1,20}$/D' : '/^[a-zA-Z0-9_-]{1,100}$/D';
                if ( $name === 'kavenegar' ) { $code_rule = '/^[a-zA-Z][a-zA-Z0-9-]{0,99}$/D'; }
                if ( $name === 'ghasedak' ) { $code_rule = '/^[\p{L}\p{N}_-]{1,100}$/uD'; }
                if ( $code !== '' && ( ! preg_match( $code_rule, $code ) || ( $name === 'smsir' && ( (float) $code < 1 || (float) $code > 2147483647 ) ) ) ) {
                    throw new \InvalidArgumentException( 'شناسهٔ الگو معتبر نیست: ' . $spec['label'] );
                }
                $mapping = trim( (string) ( $row['params'] ?? '' ) );
                if ( $code !== '' && $mapping === '' ) { $mapping = self::default_mapping( $name, $spec['parameters'] ); }
                if ( $mapping !== '' && ! preg_match( '/^[a-zA-Z0-9_=,\s]+$/D', $mapping ) ) {
                    throw new \InvalidArgumentException( 'نگاشت متغیرهای الگو معتبر نیست.' );
                }
                if ( $code !== '' ) {
                    $targets = [];
                    $sources = [];
                    foreach ( explode( ',', $mapping ) as $entry ) {
                        if ( ! preg_match( '/^\s*([a-zA-Z][a-zA-Z0-9_]*)(?:\s*=\s*([a-zA-Z][a-zA-Z0-9_]*))?\s*$/D', $entry, $parts ) ) {
                            throw new \InvalidArgumentException( 'نگاشت متغیرهای الگو معتبر نیست: ' . $spec['label'] );
                        }
                        $source = $parts[2] ?? $parts[1];
                        if ( $name === 'kavenegar' && ! in_array( $parts[1], [ 'token', 'token2', 'token3', 'token10', 'token20' ], true ) ) {
                            throw new \InvalidArgumentException( 'نام متغیر کاوه‌نگار باید token، token2، token3، token10 یا token20 باشد.' );
                        }
                        if ( isset( $targets[ $parts[1] ] ) || ( $type !== 'campaign' && ! in_array( $source, $spec['parameters'], true ) ) ) {
                            throw new \InvalidArgumentException( 'متغیر ناشناخته یا تکراری در الگو: ' . $spec['label'] );
                        }
                        $targets[ $parts[1] ] = true;
                        $sources[] = $source;
                    }
                    if ( $name === 'kavenegar' && ! isset( $targets['token'] ) ) {
                        throw new \InvalidArgumentException( 'الگوی کاوه‌نگار باید نگاشت token را داشته باشد.' );
                    }
                    if ( $type === 'otp_login' && ! in_array( 'otp_code', $sources, true ) ) {
                        throw new \InvalidArgumentException( 'الگوی ورود باید متغیر otp_code را داشته باشد.' );
                    }
                }
                $profile['patterns'][ $type ] = [ 'code' => $code, 'params' => $mapping ];
            }
            $next[ $name ] = $profile;
        }
        $next['provider'] = $provider;
        if ( $provider !== 'nabz' ) {
            $p = is_array( $next[ $provider ] ?? null ) ? $next[ $provider ] : [];
            if ( empty( $p['secret'] ) || empty( $p['sender'] ) || ( $provider === 'melipayamak' && empty( $p['username'] ) ) ) {
                throw new \InvalidArgumentException( 'اطلاعات ورود و خط ارسال پنل انتخاب‌شده را کامل کنید.' );
            }
        }
        update_option( self::OPTION, $next, false );
    }
}
