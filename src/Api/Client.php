<?php
namespace Nabz\Api;

defined( 'ABSPATH' ) || exit;

use Nabz\Jobs\JobManager;
use Nabz\Security\InstallationIdentity;
use Nabz\Settings\Options;
use Nabz\Support\LogFormatter;
use Nabz\Support\Logger;

class Client {
    private const API_BASE = 'https://nabz.business';

    /** Production (nabz.business) is the only default backend. */
    public const FLAVOR_V1 = 'v1';
    /** The self-hosted/dev backend in `nabz-server` still speaks the flat `/api/*` routes. */
    public const FLAVOR_LEGACY = 'legacy';

    private const LICENSE_REJECTION_CODES = [
        'license_inactive',
        'license_expired',
        'license_revoked',
        'license_not_found',
        'domain_mismatch',
        'installation_revoked',
        'installation_mismatch',
        'installation_not_found',
        'installation_token_invalid',
    ];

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
     * Every v1 plugin endpoint takes the same identity envelope (license + domain
     * + version telemetry) instead of the legacy bare license/domain pair.
     */
    private function site_payload(): array {
        return [
            // The backend schema retains the historical field name, but this is
            // an installation-scoped API token — never the raw license key.
            'license_key'    => (string) Options::get( 'installation_token', '' ),
            'domain'         => self::current_domain(),
            'plugin_version' => defined( 'NABZ_VERSION' ) ? NABZ_VERSION : null,
            'wp_version'     => get_bloginfo( 'version' ),
            'woo_version'    => defined( 'WC_VERSION' ) ? WC_VERSION : null,
        ];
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

    private function license_payload(): array {
        return [
            'license_key' => (string) Options::get( 'installation_token', '' ),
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
        if ( is_array( $json ) ) {
            $detail = $json['detail'] ?? null;
            if ( is_string( $detail ) && $detail !== '' ) {
                return LogFormatter::error( $detail, $code );
            }
            if ( is_array( $detail ) ) {
                if ( isset( $detail['message'] ) && is_scalar( $detail['message'] ) ) {
                    return LogFormatter::error( (string) $detail['message'], $code );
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
        }
        return LogFormatter::error( $raw, $code );
    }

    private static function response_reason_code( $json ): string {
        if ( ! is_array( $json ) ) {
            return '';
        }
        $detail = $json['detail'] ?? null;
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

    /** Recognize authoritative license rejections even on legacy plain-text details. */
    private static function license_rejection_code( $json, int $http_status ): string {
        $code = self::response_reason_code( $json );
        if ( in_array( $code, self::LICENSE_REJECTION_CODES, true ) ) {
            return $code;
        }
        if ( ! in_array( $http_status, [ 401, 403, 404 ], true ) || ! is_array( $json ) ) {
            return '';
        }

        $detail = $json['detail'] ?? ( $json['message'] ?? '' );
        if ( is_array( $detail ) && isset( $detail['message'] ) && is_scalar( $detail['message'] ) ) {
            $detail = (string) $detail['message'];
        }
        if ( ! is_scalar( $detail ) ) {
            return '';
        }
        $detail = strtolower( trim( (string) $detail ) );
        $exact = [
            'license inactive'       => 'license_inactive',
            'active license required'=> 'license_inactive',
            'license expired'        => 'license_expired',
            'license revoked'        => 'license_revoked',
            'license not found'      => 'license_not_found',
            'license/domain not found' => 'license_not_found',
            'domain mismatch'        => 'domain_mismatch',
        ];
        return $exact[ $detail ] ?? '';
    }

    /**
     * @return array{ok:bool, status:int, body:array|null, error:string, reason_code?:string, retry_after_seconds?:int}
     */
    private function post( string $path, array $body, float $timeout = 8.0, array $headers = [], bool $signed = true ): array {
        if ( ! $this->breaker->allow() ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => LogFormatter::error( 'breaker_open' ) ];
        }
        $encoded = wp_json_encode( $body );
        if ( ! is_string( $encoded ) ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => 'ساخت درخواست نبض ناموفق بود.' ];
        }
        if ( $signed ) {
            $signed_headers = InstallationIdentity::signed_headers( 'POST', $path, $encoded );
            if ( is_wp_error( $signed_headers ) ) {
                return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => $signed_headers->get_error_message() ];
            }
            $headers = array_merge( $headers, $signed_headers );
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
        if ( $signed ) {
            $license_rejection = self::license_rejection_code( $json, $code );
            if ( in_array( $license_rejection, [ 'license_inactive', 'license_expired' ], true ) ) {
                $this->deactivate_license( $result['error'] ?: $license_rejection, $license_rejection === 'license_expired' ? 'expired' : 'inactive' );
            } elseif ( $license_rejection !== '' ) {
                $clear_identity = in_array( $license_rejection, [
                    'license_revoked',
                    'license_not_found',
                    'domain_mismatch',
                    'installation_revoked',
                    'installation_mismatch',
                    'installation_not_found',
                    'installation_token_invalid',
                ], true );
                $this->invalidate_license( $result['error'] ?: $license_rejection, $clear_identity );
            }
        }
        return $result;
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

    public function validate_license( string $license_key, string $domain ): array {
        $body = [
            'license_key'    => $license_key,
            'domain'         => $domain,
            'plugin_version' => defined( 'NABZ_VERSION' ) ? NABZ_VERSION : null,
            'wp_version'     => get_bloginfo( 'version' ),
            'woo_version'    => defined( 'WC_VERSION' ) ? WC_VERSION : null,
        ];
        return $this->post( '/api/v1/plugin/license/validate', $body, 8.0, [], false );
    }

    /** Bind the raw license key once and replace it with an installation token. */
    public function bind_installation( string $license_key, string $domain ): array {
        $identity = InstallationIdentity::ensure();
        if ( is_wp_error( $identity ) ) {
            return [ 'ok' => false, 'status' => 0, 'body' => null, 'error' => $identity->get_error_message() ];
        }
        $resp = $this->post( '/api/v1/plugin/installations/bind', [
            'license_key'     => $license_key,
            'domain'          => $domain,
            'installation_id' => $identity['installation_id'],
            'public_key'      => $identity['public_key'],
            'plugin_version'  => defined( 'NABZ_VERSION' ) ? NABZ_VERSION : null,
            'wp_version'      => get_bloginfo( 'version' ),
            'woo_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : null,
        ], 12.0, [], false );
        if ( ! $resp['ok'] || ! is_array( $resp['body'] ?? null ) ) {
            return $resp;
        }
        $token = trim( (string) ( $resp['body']['installation_token'] ?? '' ) );
        if ( $token === '' ) {
            return [ 'ok' => false, 'status' => 502, 'body' => null, 'error' => 'سرور توکن امن نصب را برنگرداند.' ];
        }
        Options::update( array_merge( self::license_state_from( $resp['body'] ), [
            'license_key'            => '',
            'license_hint'           => (string) ( $resp['body']['license_hint'] ?? '' ),
            'installation_token'     => $token,
            'backend_connected'      => true,
            'last_sync'              => time(),
            'last_license_check'     => time(),
            'last_sync_error'        => '',
            'last_heartbeat_attempt' => 0,
        ] ) );
        return $resp;
    }

    /**
     * Send one provider-agnostic event. The backend resolves message_type to a
     * database-owned message definition and selects its declared parameters.
     * The plugin never submits provider IDs, titles, bodies or token slots.
     *
     * @param array<string,string> $parameters
     */
    public function send_event( string $message_type, string $customer_number, array $parameters, string $channel = 'sms', string $idempotency_key = '' ): array {
        if ( ! $this->is_v1() ) {
            return self::unsupported( 'ارسال متمرکز پیامک؛ بک‌اند قدیمی باید به نسخه v1 ارتقا پیدا کند' );
        }
        if ( $idempotency_key === '' ) {
            $idempotency_key = substr( hash( 'sha256', wp_json_encode( [
                Options::get( 'installation_id', '' ),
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
            'license_key'    => (string) Options::get( 'installation_token', '' ),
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
            array_merge( $this->license_payload(), $filters )
        );
    }

    /**
     * Exact server-owned Pattern copy for the message types entitled to this
     * license. WordPress may preview these values but never stores or edits a
     * local template; provider IDs intentionally never cross this boundary.
     */
    public function message_previews(): array {
        if ( ! $this->is_v1() ) {
            return self::unsupported( 'پیش‌نمایش متن متمرکز پیامک' );
        }

        $cache_key = 'nabz_message_previews_' . md5( implode( '|', [
            self::configured_api_base(),
            (string) Options::get( 'installation_id', '' ),
            self::current_domain(),
        ] ) );
        $cached = get_transient( $cache_key );
        if ( is_array( $cached ) ) {
            return [ 'ok' => true, 'status' => 200, 'body' => $cached, 'error' => '' ];
        }

        $resp = $this->post( '/api/v1/plugin/message-previews', $this->license_payload() );
        if ( $resp['ok'] && is_array( $resp['body'] ?? null ) ) {
            set_transient( $cache_key, $resp['body'], 5 * MINUTE_IN_SECONDS );
        }
        return $resp;
    }

    /** Refresh cached license/state into options. Called daily and on demand. */
    public function refresh_license(): array {
        if ( (string) Options::get( 'installation_token', '' ) === '' ) {
            return [ 'ok' => false, 'error' => 'no_license' ];
        }
        return $this->announce();
    }

    /**
     * Map an authoritative license body (either contract) onto the options that
     * gate the plugin. v1 bills a rial wallet while the legacy backend counted
     * messages, so the two balances are stored under separate keys — never
     * collapsed into one number that the UI would mislabel.
     *
     * @return array<string,mixed>
     */
    private static function license_state_from( array $body ): array {
        $state = [
            'license_active'       => (bool) ( $body['is_active'] ?? false ),
            'active_message_types' => (array) ( $body['active_message_types'] ?? [] ),
            'active_channels'      => (array) ( $body['active_channels'] ?? [ 'sms' ] ),
            'site_name'            => (string) ( $body['site_name'] ?? '' ),
        ];
        if ( array_key_exists( 'wallet_balance_irr', $body ) ) {
            $state['wallet_balance_irr'] = (int) $body['wallet_balance_irr'];
        }
        if ( array_key_exists( 'sms_credit_balance', $body ) ) {
            $state['sms_credit_balance'] = (int) $body['sms_credit_balance'];
        }
        foreach ( [ 'status' => 'license_status', 'expires_at' => 'license_expires_at', 'grace_until' => 'license_grace_until' ] as $from => $to ) {
            if ( array_key_exists( $from, $body ) ) {
                $state[ $to ] = (string) ( $body[ $from ] ?? '' );
            }
        }
        return $state;
    }

    /**
     * Announce this site to the backend: registers the REST callback URL (so the
     * backend can remotely activate/deactivate the license) and reports liveness +
     * version telemetry. The response carries the current license state, so this
     * doubles as a license refresh and a heartbeat.
     *
     * Side effects on success: caches license state, marks `backend_connected`,
     * stamps `last_sync`, and clears/records `last_sync_error`.
     */
    public function announce(): array {
        $key    = (string) Options::get( 'installation_token', '' );
        $domain = self::current_domain();
        if ( $key === '' ) {
            Options::update( [ 'backend_connected' => false, 'last_sync_error' => 'no_license' ] );
            return [ 'ok' => false, 'error' => 'no_license' ];
        }
        $announce = [
            'license_key'     => $key,
            'domain'          => $domain,
            'plugin_version'  => defined( 'NABZ_VERSION' ) ? NABZ_VERSION : '',
            'wp_version'      => get_bloginfo( 'version' ),
            'woo_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : null,
            // Full list of enabled event hooks — backend replaces its copy.
            'active_triggers' => Options::active_triggers(),
        ];
        $v1_announce  = $announce;

        $resp = $this->post( '/api/v1/plugin/announce', $v1_announce );

        if ( $resp['ok'] && is_array( $resp['body'] ) ) {
            // Success — mirror the backend's authoritative license state. A site that
            // exists but is switched off comes back with is_active=false; we keep the
            // license_key (it can be re-activated remotely or by topping up), the
            // gate just makes the plugin inert until then.
            Options::update( array_merge( self::license_state_from( $resp['body'] ), [
                'latest_plugin_version' => (string) ( $resp['body']['latest_plugin_version'] ?? Options::get( 'latest_plugin_version', '' ) ),
                'api_flavor'            => $this->flavor(),
                'backend_connected'     => true,
                'last_sync'             => time(),
                'last_license_check'     => time(),
                'last_sync_error'       => '',
            ] ) );
            return $resp;
        }

        if ( (string) Options::get( 'installation_token', '' ) !== '' ) {
            // Transient/infrastructure error (network down, circuit breaker open,
            // 5xx). A blip must not take the site offline, so keep the last known
            // license state and only record the failure.
            Options::update( [
                'backend_connected' => false,
                'last_sync_error'   => (string) ( $resp['error'] ?: 'unknown_error' ),
            ] );
        }
        return $resp;
    }

    /**
     * Disable all paid/outbound behavior while retaining the installation token
     * so an expired or temporarily inactive license can be reactivated remotely.
     */
    public function deactivate_license( string $reason, string $status = 'inactive' ): void {
        $preview_cache = 'nabz_message_previews_' . md5( implode( '|', [
            self::configured_api_base(),
            (string) Options::get( 'installation_id', '' ),
            self::current_domain(),
        ] ) );
        Options::update( [
            'license_active'       => false,
            'active_message_types' => [],
            'active_channels'      => [ 'sms' ],
            'license_status'       => sanitize_key( $status ) ?: 'inactive',
            'backend_connected'    => true,
            'last_license_check'   => time(),
            'last_sync_error'      => $reason,
        ] );
        delete_transient( $preview_cache );
        ( new JobManager() )->retire_for_inactive_license( $reason );
        Logger::warn( 'license', 'لایسنس توسط سرور نبض غیرفعال شد: ' . $reason );
    }

    /**
     * The backend rejected this license (HTTP 404 — license/domain not found).
     * Deactivate it and wipe the installation token plus cached subscription
     * state so outbound messaging and Premium fail closed. Local analysis
     * remains available. The keypair is retained
     * for an inactive license, but is cleared when the installation itself was
     * revoked/mismatched and must be replaced from the account panel. Safe to
     * call repeatedly.
     */
    public function invalidate_license( string $reason, bool $clear_identity = false ): void {
        $preview_cache = 'nabz_message_previews_' . md5( implode( '|', [
            self::API_BASE,
            (string) Options::get( 'installation_id', '' ),
            self::current_domain(),
        ] ) );
        Options::update( [
            'license_active'       => false,
            'license_key'          => '',
            'installation_token'   => '',
            'license_hint'         => '',
            'active_message_types' => [],
            'sms_credit_balance'   => 0,
            'wallet_balance_irr'   => 0,
            'site_name'            => '',
            'license_status'       => 'inactive',
            'license_expires_at'   => '',
            'license_grace_until'  => '',
            'backend_connected'    => false,
            'last_sync_error'      => $reason,
        ] );
        InstallationIdentity::clear_binding( $clear_identity );
        delete_transient( 'nabz_latest_version' );
        delete_transient( $preview_cache );
        ( new JobManager() )->retire_for_inactive_license( $reason );
        Logger::warn( 'license', 'لایسنس توسط سرور نبض غیرفعال شد: ' . $reason );
    }

}
