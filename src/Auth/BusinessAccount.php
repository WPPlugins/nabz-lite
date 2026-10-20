<?php
namespace Nabz\Auth;

defined( 'ABSPATH' ) || exit;

use Nabz\Api\Client;
use Nabz\Jobs\JobManager;
use Nabz\Container;
use Nabz\Product\Features;
use Nabz\Settings\Options;
use Nabz\Support\LogFormatter;

/**
 * Admin-side connection to the central Nabz account.
 *
 * OTP authenticates the delivery-wallet owner; product licensing is external.
 */
final class BusinessAccount {
    private Client $client;

    public function __construct( Container $container ) {
        $this->client = $container->get( Client::class );
    }

    public function register(): void {
        add_action( 'wp_ajax_nbz_account_request_otp', [ $this, 'ajax_request_otp' ] );
        add_action( 'wp_ajax_nbz_account_verify_otp',  [ $this, 'ajax_verify_otp' ] );
        add_action( 'wp_ajax_nbz_account_context',     [ $this, 'ajax_context' ] );
        add_action( 'wp_ajax_nbz_account_checkout_options', [ $this, 'ajax_checkout_options' ] );
        add_action( 'wp_ajax_nbz_account_create_invoice',  [ $this, 'ajax_create_invoice' ] );
        add_action( 'wp_ajax_nbz_account_logout',       [ $this, 'ajax_logout' ] );
    }

    /** @return array<string,mixed> */
    public static function state(): array {
        $phone = trim( (string) Options::get( 'account_phone', '' ) );
        $display_phone = preg_replace( '/^(?:\+98|0098|98)(9[0-9]{9})$/D', '0$1', $phone );
        $last_error = (string) ( Options::get( 'account_last_error', '' ) ?: Options::get( 'last_sync_error', '' ) );
        return [
            'authenticated' => self::portal_authenticated() || Options::account_connected(),
            'reauth_required' => Options::account_connected() && ! self::portal_authenticated(),
            'phone'         => $phone,
            'phone_display' => $display_phone,
            'phone_masked'   => self::mask_phone( $phone ),
            'user_id'       => (int) Options::get( 'account_user_id', 0 ),
            'balance_irr'   => max( 0, (int) Options::get( 'wallet_balance_irr', 0 ) ),
            'premium_active' => Features::premium_active(),
            'delivery_connected' => Options::delivery_connected(),
            'backend_connected' => (bool) Options::get( 'backend_connected', false ),
            'last_sync'     => (int) Options::get( 'account_last_sync', 0 ),
            'last_error'    => $last_error !== '' ? LogFormatter::error( $last_error ) : '',

        ];
    }

    public static function nonce(): string {
        return wp_create_nonce( 'nbz_account_auth' );
    }

    public static function is_authenticated(): bool {
        $state = self::state();
        return ! empty( $state['authenticated'] );
    }

    private static function portal_authenticated(): bool {
        return trim( (string) Options::get( 'account_phone', '' ) ) !== ''
            && trim( (string) Options::get( 'account_session_cookie', '' ) ) !== ''
            && trim( (string) Options::get( 'account_csrf_token', '' ) ) !== '';
    }

    /** A portal 401 is not revocation of the separately authenticated site credential. */
    private static function expire_portal_session(): void {
        Options::update( [ 'account_session_cookie' => '', 'account_csrf_token' => '' ] );
    }

    private static function require_portal_login(): void {
        wp_send_json_error( [
            'code' => 'account_reauth_required',
            'msg' => Options::account_connected()
                ? 'برای شارژ کیف پول دوباره کد تأیید را وارد کنید. اتصال ارسال پیام تغییری نکرده است.'
                : 'ابتدا با کد تأیید وارد حساب نبض شوید.',
            'state' => self::state(),
        ], 401 );
    }

