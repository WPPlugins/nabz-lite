<?php
namespace Nabz\Auth;

defined( 'ABSPATH' ) || exit;

use Nabz\Container;
use Nabz\Settings\Options;
use Nabz\Support\Logger;
use Nabz\Api\Client;

/**
 * ورود/ثبت‌نام OTP در صفحه پرداخت — بدون رفرش صفحه.
 *
 * Journey:
 *  1. مهمان فرم پرداخت را پر می‌کند و «ثبت سفارش» می‌زند. JS رویداد
 *     checkout_place_order ووکامرس را قطع می‌کند، شماره billing_phone را
 *     می‌خواند و مودال OTP را باز می‌کند (کد همان لحظه پیامک می‌شود).
 *  2. کاربر کد را وارد می‌کند → AJAX تأیید؛ سرور لاگین *نمی‌کند* (تا nonce
 *     مهمان معتبر بماند) و یک توکن اثبات کوتاه‌عمر برمی‌گرداند.
 *  3. JS توکن را به‌صورت hidden به فرم تزریق کرده، اورلی
 *     «در حال انتقال به درگاه پرداخت…» را نشان می‌دهد و دوباره ثبت سفارش را
 *     می‌زند — این بار به‌عنوان مهمان با nonce معتبر.
 *  4. سمت سرور روی woocommerce_checkout_process توکن بررسی می‌شود، کاربر
 *     پیدا/ساخته می‌شود، سفارش از طریق فیلتر woocommerce_checkout_customer_id
 *     به او منتسب می‌شود و پس از ایجاد سفارش کوکی ورود ست می‌شود (روی پاسخ
 *     همان AJAX برمی‌گردد). فیلدهای هویتی در پروفایل وردپرس و متادیتای
 *     صورتحساب ذخیره می‌شوند.
 */
class CheckoutOtp {
    private const VERIFIED_PREFIX = 'nabz_chk_';
    private const VERIFIED_TTL    = 10 * MINUTE_IN_SECONDS;
    private const VERIFIED_COOKIE = 'nabz_checkout_proof';
    private Container $c;
    private ?int $resolved_user_id = null;
    private string $resolved_mobile = '';

    public function __construct( Container $c ) {
        $this->c = $c;
    }

    public function register(): void {
        // AJAX (guest checkout only, but logged-in handlers registered for safety)
        add_action( 'wp_ajax_nopriv_nabz_checkout_send',   [ $this, 'ajax_send' ] );
        add_action( 'wp_ajax_nabz_checkout_send',          [ $this, 'ajax_send' ] );
        add_action( 'wp_ajax_nopriv_nabz_checkout_verify', [ $this, 'ajax_verify' ] );
        add_action( 'wp_ajax_nabz_checkout_verify',        [ $this, 'ajax_verify' ] );

        // Frontend assets + modal markup on the checkout page
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'wp_footer',          [ $this, 'maybe_inject_modal' ] );

        // In the cart/checkout-entry modes guests are sent to the configured
        // login page before the selected surface is rendered. Popup mode is
        // gated client-side by SmsLogin, while the checkout hooks below remain
        // the server-side guard.
        add_action( 'template_redirect', [ $this, 'maybe_redirect_login_gate' ], 5 );

        // Nabz owns checkout account creation whenever this feature is active.
        // WooCommerce must not render or process its own account/password form.
        add_filter( 'woocommerce_checkout_fields', [ $this, 'filter_checkout_fields' ], 100 );
        add_filter( 'woocommerce_checkout_registration_enabled', [ $this, 'disable_checkout_registration' ], 100 );
        add_filter( 'woocommerce_checkout_registration_required', [ $this, 'disable_checkout_registration' ], 100 );
        add_filter( 'woocommerce_create_account_default_checked', [ $this, 'disable_checkout_registration' ], 100 );
        add_filter( 'woocommerce_checkout_posted_data', [ $this, 'inject_checkout_account_email' ], 100 );
        add_filter( 'body_class', [ $this, 'checkout_body_classes' ] );

