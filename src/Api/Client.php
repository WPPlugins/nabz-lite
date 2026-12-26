<?php
namespace Nabz\Api;

defined( 'ABSPATH' ) || exit;

use Nabz\Jobs\JobManager;
use Nabz\Product\PremiumEntitlement;
use Nabz\Settings\Options;
use Nabz\Support\LogFormatter;
use Nabz\Support\Logger;

class Client {
    private const API_BASE = 'https://nabz.business';

    /** Production (nabz.business) is the only default backend. */
    public const FLAVOR_V1 = 'v1';
    /** The self-hosted/dev backend in `nabz-server` still speaks the flat `/api/*` routes. */
    public const FLAVOR_LEGACY = 'legacy';

    private CircuitBreaker $breaker;

    public function __construct( CircuitBreaker $breaker ) {
        $this->breaker = $breaker;
    }

    public function breaker(): CircuitBreaker {
        return $this->breaker;
    }

    /**
     * Resolve the backend without ever making a production install mutable.
     *
     * Local Docker can define NABZ_DEV_BACKEND_URL alongside NABZ_DEV=true;
     * production builds have no such constant and always use nabz.business.
     * Only loopback/container-local hosts are accepted for the override, which
     * prevents an accidental remote endpoint from becoming an exfiltration
     * target while developing a store.
     */
    private static function configured_api_base(): string {
        $base = self::API_BASE;
        if ( defined( 'NABZ_DEV' ) && NABZ_DEV && defined( 'NABZ_DEV_BACKEND_URL' ) ) {
            $candidate = trim( (string) NABZ_DEV_BACKEND_URL );
            $parts = wp_parse_url( $candidate );
            $host  = strtolower( (string) ( is_array( $parts ) ? ( $parts['host'] ?? '' ) : '' ) );
            $allowed_hosts = [ 'localhost', '127.0.0.1', '::1', 'host.docker.internal', 'nabz-server', 'backend' ];
            if ( is_array( $parts )
                && in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), [ 'http', 'https' ], true )
                && in_array( $host, $allowed_hosts, true )
                && empty( $parts['user'] )
                && empty( $parts['pass'] )
            ) {
                $base = rtrim( $candidate, '/' );
            }
        }
        return $base;
    }

    private function backend_url( string $path ): string {
        if ( $path === '' || $path[0] !== '/' ) {
            throw new \InvalidArgumentException( 'Invalid Nabz API path.' );
        }
        return self::configured_api_base() . $path;
    }

    /** Accept only our configured backend's one-use invoice handoff URL. */
    public static function trusted_invoice_url( string $url ): bool {
        $base = wp_parse_url( self::configured_api_base() );
        $target = wp_parse_url( $url );
        return is_array( $base ) && is_array( $target )
            && strtolower( (string) ( $base['scheme'] ?? '' ) ) === strtolower( (string) ( $target['scheme'] ?? '' ) )
            && strtolower( (string) ( $base['host'] ?? '' ) ) === strtolower( (string) ( $target['host'] ?? '' ) )
            && (int) ( $base['port'] ?? 0 ) === (int) ( $target['port'] ?? 0 )
            && empty( $target['user'] ) && empty( $target['pass'] )
            && ( $target['path'] ?? '' ) === '/api/v1/auth/wordpress/checkout';
    }

    private static function flavor_cache_key(): string {
        return 'nabz_api_flavor_' . md5( self::configured_api_base() );
    }

    /**
     * Which contract does the configured backend speak? Probed once per backend
     * URL and cached, because the answer only changes when the site is pointed at
     * a different server. `/api/v1/plugin/latest-version` is the cheapest probe:
     * it is public (no license needed) on the v1 backend and absent on the legacy one.
     */
    public function flavor(): string {
        return self::FLAVOR_V1;
    }

    /** Drop the cached probe — call after the backend URL changes. */
    public function forget_flavor(): void {
        delete_transient( self::flavor_cache_key() );
    }

    private function is_v1(): bool {
        return $this->flavor() === self::FLAVOR_V1;
    }

    /**
     * Every v1 plugin endpoint takes the same account envelope (connection token + domain
     * + version telemetry) instead of the legacy bare token/domain pair.
     */
    public static function inventory(): array {
        $premium = \Nabz\Product\Features::addon_loaded();
        return [
            'plugin_edition' => $premium ? 'premium' : 'lite',
            'lite_version' => defined( 'NABZ_VERSION' ) ? NABZ_VERSION : null,
            'premium_version' => $premium && defined( 'NABZ_PREMIUM_VERSION' ) ? NABZ_PREMIUM_VERSION : null,
            'plugin_version' => defined( 'NABZ_VERSION' ) ? NABZ_VERSION : null,
            'wp_version' => get_bloginfo( 'version' ),
            'woo_version' => defined( 'WC_VERSION' ) ? WC_VERSION : null,
        ];
    }

    private function site_payload(): array {
        return array_merge( $this->connection_payload(), self::inventory() );
    }

    /**
     * Translate a v1 response body into the legacy key names the rest of the
     * plugin reads, so call sites stay contract-agnostic. Note that v1 reports a
     * *rial wallet balance*, not a message count — it is kept under its own key
     * and `sms_credit_balance` is left alone so the UI never shows rials as
     * "پیامک". @see LicensePage for the flavor-aware label.
     */
    private static function normalize_body( ?array $body ): ?array {
        if ( ! is_array( $body ) ) {
            return $body;
        }
        if ( array_key_exists( 'allowed_message_types', $body ) && ! isset( $body['active_message_types'] ) ) {
            $body['active_message_types'] = (array) $body['allowed_message_types'];
        }
        if ( array_key_exists( 'allowed_channels', $body ) && ! isset( $body['active_channels'] ) ) {
            $body['active_channels'] = (array) $body['allowed_channels'];
        }
        // Message history endpoints return their rows under a generic key.
        foreach ( [ 'messages' ] as $collection ) {
            if ( ! isset( $body[ $collection ] ) && isset( $body['items'] ) && is_array( $body['items'] ) ) {
                $body[ $collection ] = $body['items'];
            }
        }
        return $body;
    }

    /** A "route does not exist" 404 — distinct from a 404 that means "license/domain not found". */
    private static function is_missing_route( array $resp ): bool {
        return (int) ( $resp['status'] ?? 0 ) === 404
            && is_array( $resp['body'] ?? null )
            && strcasecmp( (string) ( $resp['body']['detail'] ?? '' ), 'Not Found' ) === 0;
    }

    /**
     * Post to the v1 path when the backend speaks v1, otherwise to the legacy one.
     * If the probe was stale (backend upgraded/downgraded under us) the missing
     * route is detected, the cached flavor flipped, and the call retried once.
     */
    private function post_versioned( string $v1_path, string $legacy_path, array $v1_body, array $legacy_body, array $headers = [], float $timeout = 8.0 ): array {
        return $this->post( $v1_path, $v1_body, $timeout, $headers );
    }

    /** Endpoints the v1 contract simply does not expose. */
    private static function unsupported( string $what ): array {
        return [
            'ok'     => false,
            'status' => 0,
            'body'   => null,
            'error'  => 'این عملیات (' . $what . ') روی سرور نبض پشتیبانی نمی‌شود؛ از پنل https://nabz.business انجام دهید.',
        ];
    }

    private function connection_payload(): array {
        return [
            'connection_token' => (string) Options::get( 'installation_token', '' ),
            'domain'      => self::current_domain(),
        ];
    }

    public static function current_domain(): string {
        $url  = wp_parse_url( home_url() );
        $host = is_array( $url ) && isset( $url['host'] )
            ? (string) $url['host']
            : ( isset( $_SERVER['HTTP_HOST'] )
                ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) )
                : '' );
        $host = strtolower( (string) $host );
        return preg_replace( '/^www\./', '', $host );
    }

    /** Turn FastAPI's string or validation-detail payload into readable Persian text. */
    private static function response_error( $json, string $raw, int $code ): string {
        $code_message = LogFormatter::error_code_message( self::response_reason_code( $json ) );
        if ( $code_message !== '' ) {
            return $code_message;
        }
        if ( is_array( $json ) ) {
            $detail = $json['detail'] ?? null;
            if ( is_string( $detail ) && $detail !== '' ) {
                return LogFormatter::error( $detail, $code );
            }
            if ( is_array( $detail ) ) {
                if ( isset( $detail['message'] ) && is_scalar( $detail['message'] ) ) {
                    return LogFormatter::error( (string) $detail['message'], $code );
                }
                if ( isset( $detail['code'] ) && is_scalar( $detail['code'] ) ) {
                    return LogFormatter::error( (string) $detail['code'], $code );
                }
                $messages = [];
                foreach ( $detail as $item ) {
                    if ( is_array( $item ) && isset( $item['msg'] ) && is_scalar( $item['msg'] ) ) {
                        $messages[] = (string) $item['msg'];
                    }
                }
                if ( $messages ) {
                    return LogFormatter::error( implode( '؛ ', array_unique( $messages ) ), $code );
                }
            }
            if ( isset( $json['message'] ) && is_scalar( $json['message'] ) ) {
                return LogFormatter::error( (string) $json['message'], $code );
            }
            if ( isset( $json['code'] ) && is_scalar( $json['code'] ) ) {
                return LogFormatter::error( (string) $json['code'], $code );
            }
        }
        return LogFormatter::error( $raw, $code );
    }

    private static function response_reason_code( $json ): string {
        if ( ! is_array( $json ) ) {
            return '';
        }
        $detail = $json['detail'] ?? null;
        if ( is_array( $detail ) ) {
            foreach ( $detail as $item ) {
                if ( ! is_array( $item ) || ! is_array( $item['loc'] ?? null ) ) {
                    continue;
                }
                $field = end( $item['loc'] );
                if ( in_array( $field, [ 'connection_token', 'license_key' ], true )
                    && in_array( $item['type'] ?? '', [ 'missing', 'string_too_short' ], true ) ) {
                    return 'account_connection_required';
                }
            }
        }
        if ( is_string( $detail ) && preg_match( '/^[a-z][a-z0-9_]{2,80}$/', $detail ) ) {
            return sanitize_key( $detail );
        }
        if ( is_array( $detail ) && isset( $detail['code'] ) && is_scalar( $detail['code'] ) ) {
            return sanitize_key( (string) $detail['code'] );
        }
        if ( isset( $json['code'] ) && is_scalar( $json['code'] ) ) {
            return sanitize_key( (string) $json['code'] );
        }
        return '';
    }

    /**
     * @return array{ok:bool, status:int, body:array|null, error:string, reason_code?:string, retry_after_seconds?:int}
     */
    private function post( string $path, array $body, float $timeout = 8.0, array $headers = [] ): array {
        // Customer OTP and add-ons share this transport. Never send an empty
        // wallet credential and expose a raw schema-validation error to visitors.
        if ( array_key_exists( 'connection_token', $body ) && strlen( trim( (string) $body['connection_token'] ) ) < 8 ) {
            return [
                'ok' => false, 'status' => 401, 'body' => null,
                'reason_code' => 'account_connection_required',
                'error' => LogFormatter::error( 'account_connection_required' ),
            ];
        }
        if ( ! $this->breaker->allow() ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => LogFormatter::error( 'breaker_open' ) ];
        }
        $encoded = wp_json_encode( $body );
        if ( ! is_string( $encoded ) ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => 'ساخت درخواست نبض ناموفق بود.' ];
        }
        $resp = wp_remote_post( $this->backend_url( $path ), [
            'timeout'   => $timeout,
            'headers'   => array_merge( [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ], $headers ),
            'body'      => $encoded,
            'sslverify' => true,
            'redirection' => 0,
        ] );
        if ( is_wp_error( $resp ) ) {
            $this->breaker->record_failure();
            $error = LogFormatter::error( $resp->get_error_message() );
            Logger::warn( 'api_request', $error, [ 'path' => $path ] );
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => $error ];
        }
        $code  = (int) wp_remote_retrieve_response_code( $resp );
        $raw   = (string) wp_remote_retrieve_body( $resp );
        $json  = json_decode( $raw, true );
        $is_ok = $code >= 200 && $code < 300;

        // Treat 4xx (other than 5xx/0) as application-level errors but NOT breaker failures —
        // breaker should only open on real infrastructure issues.
        if ( $code >= 500 || $code === 0 ) {
            $this->breaker->record_failure();
        } elseif ( $is_ok ) {
            $this->breaker->record_success();
        }

        $result = [
            'ok'     => $is_ok,
            'status' => $code,
            'body'   => self::normalize_body( is_array( $json ) ? $json : null ),
            'error'  => $is_ok ? '' : self::response_error( $json, $raw, $code ),
        ];
        $reason_code = self::response_reason_code( $json );
        if ( $reason_code !== '' ) {
            $result['reason_code'] = $reason_code;
        }
        $retry_after = (int) wp_remote_retrieve_header( $resp, 'retry-after' );
        if ( $retry_after > 0 ) {
            $result['retry_after_seconds'] = $retry_after;
        }
        if ( ! $is_ok && $reason_code === 'connection_invalid' ) {
            $this->disconnect( $result['error'] );
        }
        return $result;
    }

    /**
     * Central-account OTP and portal-session calls authenticate with cookies issued
     * by nabz.business after the mobile OTP is verified.
     *
     * @param array<string,string> $headers
     * @return array{ok:bool,status:int,body:array|null,error:string,set_cookies?:array<string,string>}
     */
    private function portal_post( string $path, array $body, array $headers = [], float $timeout = 12.0, array $cookies = [] ): array {
        if ( ! in_array( $path, [
            '/api/v1/auth/otp/verify',
            '/api/v1/auth/logout',
            '/api/v1/plugin/account/context',
            '/api/v1/plugin/account/checkout/options',
            '/api/v1/plugin/account/checkout',
        ], true ) ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => 'invalid_portal_api_path' ];
        }
        if ( ! $this->breaker->allow() ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => LogFormatter::error( 'breaker_open' ) ];
        }
        $encoded = wp_json_encode( $body );
        if ( ! is_string( $encoded ) ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => 'ساخت درخواست نبض ناموفق بود.' ];
        }
        if ( $cookies ) {
            $pairs = [];
            foreach ( $cookies as $name => $value ) {
                if ( $value !== '' ) {
                    $pairs[] = sanitize_key( (string) $name ) . '=' . rawurlencode( (string) $value );
                }
            }
            if ( $pairs ) {
                $headers['Cookie'] = implode( '; ', $pairs );
            }
        }
        $resp = wp_remote_post( $this->backend_url( $path ), [
            'timeout'     => $timeout,
            'headers'     => array_merge( [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ], $headers ),
            'body'        => $encoded,
            'sslverify'   => true,
            'redirection' => 0,
        ] );
        if ( is_wp_error( $resp ) ) {
            $this->breaker->record_failure();
            $error = LogFormatter::error( $resp->get_error_message() );
            Logger::warn( 'api_request', $error, [ 'path' => $path ] );
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => $error ];
        }
        $code  = (int) wp_remote_retrieve_response_code( $resp );
        $raw   = (string) wp_remote_retrieve_body( $resp );
        $json  = json_decode( $raw, true );
        $is_ok = $code >= 200 && $code < 300;
        if ( $code >= 500 || $code === 0 ) {
            $this->breaker->record_failure();
        } elseif ( $is_ok ) {
            $this->breaker->record_success();
        }
        $result = [
            'ok'     => $is_ok,
            'status' => $code,
            'body'   => self::normalize_body( is_array( $json ) ? $json : null ),
            'error'  => $is_ok ? '' : self::response_error( $json, $raw, $code ),
        ];
        $set_cookie = wp_remote_retrieve_header( $resp, 'set-cookie' );
        $set_cookie = is_array( $set_cookie ) ? $set_cookie : [ $set_cookie ];
        $captured = [];
        foreach ( $set_cookie as $line ) {
            if ( ! is_string( $line ) || $line === '' ) {
                continue;
            }
            foreach ( preg_split( '/\r?\n|,(?=\s*[A-Za-z0-9_]+=)/', $line ) ?: [] as $cookie_line ) {
                if ( preg_match( '/^\s*([A-Za-z0-9_]+)=([^;]*)/', $cookie_line, $match ) ) {
                    $captured[ $match[1] ] = rawurldecode( (string) $match[2] );
                }
            }
        }
        if ( $captured ) {
            $result['set_cookies'] = $captured;
        }
        return $result;
    }

    /** Keep account-reconnection instructions in the admin, not customer forms. */
    public static function otp_error_message( array $response ): string {
        if ( in_array( $response['reason_code'] ?? '', [ 'account_connection_required', 'connection_invalid' ], true ) ) {
            return 'ورود پیامکی موقتاً در دسترس نیست؛ لطفاً با پشتیبانی سایت تماس بگیرید.';
        }
        return (string) ( $response['error'] ?? '' ) ?: 'ارسال کد فعلاً امکان‌پذیر نیست؛ کمی بعد دوباره تلاش کنید.';
    }

    /** Lite OTP uses Nabz; Premium may select a personal panel. Account OTP stays central. */
    public function otp_send( string $mobile, string $idempotency_key = '' ): array {
        if ( \Nabz\Sms\GatewaySettings::external() ) { return \Nabz\Sms\ExternalOtp::request( $mobile ); }
        $idempotency_key = $idempotency_key !== '' ? $idempotency_key : wp_generate_uuid4();
        return $this->post( '/api/v1/plugin/otp/send',
            array_merge( $this->connection_payload(), [ 'mobile' => $mobile ] ),
            12.0, [ 'Idempotency-Key' => $idempotency_key ] );
    }

    public function otp_retry( string $challenge_id, string $idempotency_key = '' ): array {
        if ( \Nabz\Sms\GatewaySettings::external() ) { return \Nabz\Sms\ExternalOtp::retry( $challenge_id ); }
        $idempotency_key = $idempotency_key !== '' ? $idempotency_key : wp_generate_uuid4();
        return $this->post( '/api/v1/plugin/otp/retry',
            array_merge( $this->connection_payload(), [ 'challenge_id' => $challenge_id ] ),
            12.0, [ 'Idempotency-Key' => $idempotency_key ] );
    }

    /** One storefront request: renew an expired challenge, never retry an uncertain send. */
    public function otp_request( string $mobile, string $challenge_id = '' ): array {
        if ( \Nabz\Sms\GatewaySettings::external() ) { return \Nabz\Sms\ExternalOtp::request( $mobile, $challenge_id ); }
        if ( $challenge_id === '' ) {
            return $this->otp_send( $mobile );
        }
        $response = $this->otp_retry( $challenge_id );
        if ( (int) ( $response['status'] ?? 0 ) === 400
            && ( $response['body']['detail'] ?? null ) === 'invalid or expired challenge' ) {
            return $this->otp_send( $mobile );
        }
        return $response;
    }

    public function otp_verify( string $challenge_id, string $code, string $mobile ): array {
        if ( \Nabz\Sms\GatewaySettings::external() ) { return \Nabz\Sms\ExternalOtp::verify( $challenge_id, $code, $mobile ); }
        return $this->post( '/api/v1/plugin/otp/verify',
            array_merge( $this->connection_payload(), [
                'challenge_id' => $challenge_id, 'code' => $code, 'mobile' => $mobile,
            ] ), 12.0 );
    }

    /** Request a central Nabz OTP without using a site's installation token. */
    public function account_request_otp( string $mobile ): array {
        return $this->post( '/api/v1/auth/otp/request', [ 'mobile' => $mobile ], 12.0 );
    }

    /** Verify the central OTP and capture the portal session cookies. */
    public function account_verify_otp( string $challenge_id, string $code ): array {
        return $this->portal_post( '/api/v1/auth/otp/verify', [
            'challenge_id' => $challenge_id,
            'code'         => $code,
        ] );
    }

    /** Read the authenticated account wallet and the site's API connection. */
    public function account_context( string $session_cookie, string $csrf_token ): array {
        $body = array_merge( self::inventory(), [
            'domain' => self::current_domain(),
            'connect_service' => true,
            'connection_token' => (string) Options::get( 'installation_token', '' ),
        ] );
        $headers = [ 'X-CSRF-Token' => $csrf_token ];
        $cookies = [ 'nabz_session' => $session_cookie, 'nabz_csrf' => $csrf_token ];
        $response = $this->portal_post( '/api/v1/plugin/account/context', $body, $headers, 10.0, $cookies );
        // A rolling upgrade can reach a server that has not received the new
        // connection contract yet. Read only that account's context; never bind
        // through the removed licensing path or change the configured API target.
        $detail = $response['body']['detail'] ?? null;
        $unsupported_fields = is_array( $detail ) && count( $detail ) > 0;
        foreach ( is_array( $detail ) ? $detail : [] as $error ) {
            if ( ! is_array( $error ) || ( $error['type'] ?? '' ) !== 'extra_forbidden'
                || ( $error['loc'][0] ?? '' ) !== 'body'
                || ( $error['loc'][1] ?? '' ) === 'domain'
                || ! array_key_exists( $error['loc'][1] ?? '', $body ) ) {
                $unsupported_fields = false;
            }
        }
        if ( (int) ( $response['status'] ?? 0 ) === 422 && $unsupported_fields ) {
            return $this->portal_post( '/api/v1/plugin/account/context',
                [ 'domain' => self::current_domain() ], $headers, 10.0, $cookies );
        }
        return $response;
    }

    /** Revoke the remote portal session before removing the local account state. */
    public function account_logout( string $session_cookie, string $csrf_token ): array {
        return $this->portal_post(
            '/api/v1/auth/logout',
            [],
            [ 'X-CSRF-Token' => $csrf_token ],
            10.0,
            [ 'nabz_session' => $session_cookie, 'nabz_csrf' => $csrf_token ]
        );
    }

    /** Read server-priced purchase options for the logged-in account and this domain. */
    public function account_checkout_options( string $session_cookie, string $csrf_token ): array {
        return $this->portal_post(
            '/api/v1/plugin/account/checkout/options',
            [ 'domain' => self::current_domain() ],
            [ 'X-CSRF-Token' => $csrf_token ],
            10.0,
            [ 'nabz_session' => $session_cookie, 'nabz_csrf' => $csrf_token ]
        );
    }

    /** Create an invoice; the one-use handoff URL opens it in the browser. */
    public function account_create_invoice( string $session_cookie, string $csrf_token, array $purchase ): array {
        return $this->portal_post(
            '/api/v1/plugin/account/checkout',
            array_merge( [ 'domain' => self::current_domain() ], $purchase ),
            [ 'X-CSRF-Token' => $csrf_token ],
            12.0,
            [ 'nabz_session' => $session_cookie, 'nabz_csrf' => $csrf_token ]
        );
    }

    private function get( string $path ): array {
        if ( ! $this->breaker->allow() ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => LogFormatter::error( 'breaker_open' ) ];
        }
        $resp = wp_remote_get( $this->backend_url( $path ), [
            'timeout'   => 8.0,
            'headers'   => [ 'Accept' => 'application/json' ],
            'sslverify' => true,
            'redirection' => 0,
        ] );
        if ( is_wp_error( $resp ) ) {
            $this->breaker->record_failure();
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => LogFormatter::error( $resp->get_error_message() ) ];
        }
        $code = (int) wp_remote_retrieve_response_code( $resp );
        $raw  = (string) wp_remote_retrieve_body( $resp );
        $json = json_decode( $raw, true );
        $is_ok = $code >= 200 && $code < 300;
        if ( $code >= 500 || $code === 0 ) {
            $this->breaker->record_failure();
        } elseif ( $is_ok ) {
            $this->breaker->record_success();
        }
        return [
            'ok' => $is_ok,
            'status' => $code,
            'body' => self::normalize_body( is_array( $json ) ? $json : null ),
            'error' => $is_ok ? '' : self::response_error( is_array( $json ) ? $json : null, $raw, $code ),
        ];
    }

    /**
     * Send one provider-agnostic event. The backend resolves message_type to a
     * database-owned message definition and selects its declared parameters.
     * The plugin never submits provider IDs, titles, bodies or token slots.
     *
     * @param array<string,string> $parameters
     */
    public function send_event( string $message_type, string $customer_number, array $parameters, string $channel = 'sms', string $idempotency_key = '' ): array {
        if ( $channel === 'sms' && \Nabz\Sms\GatewaySettings::external() ) {
            return \Nabz\Sms\ExternalGateway::send( $message_type, $customer_number, $parameters, $idempotency_key );
        }
        if ( ! $this->is_v1() ) {
            return self::unsupported( 'ارسال متمرکز پیامک؛ بک‌اند قدیمی باید به نسخه v1 ارتقا پیدا کند' );
        }
        if ( $idempotency_key === '' ) {
            $idempotency_key = substr( hash( 'sha256', wp_json_encode( [
                Options::get( 'account_user_id', 0 ),
                self::current_domain(),
                $message_type,
                $customer_number,
                $parameters,
            ] ) ), 0, 32 );
        }
        // Unlike announce/validate, the strict send contract only accepts the
        // identity pair plus event data. Version telemetry here is rejected as
        // an unknown field (HTTP 422), so never merge the full site payload.
        $body = [
            'connection_token' => (string) Options::get( 'installation_token', '' ),
            'domain'         => self::current_domain(),
            'channel'         => $channel,
            'message_type'    => $message_type,
            'customer_number' => $customer_number,
            'parameters'      => $parameters,
        ];
        return $this->post(
            '/api/v1/plugin/sms/send',
            $body,
            8.0,
            [ 'Idempotency-Key' => $idempotency_key ]
        );
    }

    /**
     * Authenticated transport for separately distributed add-ons.
     *
     * The free plugin owns signing, circuit breaking and the installation
     * identity. Add-ons own their endpoint-specific behavior and data shapes.
     * Only Nabz's versioned plugin API is exposed through this boundary.
     *
     * @param array<string,mixed>  $body
     * @param array<string,string> $headers
     */
    public function extension_post( string $path, array $body, float $timeout = 8.0, array $headers = [] ): array {
        if ( strpos( $path, '/api/v1/plugin/' ) !== 0 ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => 'invalid_extension_api_path' ];
        }
        return $this->post( $path, $body, $timeout, $headers );
    }

    /** Send only non-personal analytics records; the token never enters the checkpoint. */
    public function analytics_sync( array $payload, string $idempotency_key ): array {
        return $this->post( '/api/v1/plugin/analytics/sync', array_merge( $payload, $this->connection_payload() ), 8.0,
            [ 'Idempotency-Key' => $idempotency_key ] );
    }

    public function analytics_scope(): string {
        return hash( 'sha256', self::configured_api_base() . '|' . self::current_domain() . '|' . (int) Options::get( 'installation_account_id', 0 ) . '|' . (int) Options::get( 'account_user_id', 0 ) );
    }

    public static function premium_scope(): string {
        if ( ! Options::account_connected() ) {
            return '';
        }
        return hash( 'sha256', self::configured_api_base() . '|' . self::current_domain() . '|'
            . (int) Options::get( 'account_user_id', 0 ) . '|' . (string) Options::get( 'installation_token', '' ) );
    }

    /**
     * Pull the backend-side send log (message_logs) for this site. The backend
     * is the source of truth for what was actually accepted by the SMS provider
     * (status, parts, cost, provider message id), so this lets the admin panel
     * mirror it alongside the local WP job log.
     *
     * @param array{status?:string,q?:string,limit?:int,offset?:int} $args
     */
    public function messages_list( array $args = [] ): array {
        $filters = [
            'status' => isset( $args['status'] ) ? (string) $args['status'] : 'all',
            'q'      => isset( $args['q'] ) ? (string) $args['q'] : '',
            'limit'  => isset( $args['limit'] ) ? max( 1, min( 200, (int) $args['limit'] ) ) : 50,
            'offset' => isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0,
        ];
        return $this->post_versioned(
            '/api/v1/plugin/messages',
            '/api/messages/list',
            array_merge( $this->site_payload(), $filters ),
            array_merge( $this->connection_payload(), $filters )
        );
    }

    /** Read historical send bodies by key, or current server-rendered previews. */
    public function message_texts( array $items ): array {
        if ( ! $items || (string) Options::get( 'installation_token', '' ) === '' ) {
            return [ 'ok' => false, 'body' => null, 'error' => 'account_connection_required' ];
        }
        return $this->post( '/api/v1/plugin/message-texts', array_merge(
            $this->connection_payload(),
            [ 'items' => array_slice( $items, 0, 50 ) ]
        ) );
    }

    /**
     * Exact server-owned Pattern copy for the message types entitled to this
     * license. WordPress may preview these values but never stores or edits a
     * local template; provider IDs intentionally never cross this boundary.
     */
    public function message_previews(): array {
        if ( \Nabz\Sms\GatewaySettings::external() ) { return \Nabz\Sms\LocalTemplates::previews(); }
        if ( ! $this->is_v1() ) {
            return self::unsupported( 'پیش‌نمایش متن متمرکز پیامک' );
        }

        $cache_key = 'nabz_message_previews_' . md5( implode( '|', [
            self::configured_api_base(),
            (string) Options::get( 'account_user_id', 0 ),
            self::current_domain(),
        ] ) );
        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            return [ 'ok' => true, 'status' => 200, 'body' => $cached, 'error' => '' ];
        }

        $resp = $this->post( '/api/v1/plugin/message-previews', $this->connection_payload() );
        if ( $resp['ok'] && is_array( $resp['body'] ?? null ) ) {
            set_transient( $cache_key, $resp['body'], 5 * MINUTE_IN_SECONDS );
        }
        return $resp;
    }

    /** Refresh server-priced delivery settings and wallet balance. */
    private static function connection_state_from( array $body ): array {
        $state = [
            'active_message_types' => (array) ( $body['active_message_types'] ?? [] ),
            'active_channels' => (array) ( $body['active_channels'] ?? [ 'sms' ] ),
            'site_name' => (string) ( $body['site_name'] ?? '' ),
        ];
        if ( array_key_exists( 'wallet_balance_irr', $body ) ) {
            $state['wallet_balance_irr'] = (int) $body['wallet_balance_irr'];
        }
        return $state;
    }

    /** Inventory heartbeat; edition/version are informational only. */
    public function announce(): array {
        $key    = (string) Options::get( 'installation_token', '' );
        $domain = self::current_domain();
        if ( $key === '' ) {
            Options::update( [ 'backend_connected' => false, 'last_sync_error' => 'account_connection_required' ] );
            return [ 'ok' => false, 'error' => 'account_connection_required' ];
        }
        $premium_scope = self::premium_scope();
        $announce = [
            'connection_token' => $key,
            'domain'          => $domain,
            'plugin_version'  => defined( 'NABZ_VERSION' ) ? NABZ_VERSION : '',
            'wp_version'      => get_bloginfo( 'version' ),
            'woo_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : null,
            // Full list of enabled event hooks — backend replaces its copy.
            'active_triggers' => Options::active_triggers(),
        ];
        $v1_announce = array_merge( $announce, self::inventory() );

        $resp = $this->post( '/api/v1/plugin/announce', $v1_announce );

        if ( $resp['ok'] && is_array( $resp['body'] ) ) {
            if ( array_key_exists( 'wordpress_premium', $resp['body'] ) ) {
                PremiumEntitlement::record( $premium_scope, $resp['body']['wordpress_premium'] );
            }
            // Mirror server-priced delivery settings and authoritative wallet balance.
            Options::update( array_merge( self::connection_state_from( $resp['body'] ), [
                'api_flavor'            => $this->flavor(),
                'backend_connected'     => true,
                'last_sync'             => time(),
                'last_inventory_sync'     => time(),
                'last_sync_error'       => '',
                'last_inventory_hash'   => md5( (string) wp_json_encode( self::inventory() ) ),
            ] ) );
            return $resp;
        }

        if ( (string) Options::get( 'installation_token', '' ) !== '' ) {
            // Transient/infrastructure error (network down, circuit breaker open,
            // 5xx). A blip must not take the site offline, so keep the last known
            // connection token and only record the failure.
            Options::update( [
                'backend_connected' => false,
                'last_sync_error'   => (string) ( $resp['error'] ?: 'unknown_error' ),
            ] );
        }
        return $resp;
    }

    /** Invalid account credentials stop outbound jobs, not local Premium features. */
    public function disconnect( string $reason ): void {
        ( new JobManager() )->retire_for_disconnected_account( $reason );
        Options::update( [
            'installation_token' => '',
            'backend_connected' => false,
            'last_sync_error' => $reason,
        ] );
        Logger::warn( 'account_connection', $reason );
    }

}