    public function ajax_request_otp(): void {
        $this->authorize_ajax();
        $mobile = self::normalize_mobile( $_POST['mobile'] ?? '' );
        if ( $mobile === '' ) {
            wp_send_json_error( [ 'msg' => 'شماره موبایل معتبر نیست.', 'code' => 'invalid_mobile' ], 422 );
        }
        $response = $this->client->account_request_otp( $mobile );
        if ( empty( $response['ok'] ) || ! is_array( $response['body'] ?? null ) ) {
            $retry_after = max( 0, (int) ( $response['retry_after_seconds'] ?? 0 ) );
            wp_send_json_error( [
                'msg'         => $retry_after > 0 ? 'درخواست کد موقتاً محدود شده است. پس از پایان زمان انتظار دوباره تلاش کنید.' : $this->provider_error( $response, 'ارسال کد تأیید از nabz.business ناموفق بود.' ),
                'code'        => $retry_after > 0 ? 'rate_limited' : 'otp_request_failed',
                'retry_after' => $retry_after,
            ], $this->http_status( $response ) );
        }
        $challenge = trim( (string) ( $response['body']['challenge_id'] ?? '' ) );
        if ( $challenge === '' ) {
            wp_send_json_error( [ 'msg' => 'پاسخ سرویس OTP کامل نیست.', 'code' => 'invalid_provider_response' ], 502 );
        }
        $sent = ! array_key_exists( 'sent', $response['body'] ) || ! empty( $response['body']['sent'] );
        wp_send_json_success( [
            'challenge_id' => $challenge,
            'sent'         => $sent,
            'retry_after'  => max( 1, (int) ( $response['body']['cooldown_seconds'] ?? 60 ) ),
            'msg'          => $sent
                ? 'کد تأیید برای شما پیامک شد.'
                : 'کد قبلی هنوز معتبر است؛ همان کد را وارد کنید.',
        ] );
    }

    public function ajax_verify_otp(): void {
        $this->authorize_ajax();
        $mobile = self::normalize_mobile( $_POST['mobile'] ?? '' );
        $challenge = isset( $_POST['challenge_id'] )
            ? sanitize_text_field( wp_unslash( $_POST['challenge_id'] ) )
            : '';
        $code = isset( $_POST['code'] )
            ? preg_replace( '/\D+/', '', (string) wp_unslash( $_POST['code'] ) )
            : '';
        if ( $mobile === '' || $challenge === '' || ! preg_match( '/^[0-9]{6}$/D', $code ) ) {
            wp_send_json_error( [ 'msg' => 'شناسهٔ درخواست و کد تأیید لازم است.', 'code' => 'invalid_otp' ], 422 );
        }
        $response = $this->client->account_verify_otp( $challenge, $code );
        $cookies  = is_array( $response['set_cookies'] ?? null ) ? $response['set_cookies'] : [];
        $session  = trim( (string) ( $cookies['nabz_session'] ?? '' ) );
        $csrf     = trim( (string) ( $cookies['nabz_csrf'] ?? '' ) );
        if ( empty( $response['ok'] ) || $session === '' || $csrf === '' ) {
            $status = (int) ( $response['status'] ?? 0 );
            $message = $this->provider_error( $response, 'تأیید کد ممکن نشد؛ دوباره تلاش کنید.' );
            if ( in_array( $status, [ 400, 422 ], true ) ) {
                $message = 'کد تأیید نامعتبر یا منقضی شده است.';
            } elseif ( $status === 429 ) {
                $message = 'تعداد تلاش‌های تأیید بیش از حد مجاز است؛ کمی بعد دوباره تلاش کنید.';
            }
            wp_send_json_error( [
                'msg'  => $message,
                'code' => 'otp_verify_failed',
            ], $this->http_status( $response ) );
        }

        $user_id = (int) ( $response['body']['user_id'] ?? 0 );
        $bound_account = (int) Options::get( 'installation_account_id', Options::get( 'account_user_id', 0 ) );
        if ( $bound_account > 0 && $bound_account !== $user_id ) {
            $this->client->disconnect( 'حساب کیف پول تغییر کرد.' );
        }
        Options::update( [
            'account_session_cookie' => $session,
            'account_csrf_token'     => $csrf,
            'account_user_id'        => $user_id,
            'account_phone'          => $mobile,
            'account_last_error'     => '',
        ] );
        $context = $this->sync_context();
        if ( ! $context['ok'] && (int) $context['status'] === 401 ) {
            wp_send_json_error( [
                'msg'  => 'نشست حساب از سرور دریافت نشد؛ لطفاً دوباره تلاش کنید.',
                'code' => 'session_not_issued',
            ], 502 );
        }
        $state   = self::state();
        if ( ! $context['ok'] && $context['status'] >= 500 ) {
            // The account session is valid even if the optional site context
            // call is temporarily unavailable. Keep the session and expose a
            // retry action rather than forcing another OTP.
            $state['last_error'] = 'حساب وارد شد، اما وضعیت سایت فعلاً قابل دریافت نیست.';
        }
        wp_send_json_success( [ 'state' => $state, 'msg' => 'ورود به حساب نبض موفق بود.' ] );
    }