        // Checkout Block keeps billing email inside its client-side customer
        // state even when the contact block is hidden. Replace that value with
        // the authenticated Nabz account email on page load and Store API writes.
        add_action( 'woocommerce_init', [ $this, 'sync_current_customer_email' ], 20 );
        add_action( 'woocommerce_store_api_checkout_update_customer_from_request', [ $this, 'sync_store_api_customer_email' ], 100, 2 );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'sync_store_api_order_email' ], 1, 2 );

        // Order processing: token → user, assignment, login
        add_action( 'woocommerce_after_checkout_validation', [ $this, 'validate_phone_format' ], 10, 2 );
        add_action( 'woocommerce_checkout_process',          [ $this, 'validate_and_resolve' ] );
        add_filter( 'woocommerce_checkout_customer_id',      [ $this, 'filter_customer_id' ] );
        add_action( 'woocommerce_checkout_order_processed',  [ $this, 'login_after_checkout' ] );

        // Checkout Block از Store API استفاده می‌کند و هوک‌های فرم کلاسیک را
        // اجرا نمی‌کند. اثبات OTP از کوکی HttpOnly خوانده و پیش از پرداخت بررسی می‌شود.
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'validate_store_api_checkout' ], 5, 2 );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'resolve_store_api_customer' ], 5 );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'login_after_store_api_checkout' ], 20 );
    }

    private function enabled(): bool {
        $sms_on = (bool) Options::get( 'sms_login_enabled', true );
        $chk_on = (bool) Options::get( 'checkout_otp_enabled', false );
        return $sms_on && $chk_on;
    }

    private function login_timing(): string {
        $timing = sanitize_key( (string) Options::get( 'checkout_otp_login_timing', 'place_order' ) );
        return in_array( $timing, [ 'place_order', 'page_entry', 'cart_entry', 'checkout_entry' ], true ) ? $timing : 'place_order';
    }

    private function login_on_page_entry(): bool {
        return $this->enabled() && in_array( $this->login_timing(), [ 'page_entry', 'cart_entry', 'checkout_entry' ], true );
    }

    /**
     * Remove WooCommerce's native account fields. In entry-gate modes the
     * regular Nabz login has already collected email when the merchant enabled
     * it, so checkout must not ask for it a second time.
     */
    public function filter_checkout_fields( $fields ): array {
        if ( ! is_array( $fields ) || ! $this->enabled() ) {
            return is_array( $fields ) ? $fields : [];
        }

        unset( $fields['account'] );
        if ( $this->login_on_page_entry() && isset( $fields['billing'] ) && is_array( $fields['billing'] ) ) {
            unset( $fields['billing']['billing_email'] );
        }
        return $fields;
    }

    /** Disable WooCommerce account creation; Nabz is the sole owner of it. */
    public function disable_checkout_registration( $enabled ): bool {
        return $this->enabled() ? false : (bool) $enabled;
    }

    /**
     * Classic checkout still needs an internal billing email for the order.
     * It comes from the authenticated account and is never user-editable here.
     */
    public function inject_checkout_account_email( $data ): array {
        if ( ! is_array( $data ) ) {
            $data = [];
        }
        if ( ! $this->enabled() ) {
            return $data;
        }

        // Never trust a stale/custom create-account input. Even in place-order
        // mode CheckoutOtp resolves the customer itself after OTP verification.
        $data['createaccount'] = 0;
        unset( $data['account_username'], $data['account_password'] );
        if ( ! $this->login_on_page_entry() || ! is_user_logged_in() ) {
            return $data;
        }

        $email = $this->current_account_email();
        if ( $email !== '' ) {
            $data['billing_email'] = $email;
        }
        return $data;
    }

    /** CSS scopes for Classic Checkout fallbacks and Checkout Block. */
    public function checkout_body_classes( $classes ): array {
        $classes = is_array( $classes ) ? $classes : [];
        if ( ! $this->enabled() || ! $this->is_checkout_page() ) {
            return $classes;
        }

        $classes[] = 'nabz-checkout-account-managed';
        if ( $this->login_on_page_entry() ) {
            $classes[] = 'nabz-checkout-email-managed';
        }
        return array_values( array_unique( $classes ) );
    }

    /** Seed Checkout Block's initial customer response with the managed email. */
    public function sync_current_customer_email(): void {
        if ( ! $this->login_on_page_entry() || ! is_user_logged_in() || ! function_exists( 'WC' ) ) {
            return;
        }
        $customer = WC()->customer;
        if ( $customer instanceof \WC_Customer ) {
            $email = $this->current_account_email();
            if ( $email !== '' ) {
                $customer->set_billing_email( $email );
            }
        }
    }

    /** Prevent hidden Checkout Block input/state from replacing account email. */
    public function sync_store_api_customer_email( $customer, $request ): void {
        if ( ! $this->login_on_page_entry() || ! is_user_logged_in() || ! $customer instanceof \WC_Customer ) {
            return;
        }
        $email = $this->current_account_email();
        if ( $email !== '' ) {
            $customer->set_billing_email( $email );
        }
    }

    /** Keep the Store API order email aligned with the authenticated account. */
    public function sync_store_api_order_email( $order, $request ): void {
        if ( ! $this->login_on_page_entry() || ! is_user_logged_in() || ! $order instanceof \WC_Order ) {
            return;
        }
        $email = $this->current_account_email();
        if ( $email !== '' ) {
            $order->set_billing_email( $email );
        }
    }

    private function is_cart_page(): bool {
        if ( function_exists( 'is_cart' ) && is_cart() ) {
            return true;
        }
        if ( function_exists( 'wc_get_cart_url' ) && $this->same_request_path( (string) wc_get_cart_url() ) ) {
            return true;
        }
        global $post;
        if ( $post instanceof \WP_Post ) {
            if ( has_shortcode( $post->post_content, 'woocommerce_cart' ) ) {
                return true;
            }
            return function_exists( 'has_block' ) && has_block( 'woocommerce/cart', $post );
        }
        return false;
    }

    private function is_cart_or_checkout_page(): bool {
        return $this->is_cart_page() || $this->is_checkout_page();
    }

    /** Whether the selected entry surface is the current request. */
    private function is_login_gate_page(): bool {
        $timing = $this->login_timing();
        if ( $timing === 'cart_entry' ) {
            return $this->is_cart_page();
        }
        if ( $timing === 'checkout_entry' ) {
            return $this->is_checkout_page();
        }
        if ( $timing === 'page_entry' ) {
            return $this->is_cart_or_checkout_page();
        }
        return false;
    }

    /**
     * Page-display mode has a real login page, so use it as the gate and keep
     * the original cart/checkout URL for the post-login handoff. Popup mode is
     * intentionally left to login.js so the current page never reloads.
     */
    public function maybe_redirect_login_gate(): void {
        if ( ! $this->login_on_page_entry()
            || is_user_logged_in()
            || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
            || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
            || ( defined( 'DOING_CRON' ) && DOING_CRON )
            || get_query_var( 'nabz_login_page' )
            || $this->is_login_route_request()
        ) {
            return;
        }

        // When the merchant chose the cart as the login point, a guest who
        // opens checkout directly must not reach a dead end with only the
        // server-side rejection. Send them to the selected surface first,
        // while carrying the original checkout URL through the cart page so a
        // successful login resumes the action the customer actually chose.
        if ( $this->login_timing() === 'cart_entry' && $this->is_checkout_page() ) {
            $cart_url = function_exists( 'wc_get_cart_url' ) ? (string) wc_get_cart_url() : home_url( '/cart/' );
            $target = $this->current_request_url();
            if ( $target !== '' ) {
                $cart_url = add_query_arg( 'redirect_to', $target, $cart_url );
            }
            wp_safe_redirect( $cart_url );
            exit;
        }

        if ( ! $this->is_login_gate_page() ) {
            return;
        }

        if ( (string) Options::get( 'sms_login_display_mode', 'popup' ) !== 'page' ) {
            return;
        }

        $target = $this->requested_redirect() ?: $this->current_request_url();
        $login_url = add_query_arg( 'redirect_to', $target, SmsLogin::login_url() );
        wp_safe_redirect( $login_url );
        exit;
    }

    private function current_request_url(): string {
        $request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_scalar( $_SERVER['REQUEST_URI'] )
            ? (string) wp_unslash( $_SERVER['REQUEST_URI'] )
            : '/';
        if ( $request_uri === '' || $request_uri[0] !== '/' ) {
            $request_uri = '/';
        }

        // A reverse proxy can normalize REQUEST_URI to `/` even though
        // WordPress has resolved a singular/product query. Use its canonical
        // URL so a checkout-entry handoff also returns to the page it came from.
        $request_path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
        $home_path    = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
        $normalized_path = trim( $request_path, '/' );
        if ( $home_path !== '' ) {
            if ( $normalized_path === $home_path ) {
                $normalized_path = '';
            } elseif ( strpos( $normalized_path, $home_path . '/' ) === 0 ) {
                $normalized_path = substr( $normalized_path, strlen( $home_path ) + 1 );
            }
        }
        $is_front_request = $normalized_path === '';
        $is_front_page    = function_exists( 'is_front_page' ) && is_front_page();
        $is_home_page     = function_exists( 'is_home' ) && is_home();
        if ( $is_front_request && ! $is_front_page && ! $is_home_page ) {
            $canonical = function_exists( 'wp_get_canonical_url' )
                ? (string) wp_get_canonical_url()
                : '';
            if ( $canonical === '' && function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_permalink' ) ) {
                $canonical = (string) get_permalink();
            }
            if ( $canonical !== '' ) {
                return wp_validate_redirect( $canonical, home_url() );
            }
        }

        // REQUEST_URI includes the WordPress home prefix on subdirectory
        // installs. Strip it before passing the path to home_url(), whose
        // argument is relative to that prefix, to avoid `/wp/wp/...` targets.
        if ( $home_path !== '' ) {
            $prefix = '/' . $home_path;
            if ( $request_path === $prefix || strpos( $request_path, $prefix . '/' ) === 0 ) {
                $request_uri = substr( $request_uri, strlen( $prefix ) );
                if ( $request_uri === '' || $request_uri[0] !== '/' ) {
                    $request_uri = '/' . ltrim( $request_uri, '/' );
                }
            }
        }
        return wp_validate_redirect( home_url( $request_uri ), home_url() );
    }

    /** Resolve a previously preserved same-site checkout/cart destination. */
    private function requested_redirect(): string {
        if ( ! isset( $_GET['redirect_to'] ) || ! is_scalar( $_GET['redirect_to'] ) ) {
            return '';
        }
        $raw = esc_url_raw( wp_unslash( (string) $_GET['redirect_to'] ) );
        return $raw !== '' ? wp_validate_redirect( $raw, home_url() ) : '';
    }

    private function is_checkout_page(): bool {
        if ( ! function_exists( 'is_checkout' ) ) {
            return false;
        }
        if ( is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) {
            return false;
        }
        // is_checkout() به page ID در تنظیمات WC وابسته است. اگر صفحه درست
        // تنظیم نشده باشد false برمی‌گردد حتی اگر شورت‌کد/بلاک checkout روی
        // همین صفحه باشد. هر دو روش را چک می‌کنیم.
        if ( is_checkout() ) {
            return true;
        }
        if ( function_exists( 'wc_get_checkout_url' ) && $this->same_request_path( (string) wc_get_checkout_url() ) ) {
            return true;
        }
        global $post;
        if ( ! $post instanceof \WP_Post ) {
            return false;
        }
        if ( has_shortcode( $post->post_content, 'woocommerce_checkout' ) ) {
            return true;
        }
        if ( function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $post ) ) {
            return true;
        }
        return false;
    }

    /** Match a stale-rewrite login URL before it can be mistaken for a gate. */
    private function is_login_route_request(): bool {
        $login_path = (string) wp_parse_url( SmsLogin::login_url(), PHP_URL_PATH );
        $request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_scalar( $_SERVER['REQUEST_URI'] )
            ? (string) wp_unslash( $_SERVER['REQUEST_URI'] )
            : '';
        $request_path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
        if ( $login_path === '' || $request_path === '' ) {
            return false;
        }
        return trim( $login_path, '/' ) === trim( $request_path, '/' );
    }

    /** Compare only same-site URL paths, ignoring query strings/trailing slash. */
    private function same_request_path( string $url ): bool {
        if ( $url === '' ) {
            return false;
        }
        $request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_scalar( $_SERVER['REQUEST_URI'] )
            ? (string) wp_unslash( $_SERVER['REQUEST_URI'] )
            : '';
        $request_path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
        $target_path  = (string) wp_parse_url( $url, PHP_URL_PATH );
        if ( $request_path === '' || $target_path === '' ) {
            return false;
        }

        $home_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
        $request_path = trim( $request_path, '/' );
        $target_path  = trim( $target_path, '/' );

        // WooCommerce may return the site root when a cart/checkout page ID
        // is unset. A root URL is not enough evidence to classify the current
        // request as a commerce surface; is_cart()/is_checkout() and the
        // shortcode/block checks are the authoritative fallbacks.
        if ( $target_path === '' || ( $home_path !== '' && $target_path === $home_path ) ) {
            return false;
        }
        if ( $home_path !== '' ) {
            $prefix = $home_path . '/';
            if ( $request_path === $home_path ) {
                $request_path = '';
            } elseif ( strpos( $request_path, $prefix ) === 0 ) {
                $request_path = substr( $request_path, strlen( $prefix ) );
            }
            if ( $target_path === $home_path ) {
                $target_path = '';
            } elseif ( strpos( $target_path, $prefix ) === 0 ) {
                $target_path = substr( $target_path, strlen( $prefix ) );
            }
        }

        return trim( $request_path, '/' ) === trim( $target_path, '/' );
    }

    /* ============================================================
     * Assets + markup
     * ============================================================ */

    public function enqueue_assets(): void {
        $sms_on = (bool) Options::get( 'sms_login_enabled', true );
        $chk_on = (bool) Options::get( 'checkout_otp_enabled', false );

        // The page-entry flow uses the regular SmsLogin assets/modal. Keep the
        // checkout OTP bundle exclusive to the original place-order journey.
        if ( ! $sms_on || ! $chk_on || $this->login_timing() !== 'place_order' ) {
            return;
        }

        // اسکریپت در همه صفحات لود می‌شود؛ JS خودش وجود فرم checkout را چک می‌کند.
        $logged = is_user_logged_in();

        $premium_assets = defined( 'NABZ_PREMIUM_PATH' )
            && defined( 'NABZ_PREMIUM_URL' )
            && is_readable( NABZ_PREMIUM_PATH . 'assets/css/checkout-otp.css' )
            && is_readable( NABZ_PREMIUM_PATH . 'assets/js/checkout-otp.js' );
        $asset_path = $premium_assets ? NABZ_PREMIUM_PATH : NABZ_PATH;
        $asset_url  = $premium_assets ? NABZ_PREMIUM_URL : NABZ_URL;
        $css_file   = $asset_path . 'assets/css/checkout-otp.css';
        $js_file    = $asset_path . 'assets/js/checkout-otp.js';
        $css_ver  = is_readable( $css_file ) ? (string) filemtime( $css_file ) : NABZ_VERSION;
        $js_ver   = is_readable( $js_file ) ? (string) filemtime( $js_file ) : NABZ_VERSION;
        wp_enqueue_style( 'nabz-toast', $asset_url . 'assets/css/toast.css', [], (string) filemtime( $asset_path . 'assets/css/toast.css' ) );
        wp_enqueue_script( 'nabz-toast', $asset_url . 'assets/js/toast.js', [], (string) filemtime( $asset_path . 'assets/js/toast.js' ), true );
        wp_enqueue_style( 'nabz-checkout-otp', $asset_url . 'assets/css/checkout-otp.css', [ 'nabz-toast' ], $css_ver );
        $deps = [ 'jquery', 'nabz-toast' ];
        if ( wp_script_is( 'wc-checkout', 'registered' ) ) {
            $deps[] = 'wc-checkout';
        }
        // برای Checkout Block باید state رسمی ووکامرس را ادامه/پایش کنیم؛
        // تکیه بر click مصنوعی دکمه React ممکن است سفارش را اصلاً submit نکند.
        foreach ( [ 'wp-data', 'wc-blocks-data-store', 'wc-blocks-checkout-events' ] as $block_dependency ) {
            if ( wp_script_is( $block_dependency, 'registered' ) ) {
                $deps[] = $block_dependency;
            }
        }
        wp_enqueue_script( 'nabz-checkout-otp', $asset_url . 'assets/js/checkout-otp.js', $deps, $js_ver, true );

        // مخفی‌کردن لودر blockUI ووکامرس در صفحه پرداخت (المان می‌ماند تا
        // دابل‌کلیک را بلاک کند، فقط نامرئی می‌شود).
        if ( Options::get( 'checkout_otp_hide_blockui', true ) ) {
            wp_add_inline_style(
                'nabz-checkout-otp',
                '.woocommerce .blockUI.blockOverlay,.blockUI.blockOverlay{opacity:0!important;background:transparent!important;}' .
                '.wc-block-components-checkout-place-order-button--loading .wc-block-components-spinner{display:none!important;}'
            );
        }

        $otp_len        = 6;
        $otp_len_fa     = [ 4 => '۴', 5 => '۵', 6 => '۶' ][ $otp_len ] ?? (string) $otp_len;
        wp_localize_script( 'nabz-checkout-otp', 'NabzCheckoutOtp', [
            'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'nabz_checkout_otp' ),
            'loggedIn'      => $logged,
            'otpLen'        => $otp_len,
            'overlayText'   => (string) Options::get( 'checkout_otp_overlay_text', '' ) ?: 'در حال انتقال به درگاه پرداخت…',
            'i18n'          => [
                'title'        => 'تأیید شماره موبایل',
                'subtitle'     => 'کد ' . $otp_len_fa . ' رقمی ارسال‌شده به {mobile} را وارد کنید',
                'verify'       => 'تأیید و ثبت سفارش',
                'resend'       => 'ارسال مجدد کد',
                'resendIn'     => 'ارسال مجدد تا {s} ثانیه دیگر',
                'sent'         => 'کد تأیید پیامک شد.',
                'invalidOtp'   => 'کد تأیید نامعتبر یا منقضی است.',
                'invalidPhone' => 'شماره موبایل وارد شده معتبر نیست.',
                'network'      => 'خطا در اتصال به سرور. دوباره تلاش کنید.',
                'redirectTimeout' => 'انتقال کامل نشد؛ لطفاً دوباره تلاش کنید.',
                'submitRetry'     => 'کد تأیید شد؛ لطفاً دوباره روی ثبت سفارش بزنید.',
            ],
        ] );
    }

    public function maybe_inject_modal(): void {
        if ( ! $this->enabled() || $this->login_timing() !== 'place_order' || ! $this->is_checkout_page() ) {
            return;
        }
        ?>
        <div class="nbz-cotp" hidden>
            <div class="nbz-cotp__backdrop" data-cotp-close></div>
            <div class="nbz-cotp__box" role="dialog" aria-modal="true">
                <button type="button" class="nbz-cotp__close" data-cotp-close aria-label="بستن">×</button>

                <!-- کد تأیید؛ شماره از billing_phone فرم ووکامرس خوانده می‌شود. -->
                <div class="nbz-cotp__step" data-cotp-step="otp">
                    <h3 class="nbz-cotp__title">تأیید شماره موبایل</h3>
                    <p class="nbz-cotp__subtitle" data-cotp-subtitle></p>
                    <div class="nbz-cotp__code" dir="ltr">
                        <?php
                        $otp_len = 6;
                        for ( $i = 0; $i < $otp_len; $i++ ) :
                        ?>
                            <input type="text" class="nbz-cotp__digit" inputmode="numeric" maxlength="<?php echo $i === 0 ? '6' : '1'; ?>" autocomplete="<?php echo $i === 0 ? 'one-time-code' : 'off'; ?>">
                        <?php endfor; ?>
                    </div>
                    <button type="button" class="nbz-cotp__btn" data-cotp-verify>تأیید کد</button>
                    <button type="button" class="nbz-cotp__resend" data-cotp-resend></button>
                    <p class="nbz-cotp__status" data-cotp-status aria-live="polite"></p>
                </div>

                <span class="nbz-cotp__spinner" data-cotp-spinner hidden aria-hidden="true"></span>
            </div>
        </div>
        <?php
    }

    /* ============================================================
     * AJAX: send + verify
     * ============================================================ */

    public function ajax_send(): void {
        check_ajax_referer( 'nabz_checkout_otp', '_wpnonce' );

        if ( ! $this->enabled() || $this->login_timing() !== 'place_order' ) {
            Logger::warn( 'checkout_otp_send', 'درخواست ارسال کد رد شد: سرویس غیرفعال', [
                'sms_login_enabled'    => (bool) Options::get( 'sms_login_enabled', true ),
                'checkout_otp_enabled' => (bool) Options::get( 'checkout_otp_enabled', false ),
                'checkout_otp_login_timing' => $this->login_timing(),
            ] );
            wp_send_json_error( [ 'msg' => 'سرویس غیرفعال است.', 'code' => 'disabled' ] );
        }

        $mobile = $this->normalize_mobile( $_POST['mobile'] ?? '' );
        if ( $mobile === '' ) {
            Logger::warn( 'checkout_otp_send', 'درخواست ارسال کد رد شد: شماره نامعتبر' );
            wp_send_json_error( [ 'msg' => 'شماره موبایل معتبر نیست.', 'code' => 'invalid_mobile' ] );
        }
        $retry_after = max(
            $this->consume_local_limit( 'otp_request_ip', $this->client_ip(), 10, 5 * MINUTE_IN_SECONDS ),
            $this->consume_local_limit( 'otp_request_mobile_10m', $mobile, 5, 10 * MINUTE_IN_SECONDS ),
            $this->consume_local_limit( 'otp_request_site', 'all', 100, 5 * MINUTE_IN_SECONDS )
        );
        if ( $retry_after > 0 ) {
            $this->send_rate_limit( $retry_after );
        }

        $challenge_id = isset( $_POST['challenge_id'] )
            ? sanitize_text_field( wp_unslash( $_POST['challenge_id'] ) )
            : '';
        /** @var Client $client */
        $client = $this->c->get( Client::class );
        $resp   = $client->otp_request( $mobile, $challenge_id );

        if ( ! $resp['ok'] || ! is_array( $resp['body'] ?? null ) ) {
            Logger::error( 'checkout_otp_send', 'ارسال کد از API اختصاصی OTP ناموفق بود.', [
                'mobile_hash' => $this->security_fingerprint( $mobile ),
                'http_status' => (int) ( $resp['status'] ?? 0 ),
                'retry'       => $challenge_id !== '',
                'error'       => (string) ( $resp['error'] ?? '' ),
            ] );
            if ( (int) ( $resp['status'] ?? 0 ) === 429 ) {
                $this->send_rate_limit( max( 1, (int) ( $resp['retry_after_seconds'] ?? 60 ) ) );
            }
            wp_send_json_error( [
                'msg'  => Client::otp_error_message( $resp ),
                'code' => 'send_failed',
            ], (int) ( $resp['status'] ?? 0 ) ?: 502 );
        }

        $body = $resp['body'];
        if ( empty( $body['challenge_id'] ) ) {
            wp_send_json_error( [ 'msg' => 'پاسخ سرویس کد تأیید کامل نیست.', 'code' => 'invalid_provider_response' ], 502 );
        }
        if ( isset( $body['wallet_balance_irr'] ) ) {
            Options::set( 'wallet_balance_irr', (int) $body['wallet_balance_irr'] );
        }
        Logger::info( 'checkout_otp_send', 'API اختصاصی OTP درخواست را پذیرفت.', [
            'mobile_hash' => $this->security_fingerprint( $mobile ),
            'retry'       => $challenge_id !== '',
        ] );
        wp_send_json_success( [
            'challenge_id' => (string) $body['challenge_id'],
            'expires_in'   => isset( $body['expires_in_seconds'] ) ? max( 0, (int) $body['expires_in_seconds'] ) : null,
            'retry_after'  => max( 1, (int) ( $body['retry_after_seconds'] ?? 30 ) ),
            'already'      => empty( $body['sent'] ),
        ] );
    }

    public function ajax_verify(): void {
        check_ajax_referer( 'nabz_checkout_otp', '_wpnonce' );

        if ( ! $this->enabled() || $this->login_timing() !== 'place_order' ) {
            Logger::warn( 'checkout_otp_verify', 'درخواست تأیید کد رد شد: سرویس غیرفعال' );
            wp_send_json_error( [ 'msg' => 'سرویس غیرفعال است.', 'code' => 'disabled' ] );
        }

        $mobile = $this->normalize_mobile( $_POST['mobile'] ?? '' );
        $code   = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';

        $challenge_id = isset( $_POST['challenge_id'] )
            ? sanitize_text_field( wp_unslash( $_POST['challenge_id'] ) )
            : '';
        if ( $mobile === '' || ! preg_match( '/^[0-9]{6}$/D', $code ) || $challenge_id === '' ) {
            Logger::warn( 'checkout_otp_verify', 'درخواست تأیید کد رد شد: ورودی نامعتبر' );
            wp_send_json_error( [ 'msg' => 'شماره موبایل، شناسه درخواست و کد تأیید لازم است.' ] );
        }
        $retry_after = max(
            $this->consume_local_limit( 'otp_verify_ip', $this->client_ip(), 30, 15 * MINUTE_IN_SECONDS ),
            $this->consume_local_limit( 'otp_verify_challenge', $mobile . '|' . $challenge_id, 5, 15 * MINUTE_IN_SECONDS ),
            $this->consume_local_limit( 'otp_verify_site', 'all', 300, 5 * MINUTE_IN_SECONDS )
        );
        if ( $retry_after > 0 ) {
            $this->send_rate_limit( $retry_after );
        }

        /** @var Client $client */
        $client = $this->c->get( Client::class );
        $resp   = $client->otp_verify( $challenge_id, $code, $mobile );
        if ( ! $resp['ok'] || empty( $resp['body']['verified'] ) ) {
            Logger::warn( 'checkout_otp_verify', 'کد OTP نامعتبر یا منقضی', [
                'mobile_hash' => $this->security_fingerprint( $mobile ),
                'http_status' => (int) ( $resp['status'] ?? 0 ),
            ] );
            if ( (int) ( $resp['status'] ?? 0 ) === 429 ) {
                $this->send_rate_limit( max( 1, (int) ( $resp['retry_after_seconds'] ?? 60 ) ) );
            }
            $provider_unavailable = (int) ( $resp['status'] ?? 0 ) >= 500;
            wp_send_json_error( [
                'msg'  => $provider_unavailable ? 'بررسی کد موقتاً در دسترس نیست؛ کمی بعد دوباره تلاش کنید.' : 'کد تأیید نامعتبر یا منقضی است.',
                'code' => $provider_unavailable ? 'verify_unavailable' : 'invalid_otp',
            ], $provider_unavailable ? 503 : 400 );
        }

        // لاگین نمی‌کنیم؛ توکن اثبات صادر می‌شود تا nonce مهمانِ فرم پرداخت معتبر بماند.
        $token = wp_generate_password( 32, false, false );
        set_transient( $this->verified_key( $mobile ), $token, self::VERIFIED_TTL );
        $this->set_proof_cookie( $mobile, $token );

        $user    = $this->find_user( $mobile );
        $exists  = (bool) $user;

        Logger::info( 'checkout_otp_verify', 'کد OTP تأیید شد — توکن صادر شد', [
            'mobile_hash' => $this->security_fingerprint( $mobile ),
            'user_exists' => $exists,
        ] );

        wp_send_json_success( [
            'token'  => $token,
            'exists' => $exists,
        ] );
    }

    /* ============================================================
     * Checkout processing
     * ============================================================ */

    public function validate_phone_format( $data, $errors ): void {
        if ( ! $this->enabled() || is_user_logged_in() ) {
            return;
        }
        $phone = (string) ( $data['billing_phone'] ?? '' );
        if ( $phone === '' ) {
            $errors->add( 'billing_phone', 'شماره موبایل را وارد کنید.' );
            return;
        }
        if ( $this->normalize_mobile( $phone ) === '' ) {
            Logger::warn( 'checkout_otp_phone_format', 'فرمت شماره موبایل نامعتبر در checkout' );
            $errors->add( 'billing_phone', 'شماره موبایل را به‌صورت صحیح و ۱۱ رقمی وارد کنید (مثال: 09123456789).' );
        }
    }

    public function validate_and_resolve(): void {
        if ( ! $this->enabled() ) {
            Logger::info( 'checkout_otp_process', 'validate_and_resolve رد شد: سرویس غیرفعال' );
            return;
        }
        if ( is_user_logged_in() ) {
            return;
        }

        if ( $this->login_on_page_entry() ) {
            wc_add_notice( 'برای ادامهٔ پرداخت، ابتدا وارد حساب کاربری شوید.', 'error' );
            Logger::warn( 'checkout_otp_process', 'پرداخت مهمان در حالت ورود هنگام ورود به صفحه رد شد.' );
            return;
        }

        $token  = isset( $_POST['nabz_verified_token'] ) ? sanitize_text_field( wp_unslash( $_POST['nabz_verified_token'] ) ) : '';
        $mobile = $this->normalize_mobile( $_POST['nabz_verified_phone'] ?? '' );

        if ( $token === '' || $mobile === '' ) {
            Logger::warn( 'checkout_otp_process', 'فرم پرداخت بدون توکن OTP ثبت شد (مسیر مهمان معمولی)', [
                'has_token'  => $token !== '',
                'has_mobile' => $mobile !== '',
            ] );
            wc_add_notice( 'برای ثبت سفارش، ابتدا شماره موبایل خود را با کد پیامکی تأیید کنید.', 'error' );
            return;
        }

        $stored = get_transient( $this->verified_key( $mobile ) );
        if ( ! $stored || ! hash_equals( (string) $stored, $token ) ) {
            Logger::error( 'checkout_otp_process', 'توکن OTP نامعتبر یا منقضی است', [
                'mobile_hash'  => $this->security_fingerprint( $mobile ),
                'token_match'  => $stored !== false,
                'hash_matches' => $stored ? hash_equals( (string) $stored, $token ) : false,
            ] );
            wc_add_notice( 'تأیید شماره منقضی شده است. لطفاً دوباره کد را دریافت کنید.', 'error' );
            return;
        }

        $user = $this->find_user( $mobile );
        if ( $user ) {
            $updated = ProfileFields::update_missing( $user, $this->request_profile_values() );
            if ( is_wp_error( $updated ) ) {
                Logger::warn( 'checkout_otp_profile', 'تکمیل اطلاعات کاربر موجود ناموفق بود', [
                    'mobile_hash' => $this->security_fingerprint( $mobile ),
                    'user_id'     => $user->ID,
                    'wp_error'    => $updated->get_error_message(),
                ] );
                wc_add_notice( esc_html( $updated->get_error_message() ), 'error' );
                return;
            }
            $user = $updated;
            $this->resolved_user_id = $user->ID;
            Logger::info( 'checkout_otp_process', 'کاربر موجود پیدا شد — سفارش به او منتسب می‌شود', [
                'mobile_hash' => $this->security_fingerprint( $mobile ),
                'user_id'     => $user->ID,
            ] );
        } else {
            $uid = $this->create_user( $mobile );
            if ( $uid === null ) {
                Logger::error( 'checkout_otp_process', 'ساخت کاربر جدید ناموفق بود', [
                    'mobile_hash' => $this->security_fingerprint( $mobile ),
                ] );
                wc_add_notice( 'ساخت حساب کاربری ناموفق بود. لطفاً دوباره تلاش کنید.', 'error' );
                return;
            }
            $this->resolved_user_id = $uid;
            Logger::info( 'checkout_otp_process', 'کاربر جدید ساخته شد', [
                'mobile_hash' => $this->security_fingerprint( $mobile ),
                'user_id'     => $uid,
            ] );
        }

        $this->resolved_mobile = $mobile;
    }

    public function filter_customer_id( $customer_id ) {
        if ( $this->resolved_user_id !== null ) {
            Logger::info( 'checkout_otp_customer_id', 'customer_id سفارش به کاربر OTP تغییر یافت', [
                'original_id' => $customer_id,
                'resolved_id' => $this->resolved_user_id,
            ] );
        }
        return $this->resolved_user_id ?? $customer_id;
    }

    public function login_after_checkout( $order_id ): void {
        if ( $this->resolved_user_id === null ) {
            return;
        }
        $user = get_user_by( 'id', $this->resolved_user_id );
        if ( ! $user instanceof \WP_User ) {
            Logger::error( 'checkout_otp_login', 'ورود پس از ثبت سفارش انجام نشد: کاربر پیدا نشد.', [
                'order_id' => $order_id,
                'user_id'  => $this->resolved_user_id,
            ] );
            return;
        }
        if ( $this->resolved_mobile !== '' ) {
            delete_transient( $this->verified_key( $this->resolved_mobile ) );
        }
        $this->clear_proof_cookie();
        wp_set_current_user( $user->ID );
        wp_set_auth_cookie( $user->ID, true );
        // مثل ورود استاندارد وردپرس، هوک عمومی ورود را هم اجرا می‌کنیم تا
        // ووکامرس و افزونه‌های جانبی session خود را با کاربر تازه همگام کنند.
        do_action( 'wp_login', $user->user_login, $user );
        Logger::info( 'checkout_otp_login', 'کاربر پس از ثبت سفارش لاگین شد', [
            'order_id'    => $order_id,
            'user_id'     => $user->ID,
            'mobile_hash' => $this->security_fingerprint( $this->resolved_mobile ),
        ] );
    }

    /**
     * Checkout Block / Store API: validate the HttpOnly OTP proof and attach the
     * order to the matching (or newly-created) customer before payment starts.
     */
    public function validate_store_api_checkout( $order, $request ): void {
        if ( ! $this->enabled() || is_user_logged_in() ) {
            return;
        }
        if ( ! $order instanceof \WC_Order || ! $request instanceof \WP_REST_Request || 'POST' !== $request->get_method() ) {
            return;
        }

        if ( $this->login_on_page_entry() ) {
            Logger::warn( 'checkout_otp_store_api', 'پرداخت مهمان در حالت ورود هنگام ورود به صفحه رد شد.' );
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'nabz_checkout_login_required',
                'برای ادامهٔ پرداخت، ابتدا وارد حساب کاربری شوید.',
                400
            );
        }

        $mobile = $this->normalize_mobile( $order->get_billing_phone() );
        [ $proof_mobile, $token ] = $this->read_proof_cookie();
        $stored = $mobile !== '' ? get_transient( $this->verified_key( $mobile ) ) : false;

        if (
            $mobile === '' ||
            $proof_mobile === '' ||
            ! hash_equals( $mobile, $proof_mobile ) ||
            $token === '' ||
            ! $stored ||
            ! hash_equals( (string) $stored, $token )
        ) {
            Logger::warn( 'checkout_otp_store_api', 'ثبت سفارش Checkout Block بدون اثبات معتبر OTP رد شد.', [
                'mobile_hash'       => $mobile !== '' ? $this->security_fingerprint( $mobile ) : '',
                'proof_mobile_hash' => $proof_mobile !== '' ? $this->security_fingerprint( $proof_mobile ) : '',
                'has_token'         => $token !== '',
                'has_transient'     => (bool) $stored,
            ] );
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                'nabz_checkout_otp_required',
                'تأیید شماره منقضی شده است. لطفاً دوباره کد را دریافت کنید.',
                400
            );
        }

        // ساخت/به‌روزرسانی کاربر را به order_processed موکول می‌کنیم تا
        // اگر ووکامرس نشانی/پرداخت را نامعتبر دانست، حساب نیمه‌کاره ساخته نشود.
        $this->resolved_mobile = $mobile;
    }

    /** Resolve/create the customer only after WooCommerce has validated the order. */
    public function resolve_store_api_customer( $order ): void {
        if ( ! $this->enabled() || is_user_logged_in() || ! $order instanceof \WC_Order || $this->resolved_mobile === '' ) {
            return;
        }

        $mobile = $this->resolved_mobile;
        $profile = [
            'first_name' => (string) $order->get_billing_first_name(),
            'last_name'  => (string) $order->get_billing_last_name(),
            'email'      => (string) $order->get_billing_email(),
        ];
        $user = $this->find_user( $mobile );
        if ( $user ) {
            $updated = ProfileFields::update_missing( $user, $profile );
            if ( is_wp_error( $updated ) ) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'nabz_checkout_profile_invalid',
                    esc_html( $updated->get_error_message() ),
                    400
                );
            }
            $this->resolved_user_id = (int) $updated->ID;
        } else {
            $this->resolved_user_id = $this->create_user( $mobile, $profile );
            if ( $this->resolved_user_id === null ) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'nabz_checkout_account_failed',
                    'ساخت حساب کاربری ناموفق بود. لطفاً دوباره تلاش کنید.',
                    400
                );
            }
        }

        $order->set_customer_id( $this->resolved_user_id );
        $order->save();
        Logger::info( 'checkout_otp_store_api', 'OTP در Checkout Block تأیید و سفارش به کاربر منتسب شد.', [
            'mobile_hash' => $this->security_fingerprint( $mobile ),
            'user_id'     => $this->resolved_user_id,
            'order_id'    => $order->get_id(),
        ] );
    }

    public function login_after_store_api_checkout( $order ): void {
        if ( ! $order instanceof \WC_Order ) {
            return;
        }
        $this->login_after_checkout( $order->get_id() );
    }

    /* ============================================================
     * Helpers (mirror SmsLogin: billing_phone meta is the identity key)
     * ============================================================ */

    /**
     * Return the real account email when available. Accounts created while
     * email collection was disabled contain a marked/legacy placeholder; for
     * checkout use a deterministic non-deliverable address instead.
     */
    private function current_account_email(): string {
        $user = wp_get_current_user();
        if ( ! $user instanceof \WP_User || $user->ID <= 0 ) {
            return '';
        }

        $user_email    = sanitize_email( (string) $user->user_email );
        $billing_email = sanitize_email( (string) get_user_meta( $user->ID, 'billing_email', true ) );
        foreach ( array_unique( [ $user_email, $billing_email ] ) as $email ) {
            if ( $email !== '' && is_email( $email ) && ! $this->is_placeholder_email( $email, $user ) ) {
                return $email;
            }
        }

        $phone  = (string) get_user_meta( $user->ID, 'billing_phone', true );
        $digits = preg_replace( '/[^0-9]/', '', $phone );
        $local  = $digits !== '' ? $digits : 'user-' . $user->ID;
        return 'nabz-' . $local . '@nabz.invalid';
    }

    /** Recognize both marked and pre-marker Nabz placeholder addresses. */
    private function is_placeholder_email( string $email, \WP_User $user ): bool {
        $user_email = strtolower( sanitize_email( (string) $user->user_email ) );
        if ( (bool) get_user_meta( $user->ID, '_nabz_email_placeholder', true ) && strtolower( $email ) === $user_email ) {
            return true;
        }

        $parts = explode( '@', strtolower( $email ), 2 );
        if ( count( $parts ) !== 2 ) {
            return false;
        }
        $host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        if ( ! in_array( $parts[1], array_filter( [ $host, 'example.test' ] ), true ) ) {
            return false;
        }

        $phone  = (string) get_user_meta( $user->ID, 'billing_phone', true );
        $digits = preg_replace( '/[^0-9]/', '', $phone );
        $locals = array_filter( [
            strtolower( (string) $user->user_login ),
            $digits,
            $digits !== '' ? 'u_' . $digits : '',
        ] );
        return in_array( $parts[0], $locals, true );
    }

    private function find_user( string $mobile ): ?\WP_User {
        $users = get_users( [ 'meta_key' => 'billing_phone', 'meta_value' => $mobile, 'number' => 1 ] );
        if ( ! empty( $users ) ) return $users[0];

        $intl = '98' . substr( $mobile, 1 );
        foreach ( [ $intl, '+' . $intl ] as $fmt ) {
            $users = get_users( [ 'meta_key' => 'billing_phone', 'meta_value' => $fmt, 'number' => 1 ] );
            if ( ! empty( $users ) ) return $users[0];
        }

        $users = get_users( [ 'meta_key' => 'phone', 'meta_value' => $mobile, 'number' => 1 ] );
        if ( ! empty( $users ) ) return $users[0];

        $user = get_user_by( 'login', 'u_' . preg_replace( '/[^0-9]/', '', $mobile ) );
        return $user ?: null;
    }

    private function create_user( string $mobile, ?array $profile_values = null ): ?int {
        $profile = ProfileFields::validate( $profile_values ?? $this->request_profile_values(), ProfileFields::optional() );
        if ( is_wp_error( $profile ) ) {
            Logger::warn( 'checkout_otp_create_user', 'اطلاعات اختیاری حساب نامعتبر است — ساخت کاربر لغو شد', [
                'mobile_hash' => $this->security_fingerprint( $mobile ),
                'wp_error'    => $profile->get_error_message(),
                'error_key'   => $profile->get_error_code(),
            ] );
            return null;
        }

        $first = $profile['first_name'] ?? '';
        $last  = $profile['last_name'] ?? '';
        $email = $profile['email'] ?? '';
        $placeholder_email = false;
        if ( $email === '' ) {
            $digits = preg_replace( '/[^0-9]/', '', $mobile );
            $host   = (string) wp_parse_url( home_url(), PHP_URL_HOST );
            $email  = $digits . '@' . ( $host ?: 'example.test' );
            $placeholder_email = true;
        }

        $username = 'u_' . preg_replace( '/[^0-9]/', '', $mobile );
        if ( username_exists( $username ) ) {
            $username .= '_' . wp_generate_password( 4, false, false );
        }
        $uid = wp_insert_user( [
            'user_login'   => $username,
            'user_pass'    => wp_generate_password( 24, true, true ),
            'user_email'   => $email,
            'first_name'   => $first,
            'last_name'    => $last,
            'display_name' => trim( $first . ' ' . $last ) ?: $username,
            'role'         => 'customer',
        ] );

        if ( is_wp_error( $uid ) ) {
            Logger::error( 'checkout_otp_create_user', 'wp_insert_user خطا برگرداند', [
                'mobile_hash' => $this->security_fingerprint( $mobile ),
                'wp_error'    => $uid->get_error_message(),
            ] );
            return null;
        }

        update_user_meta( (int) $uid, 'billing_phone', $mobile );
        update_user_meta( (int) $uid, 'billing_first_name', $first );
        update_user_meta( (int) $uid, 'billing_last_name', $last );
        update_user_meta( (int) $uid, 'billing_email', $email );
        if ( $placeholder_email ) {
            ProfileFields::mark_placeholder_email( (int) $uid );
        }
        return (int) $uid;
    }

    private function request_profile_values(): array {
        $values = [];
        foreach ( ProfileFields::optional() as $field ) {
            $value = isset( $_POST[ 'billing_' . $field ] )
                ? (string) wp_unslash( $_POST[ 'billing_' . $field ] )
                : '';
            if ( trim( $value ) === '' && isset( $_POST[ 'nabz_acct_' . $field ] ) ) {
                $value = (string) wp_unslash( $_POST[ 'nabz_acct_' . $field ] );
            }
            $values[ $field ] = $value;
        }
        return $values;
    }

    private function set_proof_cookie( string $mobile, string $token ): void {
        $value = $mobile . '.' . $token;
        setcookie( self::VERIFIED_COOKIE, $value, [
            'expires'  => time() + self::VERIFIED_TTL,
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ] );
        // در همین request هم برای تست/هوک‌های بعدی قابل دسترس باشد.
        $_COOKIE[ self::VERIFIED_COOKIE ] = $value;
    }

    /** @return array{0:string,1:string} */
    private function read_proof_cookie(): array {
        $raw = isset( $_COOKIE[ self::VERIFIED_COOKIE ] )
            ? sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::VERIFIED_COOKIE ] ) )
            : '';
        if ( $raw === '' || strpos( $raw, '.' ) === false ) {
            return [ '', '' ];
        }
        [ $mobile, $token ] = explode( '.', $raw, 2 );
        return [ $this->normalize_mobile( $mobile ), preg_replace( '/[^A-Za-z0-9]/', '', $token ) ];
    }

    private function clear_proof_cookie(): void {
        setcookie( self::VERIFIED_COOKIE, '', [
            'expires'  => time() - HOUR_IN_SECONDS,
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ] );
        unset( $_COOKIE[ self::VERIFIED_COOKIE ] );
    }

    private function client_ip(): string {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
        return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
    }

    private function security_fingerprint( string $value ): string {
        return substr( hash_hmac( 'sha256', $value, wp_salt( 'auth' ) ), 0, 20 );
    }

    private function verified_key( string $mobile ): string {
        return self::VERIFIED_PREFIX . $this->security_fingerprint( $mobile );
    }

    private function consume_local_limit( string $scope, string $subject, int $limit, int $window ): int {
        $now = time();
        $key = 'nabz_rl_' . substr(
            hash_hmac( 'sha256', $scope . '|' . $subject, wp_salt( 'auth' ) ),
            0,
            40
        );
        $record = get_transient( $key );
        if ( ! is_array( $record ) || (int) ( $record['expires'] ?? 0 ) <= $now ) {
            $record = [ 'count' => 0, 'expires' => $now + $window ];
        }
        $retry_after = max( 1, (int) $record['expires'] - $now );
        if ( (int) $record['count'] >= $limit ) {
            return $retry_after;
        }
        $record['count'] = (int) $record['count'] + 1;
        set_transient( $key, $record, $retry_after );
        return 0;
    }

    private function send_rate_limit( int $retry_after ): void {
        $retry_after = max( 1, $retry_after );
        status_header( 429 );
        header( 'Retry-After: ' . $retry_after );
        nocache_headers();
        wp_send_json_error( [
            'msg'         => 'تعداد تلاش‌ها بیش از حد مجاز است؛ کمی بعد دوباره تلاش کنید.',
            'code'        => 'rate_limit',
            'retry_after' => $retry_after,
        ], 429 );
    }

    private function normalize_mobile( $raw ): string {
        $s = (string) wp_unslash( $raw );
        $s = strtr( $s, '۰۱۲۳۴۵۶۷۸۹', '0123456789' ); // Persian-Extended
        $s = strtr( $s, '٠١٢٣٤٥٦٧٨٩', '0123456789' ); // Arabic-Indic
        $m = preg_replace( '/[^0-9]/', '', $s );
        if ( $m === '' ) {
            return '';
        }
        if ( strlen( $m ) === 12 && strpos( $m, '98' ) === 0 ) {
            $m = '0' . substr( $m, 2 );
        } elseif ( strlen( $m ) === 10 && $m[0] === '9' ) {
            $m = '0' . $m;
        }
        return preg_match( '/^09\d{9}$/', $m ) ? $m : '';
    }
}