    public function ajax_context(): void {
        $this->authorize_ajax();
        if ( ! self::is_authenticated() ) {
            wp_send_json_error( [ 'msg' => 'ابتدا با شماره موبایل وارد شوید.', 'code' => 'not_authenticated' ], 401 );
        }
        $response = $this->sync_context();
        if ( ! $response['ok'] ) {
            wp_send_json_error( [
                'msg'  => $this->provider_error( $response, 'خواندن وضعیت حساب از nabz.business ناموفق بود.' ),
                'code' => 'context_failed',
                'state' => self::state(),
            ], $this->http_status( $response ) );
        }
        wp_send_json_success( [ 'state' => self::state() ] );
    }

    public function ajax_checkout_options(): void {
        $this->authorize_ajax();
        if ( ! self::portal_authenticated() ) {
            self::require_portal_login();
        }
        $response = $this->client->account_checkout_options(
            (string) Options::get( 'account_session_cookie', '' ),
            (string) Options::get( 'account_csrf_token', '' )
        );
        if ( ! $response['ok'] || ! is_array( $response['body'] ?? null ) ) {
            if ( (int) ( $response['status'] ?? 0 ) === 401 ) {
                self::expire_portal_session();
                self::require_portal_login();
            }
            wp_send_json_error( [ 'msg' => $this->provider_error( $response, 'دریافت گزینه‌های خرید ممکن نشد.' ) ], $this->http_status( $response ) );
        }
        wp_send_json_success( $response['body'] );
    }

    public function ajax_create_invoice(): void {
        $this->authorize_ajax();
        if ( ! self::portal_authenticated() ) {
            self::require_portal_login();
        }
        $kind = isset( $_POST['kind'] ) ? sanitize_key( (string) wp_unslash( $_POST['kind'] ) ) : '';
        $amount_raw = isset( $_POST['amount_irr'] ) ? (string) wp_unslash( $_POST['amount_irr'] ) : '';
        $amount = (int) $amount_raw;
        if ( $kind !== 'sms_credit' || ! preg_match( '/^[0-9]+$/D', $amount_raw ) || $amount < 100000 || (string) $amount !== ltrim( $amount_raw, '0' ) ) {
            wp_send_json_error( [ 'msg' => 'نوع خرید یا مبلغ معتبر نیست.' ], 422 );
        }
        $purchase = [
            'kind' => 'sms_credit',
            'amount_irr' => $amount,
            'idempotency_key' => 'wp-plugin:' . wp_generate_uuid4(),
        ];
        $request_id = isset( $_POST['request_id'] ) ? (string) wp_unslash( $_POST['request_id'] ) : '';
        if ( $request_id !== '' ) {
            if ( ! preg_match( '/^[a-f0-9-]{36}$/D', $request_id ) ) {
                wp_send_json_error( [ 'msg' => 'شناسه درخواست معتبر نیست.' ], 422 );
            }
            $purchase['idempotency_key'] = 'wp-plugin:' . $request_id;
        }
        $response = $this->client->account_create_invoice(
            (string) Options::get( 'account_session_cookie', '' ),
            (string) Options::get( 'account_csrf_token', '' ),
            $purchase
        );
        if ( ! $response['ok'] || ! is_array( $response['body'] ?? null ) ) {
            if ( (int) ( $response['status'] ?? 0 ) === 401 ) {
                self::expire_portal_session();
                self::require_portal_login();
            }
            wp_send_json_error( [ 'msg' => $this->provider_error( $response, 'ساخت فاکتور ممکن نشد.' ) ], $this->http_status( $response ) );
        }
        $url = (string) ( $response['body']['invoice_url'] ?? '' );
        if ( ! Client::trusted_invoice_url( $url ) ) {
            wp_send_json_error( [ 'msg' => 'آدرس فاکتور معتبر نیست.' ], 502 );
        }
        wp_send_json_success( [
            'invoice_url' => $url,
            'reference' => (string) ( $response['body']['reference'] ?? '' ),
        ] );
    }

    /** Refresh the account, wallet and connection state for the manual sync action. */
    public function refresh_context(): array {
        if ( ! self::is_authenticated() ) {
            return [ 'ok' => false, 'status' => 401, 'body' => null, 'error' => 'not_authenticated' ];
        }
        return $this->sync_context();
    }

    public function ajax_logout(): void {
        $this->authorize_ajax();
        $session = (string) Options::get( 'account_session_cookie', '' );
        $csrf    = (string) Options::get( 'account_csrf_token', '' );
        if ( $session !== '' && $csrf !== '' ) {
            $this->client->account_logout( $session, $csrf );
        }
        self::clear();
        wp_send_json_success( [ 'state' => self::state(), 'msg' => 'از حساب نبض خارج شدید.' ] );
    }

    public static function clear(): void {
        ( new JobManager() )->retire_for_disconnected_account( 'خروج از حساب یا پایان نشست.' );
        Options::set( 'installation_token', '' );
        Options::update( [
            'backend_connected'      => false,
            'account_session_cookie' => '',
            'account_csrf_token'     => '',
            'account_user_id'        => 0,
            'account_phone'          => '',
            'wallet_balance_irr'     => 0,
            'account_last_sync'      => 0,
            'account_last_error'     => '',
        ] );
    }

    /** @return array{ok:bool,status:int,body:array|null,error:string} */
    private function sync_context(): array {
        $session = trim( (string) Options::get( 'account_session_cookie', '' ) );
        $csrf    = trim( (string) Options::get( 'account_csrf_token', '' ) );
        if ( $session === '' || $csrf === '' ) {
            if ( Options::account_connected() ) {
                return $this->sync_connection();
            }
            return [ 'ok' => false, 'status' => 401, 'body' => null, 'error' => 'not_authenticated' ];
        }
        $response = $this->client->account_context( $session, $csrf );
        if ( ! $response['ok'] || ! is_array( $response['body'] ?? null ) ) {
            if ( (int) ( $response['status'] ?? 0 ) === 401 ) {
                self::expire_portal_session();
                if ( Options::account_connected() ) {
                    return $this->sync_connection();
                }
            }
            Options::set( 'account_last_error', (string) ( $response['error'] ?? 'context_failed' ) );
            if ( ! Options::delivery_connected() ) {
                Options::set( 'last_sync_error', (string) ( $response['error'] ?? 'context_failed' ) );
            }
            return $response;
        }
        $body        = $response['body'];
        $token = trim( (string) ( $body['connection_token'] ?? $body['installation_token'] ?? '' ) );
        if ( $token === '' && ! array_key_exists( 'connection_token', $body ) ) {
            $token = (string) Options::get( 'installation_token', '' );
        }
        $connected = strlen( $token ) >= 8;
        if ( ! $connected && (string) Options::get( 'installation_token', '' ) !== '' ) {
            $this->client->disconnect( 'اتصال حساب از سرور تأیید نشد.' );
        }
        Options::update( [
            'account_user_id'          => (int) ( $body['account_id'] ?? Options::get( 'account_user_id', 0 ) ),
            'account_phone'            => (string) ( $body['phone'] ?? Options::get( 'account_phone', '' ) ),
            'wallet_balance_irr'       => max( 0, (int) ( $body['wallet_balance_irr'] ?? 0 ) ),
            'account_last_sync'        => time(),
            'account_last_error'       => '',
            'api_flavor'               => Client::FLAVOR_V1,
        ] );
        if ( ! $connected ) {
            $error = (string) ( $body['installation_error'] ?? 'account_connection_unavailable' );
            $error = $error !== '' ? $error : 'account_connection_unavailable';
            Options::update( [ 'backend_connected' => false, 'account_last_error' => $error, 'last_sync_error' => $error ] );
            // A wallet snapshot alone does not establish delivery connectivity.
            return [ 'ok' => false, 'status' => 503, 'body' => $body, 'error' => $error ];
        }
        if ( $token !== '' ) {
            Options::update( [
                'installation_token' => $token,
                'installation_account_id' => (int) ( $body['account_id'] ?? 0 ),
            ] );
            // Populate delivery permissions, balance and callback telemetry
            // immediately so the first OTP connection can send right away.
            $announcement = $this->client->announce();
            if ( empty( $announcement['ok'] ) ) {
                Options::set( 'account_last_error', (string) ( $announcement['error'] ?? 'context_failed' ) );
                return $announcement;
            }
        }
        return $response;
    }

    /** Check the existing site token with the API; never create or renew a portal session. */
    private function sync_connection(): array {
        $response = array_merge( [ 'status' => 0, 'body' => null, 'error' => '' ], $this->client->announce() );
        Options::set( 'account_last_error', empty( $response['ok'] ) ? (string) ( $response['error'] ?? 'context_failed' ) : '' );
        if ( ! empty( $response['ok'] ) ) {
            Options::set( 'account_last_sync', time() );
        }
        return $response;
    }

    private function authorize_ajax(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'msg' => 'دسترسی مجاز نیست.', 'code' => 'forbidden' ], 403 );
        }
        check_ajax_referer( 'nbz_account_auth', '_wpnonce' );
    }

    /** @param array<string,mixed> $response */
    private function http_status( array $response ): int {
        $status = (int) ( $response['status'] ?? 0 );
        return $status >= 400 && $status <= 599 ? $status : 502;
    }

    /** @param array<string,mixed> $response */
    private function provider_error( array $response, string $fallback ): string {
        $error = trim( (string) ( $response['error'] ?? '' ) );
        return $error !== '' ? LogFormatter::error( $error, (int) ( $response['status'] ?? 0 ) ) : $fallback;
    }

    private static function mask_phone( string $phone ): string {
        $digits = preg_replace( '/\D+/', '', $phone );
        if ( strlen( $digits ) < 7 ) {
            return $phone;
        }
        return '+' . substr( $digits, 0, 2 ) . '***' . substr( $digits, -4 );
    }

    private static function normalize_mobile( $value ): string {
        $raw = trim( (string) $value );
        $raw = strtr( $raw, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ] );
        $digits = preg_replace( '/[^0-9+]/', '', $raw );
        if ( strpos( $digits, '0098' ) === 0 ) {
            $digits = '+' . substr( $digits, 2 );
        } elseif ( strpos( $digits, '98' ) === 0 ) {
            $digits = '+' . $digits;
        } elseif ( strpos( $digits, '0' ) === 0 ) {
            $digits = '+98' . substr( $digits, 1 );
        }
        return preg_match( '/^\+989[0-9]{9}$/D', $digits ) ? $digits : '';
    }
}
