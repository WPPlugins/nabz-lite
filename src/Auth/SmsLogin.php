<?php
namespace Nabz\Auth;

defined( 'ABSPATH' ) || exit;

use Nabz\Container;
use Nabz\Settings\Options;
use Nabz\Support\Logger;
use Nabz\Support\CouponCodes;
use Nabz\Api\Client;

class SmsLogin {
    private Container $c;

    public function __construct( Container $c ) {
        $this->c = $c;
    }

    /** @return array{url:string,version:string} */
    private static function asset( string $rel ): array {
        $path = NABZ_PATH . $rel;
        return [
            'url'     => NABZ_URL . $rel,
            'version' => is_readable( $path ) ? (string) filemtime( $path ) : NABZ_VERSION,
        ];
    }

    public function register(): void {
        add_shortcode( 'nabz_login', [ $this, 'shortcode' ] );
        // Keep former shortcodes so existing merchant pages do not break.
        add_shortcode( 'nbz_login', [ $this, 'shortcode' ] );
        // Backward-compat: pages created before the rename may still use [smart_sms_login].
        add_shortcode( 'smart_sms_login', [ $this, 'shortcode' ] );

        // AJAX endpoints
        add_action( 'wp_ajax_nopriv_nabz_request_otp',    [ $this, 'ajax_request_otp' ] );
        add_action( 'wp_ajax_nabz_request_otp',           [ $this, 'ajax_request_otp' ] );
        add_action( 'wp_ajax_nopriv_nabz_verify_otp',     [ $this, 'ajax_verify_otp' ] );
        add_action( 'wp_ajax_nabz_verify_otp',            [ $this, 'ajax_verify_otp' ] );
        add_action( 'wp_ajax_nopriv_nabz_pwd_login',      [ $this, 'ajax_password_login' ] );
        add_action( 'wp_ajax_nabz_pwd_login',             [ $this, 'ajax_password_login' ] );
        add_action( 'wp_ajax_nopriv_nabz_request_password_reset', [ $this, 'ajax_request_password_reset' ] );
        add_action( 'wp_ajax_nabz_request_password_reset',        [ $this, 'ajax_request_password_reset' ] );
        add_action( 'wp_ajax_nopriv_nabz_complete',       [ $this, 'ajax_complete_profile' ] );
        add_action( 'wp_ajax_nabz_complete',              [ $this, 'ajax_complete_profile' ] );
        add_action( 'wp_ajax_nopriv_nabz_lookup_mobile',  [ $this, 'ajax_lookup_mobile' ] );
        add_action( 'wp_ajax_nabz_lookup_mobile',         [ $this, 'ajax_lookup_mobile' ] );

        // Admin-only live preview of the login form (rendered standalone, shown in an iframe).
        add_action( 'wp_ajax_nabz_login_preview', [ $this, 'ajax_login_preview' ] );

        // Frontend assets
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_front_assets' ] );

        // Virtual login page (حالت «صفحه اختصاصی»)
        add_action( 'init', [ $this, 'add_rewrite' ] );
        add_filter( 'query_vars', static function ( $v ) { $v[] = 'nabz_login_page'; return $v; } );
        add_action( 'template_redirect', [ $this, 'maybe_render_login_page' ] );

        // Popup mode: inject trigger button + modal markup into footer of front pages
        add_action( 'wp_footer', [ $this, 'maybe_inject_popup' ] );

        // Product page: floating "login to get a discount" CTA box
        add_action( 'wp_footer', [ $this, 'maybe_inject_product_cta' ] );

        // Inline CSS variables for runtime brand color
        add_action( 'wp_enqueue_scripts', [ $this, 'print_brand_vars' ], 20 );

        // WooCommerce my-account integration (replace default WC login form)
        add_action( 'template_redirect', [ $this, 'maybe_redirect_myaccount' ] );
        add_action( 'woocommerce_before_customer_login_form', [ $this, 'wc_login_buffer_start' ], 1 );
        add_action( 'woocommerce_after_customer_login_form',  [ $this, 'wc_login_buffer_end' ],  99 );

        // WooCommerce normally sends a customer back to My Account after
        // logout. That page is also the login surface in popup mode, so the
        // customer would immediately see the login modal again. Keep both
        // storefront logout implementations pointed at the home page.
        add_filter( 'woocommerce_logout_default_redirect_url', [ $this, 'logout_redirect_home' ] );
        add_filter( 'logout_redirect', [ $this, 'logout_redirect_home' ], 20, 3 );

        // Keep the native WordPress reset page compatible with the same
        // medium-strength password policy used by the custom registration form.
        add_action( 'validate_password_reset', [ $this, 'validate_password_reset' ], 10, 2 );
    }

    /* ============================================================
     * Public URL helpers
     * ============================================================ */

    public static function login_url(): string {
        $slug = sanitize_title( (string) Options::get( 'sms_login_page_slug', 'login' ) );
        if ( $slug === '' ) {
            $slug = 'login';
        }
        return home_url( '/' . $slug . '/' );
    }

    /* ============================================================
     * Rewrite / virtual page
     * ============================================================ */

    public function add_rewrite(): void {
        $slug = sanitize_title( (string) Options::get( 'sms_login_page_slug', 'login' ) );
        if ( $slug === '' ) {
            return;
        }
        add_rewrite_rule( '^' . preg_quote( $slug, '#' ) . '/?$', 'index.php?nabz_login_page=1', 'top' );
    }

    public function maybe_render_login_page(): void {
        // Rewrite rules can be stale until the next activation/settings save.
        // Match the configured slug directly as a safe fallback so a checkout
        // gate never turns into a 404 on an existing installation.
        $is_login_route = $this->is_login_page_request();
        if ( ! $is_login_route ) {
            return;
        }
        if ( ! Options::get( 'sms_login_enabled', true ) ) {
            return;
        }

        // A direct slug match can happen before WordPress has a matching
        // rewrite rule. In that case WP_Query may already be marked 404 even
        // though we are about to render the real login page. Clear that stale
        // state and explicitly emit a successful status so browsers, caches,
        // and crawlers do not receive a 404 response with a 200-looking body.
        if ( ! get_query_var( 'nabz_login_page' ) ) {
            global $wp_query;
            if ( $wp_query instanceof \WP_Query ) {
                $wp_query->is_404 = false;
            }
            status_header( 200 );
        }
        if ( is_user_logged_in() ) {
            wp_safe_redirect( $this->requested_redirect() ?: home_url() );
            exit;
        }
        $this->render_fullpage();
        exit;
    }

    /** Whether the current request is the configured virtual login route. */
    private function is_login_page_request(): bool {
        if ( get_query_var( 'nabz_login_page' ) ) {
            return true;
        }

        $slug = trim( sanitize_title( (string) Options::get( 'sms_login_page_slug', 'login' ) ), '/' );
        if ( $slug === '' ) {
            return false;
        }

        $request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_scalar( $_SERVER['REQUEST_URI'] )
            ? (string) wp_unslash( $_SERVER['REQUEST_URI'] )
            : '';
        $path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
        if ( $path === '' ) {
            return false;
        }

        // home_url() may include a subdirectory on non-root WordPress sites.
        $home_path = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
        $path = trim( $path, '/' );
        if ( $home_path !== '' ) {
            if ( $path === $home_path ) {
                $path = '';
            } elseif ( strpos( $path, $home_path . '/' ) === 0 ) {
                $path = substr( $path, strlen( $home_path ) + 1 );
            }
        }

        return trim( $path, '/' ) === $slug;
    }

    /* ============================================================
     * Front assets
     * ============================================================ */

    public function enqueue_front_assets(): void {
        if ( ! Options::get( 'sms_login_enabled', true ) ) {
            return;
        }
        $css = self::asset( 'assets/css/login.css' );
        $js  = self::asset( 'assets/js/login.js' );
        $toast_css = self::asset( 'assets/css/toast.css' );
        $toast_js  = self::asset( 'assets/js/toast.js' );
        wp_enqueue_style( 'nabz-toast', $toast_css['url'], [], $toast_css['version'] );
        wp_enqueue_script( 'nabz-toast', $toast_js['url'], [], $toast_js['version'], true );
        wp_enqueue_style( 'nabz-login', $css['url'], [ 'nabz-toast' ], $css['version'] );
        wp_enqueue_script( 'nabz-login', $js['url'], [ 'nabz-toast' ], $js['version'], true );
        $checkout_gate = $this->checkout_login_gate_page();
        $redirect = $this->requested_redirect();
        if ( $redirect === '' && ! $this->is_login_page_request() ) {
            $redirect = $this->current_request_url();
        }
        if ( $redirect === '' ) {
            $redirect = home_url();
        }

        wp_localize_script( 'nabz-login', 'NabzLogin', [
            'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'nabz_login' ),
            'method'   => Options::get( 'sms_login_auth_method', 'otp' ),
            'fields'   => [
                'login'    => (array) Options::get( 'sms_login_login_fields', [] ),
                'register' => $this->registration_fields(),
            ],
            'registerOpen' => true,
            // wp_localize_script stringifies false values; use 0/1 so the
            // browser can reliably distinguish a disabled setting.
            'passwordStrengthEnabled' => Options::get( 'sms_login_password_strength_enabled', true ) ? 1 : 0,
            'i18n'     => $this->labels(),
            'otpLen'   => 6,
            // Preserve the page where the login form was opened. The virtual
            // login page accepts an explicit ?redirect_to= handoff; a direct
            // visit to /login/ intentionally falls back to the home page.
            'redirect' => $redirect,
            'display'  => (string) Options::get( 'sms_login_display_mode', 'popup' ),
            'myAccountUrl' => function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : '',
            'checkoutGate' => $checkout_gate,
            'loggedIn' => is_user_logged_in(),
            'checkoutUrl' => function_exists( 'wc_get_checkout_url' ) ? (string) wc_get_checkout_url() : '',
        ] );
    }

    /** Whether a guest is currently on a page that must be gated by login. */
    private function checkout_login_gate_page(): bool {
        if ( is_user_logged_in() ) {
            return false;
        }
        $timing = sanitize_key( (string) Options::get( 'checkout_otp_login_timing', 'place_order' ) );
        if ( ! (bool) Options::get( 'checkout_otp_enabled', false )
            || ! in_array( $timing, [ 'page_entry', 'cart_entry', 'checkout_entry' ], true ) ) {
            return false;
        }
        if ( $timing === 'cart_entry' ) {
            return $this->is_cart_surface();
        }
        if ( $timing === 'checkout_entry' ) {
            return $this->is_checkout_surface();
        }
        // `page_entry` is the legacy Digikala-style mode and intentionally
        // gates both surfaces.
        return $this->is_cart_surface() || $this->is_checkout_surface();
    }

    private function is_cart_surface(): bool {
        if ( function_exists( 'is_cart' ) && is_cart() ) {
            return true;
        }
        if ( function_exists( 'wc_get_cart_url' ) && $this->same_request_path( (string) wc_get_cart_url() ) ) {
            return true;
        }
        global $post;
        if ( ! $post instanceof \WP_Post ) {
            return false;
        }
        if ( has_shortcode( $post->post_content, 'woocommerce_cart' ) ) {
            return true;
        }
        return function_exists( 'has_block' ) && has_block( 'woocommerce/cart', $post );
    }

    /** Mirror CheckoutOtp's shortcode/block fallback when WC page IDs are stale. */
    private function is_checkout_surface(): bool {
        if ( ! function_exists( 'is_checkout' ) ) {
            return false;
        }
        if ( function_exists( 'is_wc_endpoint_url' )
            && ( is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) ) {
            return false;
        }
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
        return function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $post );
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

        // When WooCommerce has no cart/checkout page configured, its URL
        // helpers can fall back to the site root. Do not mistake the home
        // page for a commerce surface (the real is_cart()/is_checkout() and
        // shortcode/block checks above/below remain authoritative).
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

    /** Redirect customer-facing logout flows to the storefront home page. */
    public function logout_redirect_home( $redirect_to, $requested_redirect_to = '', $user = null ): string {
        // Preserve WordPress' normal destination for an administrator. Customer
        // sessions should always land on the shop home page, including native
        // logout links that carry a My Account redirect_to value.
        // `woocommerce_logout_default_redirect_url` only supplies the URL, so
        // fall back to the current session when it does not pass a user.
        $logout_user = $user instanceof \WP_User ? $user : wp_get_current_user();
        if ( $logout_user instanceof \WP_User && $logout_user->ID > 0 && user_can( $logout_user, 'manage_options' ) ) {
            return (string) $redirect_to;
        }

        return home_url( '/' );
    }

    /** Resolve a same-site redirect supplied by the checkout login gate. */
    private function requested_redirect(): string {
        $raw = '';
        if ( isset( $_GET['redirect_to'] ) && is_scalar( $_GET['redirect_to'] ) ) {
            $raw = esc_url_raw( wp_unslash( (string) $_GET['redirect_to'] ) );
        }
        return $raw !== '' ? wp_validate_redirect( $raw, home_url() ) : '';
    }

    private function current_request_url(): string {
        $request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_scalar( $_SERVER['REQUEST_URI'] )
            ? (string) wp_unslash( $_SERVER['REQUEST_URI'] )
            : '/';
        if ( $request_uri === '' || $request_uri[0] !== '/' ) {
            $request_uri = '/';
        }

        // Some reverse proxies normalize REQUEST_URI to `/` while WordPress
        // still resolves the queried object correctly (notably on cached
        // WooCommerce product pages). Prefer WordPress' canonical URL in that
        // case, otherwise a popup opened from a product would be localized with
        // the storefront home as its post-login destination.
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

        // `home_url()` appends a path relative to the configured home URL.
        // REQUEST_URI already contains that prefix on subdirectory installs
        // (for example `/wp/checkout/` when home is `/wp`), so remove it
        // first or the generated handoff would become `/wp/wp/checkout/`.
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

    /** Build a dedicated login link that returns to the current page. */
    private function login_url_for_current_request(): string {
        if ( $this->is_login_page_request() ) {
            return self::login_url();
        }

        return add_query_arg( 'redirect_to', $this->current_request_url(), self::login_url() );
    }

    public function print_brand_vars(): void {
        if ( ! Options::get( 'sms_login_enabled', true ) ) {
            return;
        }
        $accent = sanitize_hex_color( (string) Options::get( 'sms_login_accent_color', '#0a0a0a' ) ) ?: '#0a0a0a';
        wp_add_inline_style( 'nabz-login', '.nabz-auth{--ssl-accent:' . $accent . ';}' );
    }

    /**
     * Admin-only live preview: renders the real login form on a standalone temp page
     * so the admin (inside an iframe) sees exactly how it looks for the chosen
     * auth method / display mode. Settings are overridden in-memory only.
     */
    public function ajax_login_preview(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            status_header( 403 );
            wp_die( 'denied' );
        }
        check_ajax_referer( 'nabz_login_preview' );

        $auth_in    = isset( $_GET['auth'] ) ? sanitize_key( wp_unslash( $_GET['auth'] ) ) : '';
        $display_in = isset( $_GET['display'] ) ? sanitize_key( wp_unslash( $_GET['display'] ) ) : '';
        $auth    = in_array( $auth_in, [ 'otp', 'password', 'both' ], true ) ? $auth_in : null;
        $display = in_array( $display_in, [ 'shortcode', 'page', 'popup' ], true ) ? $display_in : null;

        // Apply the live (possibly unsaved) form state sent from the settings page so the
        // preview reflects changes the admin hasn't saved yet.
        $req = wp_unslash( $_REQUEST );
        $has_payload = false;
        foreach ( $req as $k => $v ) {
            if ( strpos( (string) $k, 'sms_login_' ) === 0 ) { $has_payload = true; break; }
        }

        $bool_keys = [ 'sms_login_enabled', 'sms_login_unique_phone' ];
        $text_keys = [ 'sms_login_auth_method', 'sms_login_display_mode', 'sms_login_page_slug', 'sms_login_logo_url', 'sms_login_logo_id', 'sms_login_bg_image_url', 'sms_login_layout', 'sms_login_two_col_form_side', 'sms_login_two_col_image_url' ];
        $area_keys = [ 'sms_login_brand_title', 'sms_login_brand_subtitle', 'sms_login_two_col_heading', 'sms_login_two_col_subtext' ];
        $list_keys = [ 'sms_login_two_col_benefits', 'sms_login_login_fields', 'sms_login_register_fields' ];

        $ov = [];
        if ( $has_payload ) {
            $ov['sms_login_enabled'] = true; // always show the form in preview
            foreach ( $bool_keys as $k ) { $ov[ $k ] = ! empty( $req[ $k ] ); }
            foreach ( $text_keys as $k ) { if ( isset( $req[ $k ] ) ) { $ov[ $k ] = sanitize_text_field( (string) $req[ $k ] ); } }
            foreach ( $area_keys as $k ) { if ( isset( $req[ $k ] ) ) { $ov[ $k ] = sanitize_textarea_field( (string) $req[ $k ] ); } }
            foreach ( $list_keys as $k ) { $ov[ $k ] = ( isset( $req[ $k ] ) && is_array( $req[ $k ] ) ) ? array_map( 'sanitize_text_field', $req[ $k ] ) : []; }
            if ( isset( $req['sms_login_custom_fields'] ) && is_array( $req['sms_login_custom_fields'] ) ) {
                $ov['sms_login_custom_fields'] = CustomRegistrationFields::sanitize_definitions( (array) $req['sms_login_custom_fields'] );
            }
            if ( isset( $req['sms_login_accent_color'] ) ) {
                $ov['sms_login_accent_color'] = sanitize_hex_color( (string) $req['sms_login_accent_color'] ) ?: '#0a0a0a';
            }
        } else {
            $ov['sms_login_enabled'] = true;
        }
        // The eye button always previews a specific dimension; it wins over the form payload.
        if ( $auth )    { $ov['sms_login_auth_method']  = $auth; }
        if ( $display ) { $ov['sms_login_display_mode'] = $display; }

        // Override saved settings for THIS request only (non-persistent, via the get_option filter).
        add_filter( 'option_nabz_settings', static function ( $v ) use ( $ov ) {
            if ( ! is_array( $v ) ) {
                $v = [];
            }
            return array_merge( $v, $ov );
        } );

        $mode    = (string) Options::get( 'sms_login_display_mode', 'popup' );
        $layout  = (string) Options::get( 'sms_login_layout', 'card' );
        $logo    = esc_url( \Nabz\Support\LoginLogo::url() );
        $bg      = esc_url( (string) Options::get( 'sms_login_bg_image_url', '' ) );
        $labels  = $this->labels();
        $accent  = sanitize_hex_color( (string) Options::get( 'sms_login_accent_color', '#0a0a0a' ) ) ?: '#0a0a0a';

        $form_side = (string) Options::get( 'sms_login_two_col_form_side', 'right' );
        $form_side = $form_side === 'left' ? 'left' : 'right';
        $inner_mod = $layout === 'split' ? ' ssl-page__inner--form-' . $form_side : '';
        $bg_style  = ( $bg && $layout !== 'split' ) ? 'background-image:url(' . $bg . ')' : '';
        $body_class = $mode === 'page' ? 'nabz-login-body nabz-layout-' . $layout : 'nbz-pv-body';

        $cfg = [
            'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
            'nonce'        => wp_create_nonce( 'nabz_login' ),
            'method'       => (string) Options::get( 'sms_login_auth_method', 'otp' ),
            'fields'       => [
                'login'    => (array) Options::get( 'sms_login_login_fields', [] ),
                'register' => $this->registration_fields(),
            ],
            'registerOpen' => true,
            'passwordStrengthEnabled' => Options::get( 'sms_login_password_strength_enabled', true ) ? 1 : 0,
            'i18n'         => $labels,
            'redirect'     => home_url(),
            'display'      => $mode,
            'myAccountUrl' => '',
            'preview'      => true,
        ];

        nocache_headers();
        header( 'Content-Type: text/html; charset=utf-8' );
        header( 'X-Frame-Options: SAMEORIGIN' );
        $css_asset = self::asset( 'assets/css/login.css' );
        $js_asset  = self::asset( 'assets/js/login.js' );
        $toast_css = self::asset( 'assets/css/toast.css' );
        $toast_js  = self::asset( 'assets/js/toast.js' );
        $preview_css = self::asset( 'assets/css/login-preview.css' );
        wp_enqueue_style( 'nabz-toast', $toast_css['url'], [], $toast_css['version'] );
        wp_enqueue_style( 'nabz-login-preview', $css_asset['url'], [ 'nabz-toast' ], $css_asset['version'] );
        wp_enqueue_style( 'nabz-login-preview-frame', $preview_css['url'], [ 'nabz-login-preview' ], $preview_css['version'] );
        wp_add_inline_style( 'nabz-login-preview', '.nabz-auth{--ssl-accent:' . $accent . ';}' );
        wp_enqueue_script( 'nabz-toast', $toast_js['url'], [], $toast_js['version'], true );
        wp_enqueue_script( 'nabz-login-preview', $js_asset['url'], [ 'nabz-toast' ], $js_asset['version'], true );
        wp_add_inline_script( 'nabz-login-preview', 'window.NabzLogin = ' . wp_json_encode( $cfg ) . ';', 'before' );
        ?><!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>پیش‌نمایش فرم ورود</title>
<?php wp_print_styles( [ 'nabz-login-preview-frame' ] ); ?>

</head>
<body class="<?php echo esc_attr( $body_class ); ?>">
<?php if ( $mode === 'page' ) : ?>
    <div class="ssl-page" style="<?php echo esc_attr( $bg_style ); ?>">
        <div class="ssl-page__inner<?php echo esc_attr( $inner_mod ); ?>">
            <?php if ( $layout === 'split' ) { $this->render_two_col_side(); } ?>
            <main class="ssl-page__form"><?php $this->form_markup( $logo, $labels ); ?></main>
        </div>
    </div>
<?php elseif ( $mode === 'popup' ) : ?>
    <div class="nbz-pv-bar"><i></i><i></i><i></i></div>
    <div class="nbz-pv-faux nbz-pv-faux--blur">
        <div class="l" style="width:40%"></div><div class="l"></div>
        <div class="l" style="width:80%"></div><div class="l" style="width:90%"></div>
        <div class="l" style="width:60%"></div>
    </div>
    <div class="nbz-pv-dim"></div>
    <div class="nbz-pv-modal"><?php $this->form_markup( $logo, $labels ); ?></div>
<?php else : ?>
    <div class="nbz-pv-bar"><i></i><i></i><i></i></div>
    <div class="nbz-pv-faux">
        <div class="l" style="width:35%"></div><div class="l"></div>
        <div class="l" style="width:85%"></div>
        <div class="nbz-pv-embed"><?php $this->form_markup( $logo, $labels ); ?></div>
        <div class="l" style="width:70%"></div><div class="l" style="width:55%"></div>
    </div>
<?php endif; ?>
<?php wp_print_scripts( [ 'nabz-login-preview' ] ); ?>
</body>
</html>
<?php
        exit;
    }

    /* ============================================================
     * Rendering: full page, popup, shortcode
     * ============================================================ */

    private function labels(): array {
        return LoginFormView::labels();
    }

    private function render_fullpage(): void {
        $logo = esc_url( \Nabz\Support\LoginLogo::url() );
        $bg   = esc_url( (string) Options::get( 'sms_login_bg_image_url', '' ) );
        $layout = (string) Options::get( 'sms_login_layout', 'card' );
        $labels = $this->labels();
        $bg_style = ( $bg && $layout !== 'split' ) ? 'background-image:url(' . $bg . ')' : '';
        $form_side = (string) Options::get( 'sms_login_two_col_form_side', 'right' );
        $form_side = $form_side === 'left' ? 'left' : 'right';
        $inner_mod = $layout === 'split' ? ' ssl-page__inner--form-' . esc_attr( $form_side ) : '';

        nocache_headers();
        ?><!DOCTYPE html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="<?php bloginfo( 'charset' ); ?>">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?php echo esc_html( $labels['title'] ); ?> — ورود</title>
            <?php wp_head(); ?>
        </head>
        <body class="nabz-login-body nabz-layout-<?php echo esc_attr( $layout ); ?>">
            <div class="ssl-page" style="<?php echo esc_attr( $bg_style ); ?>">
                <div class="ssl-page__inner<?php echo esc_attr( $inner_mod ); ?>">
                    <?php if ( $layout === 'split' ) : ?>
                        <?php $this->render_two_col_side(); ?>
                    <?php endif; ?>
                    <main class="ssl-page__form">
                        <?php $this->form_markup( $logo, $labels ); ?>
                    </main>
                </div>
            </div>
            <?php wp_footer(); ?>
        </body>
        </html>
        <?php
    }

    /**
     * Render the content side of the two-column (split) layout.
     * Shows: optional image, heading, subtext, bullet benefits.
     * Uses bg_image_url as a fallback if no two-col-specific image is set.
     */
    private function render_two_col_side(): void {
        $img      = esc_url( (string) ( Options::get( 'sms_login_two_col_image_url', '' ) ?: Options::get( 'sms_login_bg_image_url', '' ) ) );
        $bg_color = sanitize_hex_color( (string) Options::get( 'sms_login_two_col_bg_color', '#0a0a0a' ) ) ?: '#0a0a0a';
        $heading  = (string) Options::get( 'sms_login_two_col_heading', '' );
        $subtext  = (string) Options::get( 'sms_login_two_col_subtext', '' );
        $benefits = (array) Options::get( 'sms_login_two_col_benefits', [] );
        $benefits = array_values( array_filter( array_map( 'strval', $benefits ), function ( $b ) {
            return trim( $b ) !== '';
        } ) );
        // simple {site_name} substitution for subtext/heading
        $site = (string) ( get_option( 'blogname' ) ?: '' );
        $heading = str_replace( '{site_name}', $site, $heading );
        $subtext = str_replace( '{site_name}', $site, $subtext );
        ?>
        <aside class="ssl-page__visual ssl-aside" style="background-color:<?php echo esc_attr( $bg_color ); ?>;<?php echo esc_attr( $img ? 'background-image:url(' . $img . ');background-size:cover;background-position:center;' : '' ); ?>">
            <div class="ssl-aside__inner">
                <?php if ( $heading !== '' ) : ?>
                    <h2 class="ssl-aside__heading"><?php echo esc_html( $heading ); ?></h2>
                <?php endif; ?>
                <?php if ( $subtext !== '' ) : ?>
                    <p class="ssl-aside__subtext"><?php echo esc_html( $subtext ); ?></p>
                <?php endif; ?>
                <?php if ( ! empty( $benefits ) ) : ?>
                    <ul class="ssl-aside__benefits">
                        <?php foreach ( array_slice( $benefits, 0, 5 ) as $b ) : ?>
                            <li><?php echo esc_html( $b ); ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </aside>
        <?php
    }

    public function maybe_inject_popup(): void {
        if ( ! Options::get( 'sms_login_enabled', true ) ) {
            return;
        }
        if ( is_user_logged_in() ) {
            return;
        }
        $logo   = esc_url( \Nabz\Support\LoginLogo::url() );
        $labels = $this->labels();

        // مودال همیشه (در هر دو حالت) تزریق می‌شود تا هر تریگر [data-nabz-login] کار کند.
        ?>
        <div class="nabz-modal" hidden>
            <div class="nabz-modal__backdrop" data-close></div>
            <div class="nabz-modal__box" role="dialog" aria-modal="true">
                <button type="button" class="nabz-modal__close" data-close aria-label="بستن">×</button>
                <?php $this->form_markup( $logo, $labels ); ?>
            </div>
        </div>
        <?php
    }

    /**
     * Inject the "login to get a discount" CTA box. Renders when SMS login + the
     * CTA are enabled, the current page is one of the selected targets, and the
     * visitor's login state is configured to see it. Guests get a login button
     * (modal or dedicated page, per display mode); logged-in users get text only.
     * Reveal timing (immediate / after N px scroll / after N seconds) is applied
     * client-side via data attributes.
     */
    public function maybe_inject_product_cta(): void {
        if ( ! Options::get( 'sms_login_enabled', true ) ) {
            return;
        }
        if ( ! Options::get( 'product_login_cta_enabled', false ) ) {
            return;
        }
        // در صفحهٔ اختصاصی ورود نمایش داده نشود.
        if ( $this->is_login_page_request() ) {
            return;
        }

        $logged = is_user_logged_in();
        $show_guest = (bool) Options::get( 'product_login_cta_show_guest', true );
        $show_user  = (bool) Options::get( 'product_login_cta_show_user', false );
        if ( ( $logged && ! $show_user ) || ( ! $logged && ! $show_guest ) ) {
            return;
        }
        if ( ! $this->cta_page_matches( (array) Options::get( 'product_login_cta_pages', [ 'product' ] ) ) ) {
            return;
        }

        $position = Options::get( 'product_login_cta_position', 'right' ) === 'left' ? 'left' : 'right';
        $icon     = sanitize_key( (string) Options::get( 'product_login_cta_icon', 'tag' ) ) ?: 'tag';
        $discount = (int) Options::get( 'product_login_cta_discount', 10 );
        $text_raw = (string) Options::get( $logged ? 'product_login_cta_text_user' : 'product_login_cta_text', '' );

        // برای کاربر واردشده، یک کد تخفیف یک‌بارمصرف مخصوص خودش ساخته می‌شود.
        $coupon_code = $logged ? $this->ensure_user_coupon( get_current_user_id(), $discount ) : '';
        // کد همیشه جداگانه همراه دکمه کپی رندر می‌شود. جای‌نگهدار قدیمی
        // برای سازگاری از متن حذف می‌شود تا کد دوبار نمایش داده نشود.
        if ( $logged ) {
            $text_raw = str_replace( '{code}', '', $text_raw );
        }

        $text = str_replace( [ '{discount}', '{n}' ], number_format_i18n( $discount ), $text_raw );
        $text = trim( (string) preg_replace( '/\s{2,}/u', ' ', $text ) );
        $btn      = (string) Options::get( 'product_login_cta_button', '' ) ?: 'ورود';

        // Reveal trigger (client-side).
        $trig_type  = (string) Options::get( 'product_login_cta_trigger', 'immediate' );
        $trig_type  = in_array( $trig_type, [ 'immediate', 'scroll', 'time' ], true ) ? $trig_type : 'immediate';
        $trig_value = max( 0, (int) Options::get( 'product_login_cta_trigger_value', 0 ) );

        // در حالت «صفحه اختصاصی» به صفحهٔ ورود می‌رود، در غیر این صورت مودال باز می‌شود.
        $display = (string) Options::get( 'sms_login_display_mode', 'popup' );
        if ( $display === 'page' ) {
            $login_trigger = 'data-nabz-href="' . esc_url( $this->login_url_for_current_request() ) . '"';
        } else {
            $login_trigger = 'data-nabz-login';
        }
        ?>
        <div class="nabz-prod-cta nabz-prod-cta--<?php echo esc_attr( $position ); ?>"
             data-nabz-prod-cta
             data-trigger="<?php echo esc_attr( $trig_type ); ?>"
             data-trigger-value="<?php echo esc_attr( (string) $trig_value ); ?>" hidden>
            <button type="button" class="nabz-prod-cta__dismiss" data-nabz-cta-dismiss aria-label="بستن">×</button>
            <span class="nabz-prod-cta__icon"><?php echo wp_kses( \Nabz\Support\Icons::get( $icon ), \Nabz\Support\Icons::allowed_html() ); ?></span>
            <div class="nabz-prod-cta__body">
                <p class="nabz-prod-cta__text"><?php echo esc_html( $text ); ?></p>
                <?php if ( $logged && $coupon_code !== '' ) : ?>
                <div class="nabz-prod-cta__code">
                    <code data-nabz-cta-code><?php echo esc_html( $coupon_code ); ?></code>
                    <button type="button" class="nabz-prod-cta__copy" data-nabz-cta-copy aria-label="کپی کد تخفیف" title="کپی کد تخفیف">
                        <svg class="nabz-prod-cta__copy-ico nabz-prod-cta__copy-ico--copy" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect>
                            <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path>
                        </svg>
                        <svg class="nabz-prod-cta__copy-ico nabz-prod-cta__copy-ico--done" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <polyline points="20 6 9 17 4 12"></polyline>
                        </svg>
                    </button>
                </div>
                <?php endif; ?>
                <?php if ( ! $logged ) : ?>
                <button type="button" class="nabz-prod-cta__btn" <?php echo $login_trigger; // phpcs:ignore ?>>
                    <?php echo esc_html( $btn ); ?>
                </button>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Generate (or reuse) a single-use percent coupon tied to one logged-in user.
     * Repeated CTA renders reuse the same short code (including legacy offers).
     * Restricted to the user's email and limited to a single use.
     */
    private function ensure_user_coupon( int $user_id, int $discount ): string {
        if ( $user_id <= 0 || ! function_exists( 'wc_get_coupon_id_by_code' ) ) {
            return '';
        }
        $user = get_userdata( $user_id );
        if ( ! $user ) {
            return '';
        }
        $legacy_code = strtoupper( 'WELCOME-' . substr( md5( 'nabz_cta|' . $user_id ), 0, 6 ) );
        return CouponCodes::get_or_create( 'welcome:' . $user_id, $legacy_code, static function ( \WC_Coupon $coupon ) use ( $discount, $user ): void {
            $coupon->set_discount_type( 'percent' );
            $coupon->set_amount( max( 0, min( 100, $discount ) ) );
            $coupon->set_individual_use( true );
            $coupon->set_usage_limit( 1 );
            $coupon->set_usage_limit_per_user( 1 );
            if ( $user->user_email ) {
                $coupon->set_email_restrictions( [ $user->user_email ] );
            }
            $coupon->set_date_expires( time() + 30 * DAY_IN_SECONDS );
        } );
    }

    /**
     * Whether the current request matches one of the selected CTA page targets.
     *
     * @param array<int,string> $pages
     */
    private function cta_page_matches( array $pages ): bool {
        if ( empty( $pages ) ) {
            return false;
        }
        if ( in_array( 'everywhere', $pages, true ) ) {
            return true;
        }
        foreach ( $pages as $p ) {
            switch ( $p ) {
                case 'product':
                    if ( function_exists( 'is_product' ) && is_product() ) { return true; }
                    break;
                case 'shop':
                    if ( function_exists( 'is_shop' ) && is_shop() ) { return true; }
                    break;
                case 'cart':
                    if ( function_exists( 'is_cart' ) && is_cart() ) { return true; }
                    break;
                case 'checkout':
                    if ( function_exists( 'is_checkout' ) && is_checkout() ) { return true; }
                    break;
                case 'home':
                    if ( is_front_page() || is_home() ) { return true; }
                    break;
                case 'blog':
                    if ( is_singular( 'post' ) || ( is_home() && ! is_front_page() ) ) { return true; }
                    break;
            }
        }
        return false;
    }

    public function shortcode( $atts ): string {
        if ( ! Options::get( 'sms_login_enabled', true ) ) {
            return '';
        }
        if ( is_user_logged_in() ) {
            return '<div class="nabz-auth nabz-auth--inline"><p style="text-align:center">شما وارد شده‌اید.</p></div>';
        }
        $logo = esc_url( \Nabz\Support\LoginLogo::url() );
        $labels = $this->labels();
        ob_start();
        $this->form_markup( $logo, $labels );
        return (string) ob_get_clean();
    }

    private function form_markup( string $logo, array $labels ): void {
        $method         = (string) Options::get( 'sms_login_auth_method', 'otp' );
        $render_fields  = $this->registration_fields();
        $field_meta = [
            'first_name' => [ 'label' => $labels['first_name'], 'type' => 'text',  'autocomplete' => 'given-name',  'required' => false ],
            'last_name'  => [ 'label' => $labels['last_name'],  'type' => 'text',  'autocomplete' => 'family-name', 'required' => false ],
            'email'      => [ 'label' => $labels['email'],      'type' => 'email', 'autocomplete' => 'email',       'required' => false ],
        ];
        foreach ( CustomRegistrationFields::form_fields() as $id => $field ) {
            $field_meta[ $id ] = [
                'label'        => $field['label'],
                'type'         => 'select',
                'autocomplete' => 'off',
                'options'      => $field['options'],
                'required'     => ! empty( $field['required'] ),
            ];
        }
        LoginFormView::render( $logo, $labels, $method, $render_fields, $field_meta );
    }

    /* ============================================================
     * AJAX
     * ============================================================ */

    public function ajax_lookup_mobile(): void {
        check_ajax_referer( 'nabz_login', '_wpnonce' );
        $this->reject_when_disabled();
        $retry_after = $this->consume_local_limit( 'lookup_ip', $this->client_ip(), 15, 5 * MINUTE_IN_SECONDS );
        if ( $retry_after > 0 ) {
            $this->send_rate_limit( $retry_after );
        }
        $mobile = $this->normalize_mobile( $_POST['mobile'] ?? '' );
        if ( $mobile === '' ) {
            wp_send_json_error( [ 'msg' => 'شماره موبایل معتبر نیست.', 'code' => 'invalid_mobile' ] );
        }
        // Account existence must not be disclosed before the caller proves
        // ownership of the mobile number. Current clients use the smart flow.
        wp_send_json_success( [ 'exists' => null, 'mode' => 'smart' ] );
    }

    public function ajax_request_otp(): void {
        check_ajax_referer( 'nabz_login', '_wpnonce' );
        $this->reject_when_disabled();
        $this->reject_when_otp_disabled();
        $mobile = $this->normalize_mobile( $_POST['mobile'] ?? '' );
        if ( $mobile === '' ) {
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
        $mode = isset( $_POST['mode'] ) ? sanitize_key( (string) $_POST['mode'] ) : 'login';
        $mode = in_array( $mode, [ 'login', 'register', 'smart' ], true ) ? $mode : 'login';
        // Send uniformly for login/register/smart. Existence is checked only
        // after a valid OTP, preventing unauthenticated account enumeration.

        $challenge_id = isset( $_POST['challenge_id'] )
            ? sanitize_text_field( wp_unslash( $_POST['challenge_id'] ) )
            : '';

        /** @var Client $client */
        $client = $this->c->get( Client::class );
        $resp   = $client->otp_request( $mobile, $challenge_id );

        if ( ! $resp['ok'] || ! is_array( $resp['body'] ?? null ) ) {
            Logger::error( 'otp_provider_send', 'ارسال کد تأیید از سرویس OTP ناموفق بود.', [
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
        wp_send_json_success( [
            'msg'          => $challenge_id !== '' ? 'کد تأیید دوباره پیامک شد.' : 'کد تأیید برای شما پیامک شد.',
            'challenge_id' => (string) $body['challenge_id'],
            'expires_in'   => isset( $body['expires_in_seconds'] ) ? max( 0, (int) $body['expires_in_seconds'] ) : null,
            'retry_after'  => max( 1, (int) ( $body['retry_after_seconds'] ?? 30 ) ),
            'already'      => empty( $body['sent'] ),
        ] );
    }

    public function ajax_verify_otp(): void {
        check_ajax_referer( 'nabz_login', '_wpnonce' );
        $this->reject_when_disabled();
        $this->reject_when_otp_disabled();
        $mobile = $this->normalize_mobile( $_POST['mobile'] ?? '' );
        $code   = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
        $mode   = isset( $_POST['mode'] ) ? sanitize_key( (string) $_POST['mode'] ) : 'login';
        $mode   = in_array( $mode, [ 'login', 'register', 'smart' ], true ) ? $mode : 'login';

        $challenge_id = isset( $_POST['challenge_id'] )
            ? sanitize_text_field( wp_unslash( $_POST['challenge_id'] ) )
            : '';
        if ( $mobile === '' || ! preg_match( '/^[0-9]{6}$/D', $code ) || $challenge_id === '' ) {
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
            Logger::warn( 'otp_provider_verify', 'کد تأیید توسط سرویس OTP رد شد.', [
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
        $existing = $this->find_user( $mobile );

        if ( $existing && Options::get( 'sms_login_auth_method', 'otp' ) === 'password' ) {
            wp_send_json_error( [ 'msg' => 'این شماره حساب دارد؛ با ایمیل یا موبایل و رمز عبور وارد شوید.', 'code' => 'password_required' ] );
        }

        // smart mode: login if exists, offer register if new.
        if ( $mode === 'smart' ) {
            if ( $existing ) {
                wp_send_json_success( $this->authenticated_login_payload( $existing, $mobile ) );
            }
            wp_send_json_success( $this->registration_after_verified_mobile( $mobile ) );
        }

        if ( $mode === 'login' ) {
            if ( ! $existing ) {
                wp_send_json_error( [ 'msg' => 'این شماره ثبت‌نشده است.', 'code' => 'not_found' ] );
            }
            wp_send_json_success( $this->authenticated_login_payload( $existing, $mobile ) );
        }

        // mode === register
        if ( $existing ) {
            wp_send_json_error( [ 'msg' => 'این شماره قبلاً ثبت‌نام شده است.', 'code' => 'already_registered' ] );
        }
        wp_send_json_success( $this->registration_after_verified_mobile( $mobile ) );
    }

    public function ajax_complete_profile(): void {
        check_ajax_referer( 'nabz_login', '_wpnonce' );
        $this->reject_when_disabled();
        $mobile = $this->normalize_mobile( $_POST['mobile'] ?? '' );
        $token  = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
        $profile_user  = $mobile !== '' ? $this->profile_user_from_token( $mobile, $token ) : null;
        $register_flow = ! $profile_user && $this->register_token_is_valid( $mobile, $token );
        if ( $mobile === '' || ( ! $profile_user && ! $register_flow ) ) {
            wp_send_json_error( [ 'msg' => 'نشست تکمیل حساب منقضی شده — لطفاً مجدداً تلاش کنید.', 'code' => 'token_expired' ] );
        }
        if ( $register_flow && $this->find_user( $mobile ) ) {
            wp_send_json_error( [ 'msg' => 'این شماره قبلاً ثبت‌نام شده است. وارد شوید.', 'code' => 'already_registered' ] );
        }

        $data = [];
        foreach ( ProfileFields::optional() as $field ) {
            $data[ $field ] = isset( $_POST[ 'reg_' . $field ] )
                ? (string) wp_unslash( $_POST[ 'reg_' . $field ] )
                : '';
        }
        $custom_data = CustomRegistrationFields::validate_request( $_POST );
        if ( is_wp_error( $custom_data ) ) {
            $this->send_profile_error( $custom_data );
        }

        if ( $profile_user ) {
            $updated = ProfileFields::update_missing( $profile_user, $data );
            if ( is_wp_error( $updated ) ) {
                $this->send_profile_error( $updated );
            }
            CustomRegistrationFields::save_user( $updated->ID, $custom_data, true );
            $this->consume_profile_token( $mobile );
            $this->sign_in( $updated );
            wp_send_json_success( [ 'msg' => 'اطلاعات حساب ذخیره شد.', 'redirect' => $this->safe_redirect() ] );
        }

        $clean = ProfileFields::validate( $data, ProfileFields::optional() );
        if ( is_wp_error( $clean ) ) {
            $this->send_profile_error( $clean );
        }

        $clean['password'] = isset( $_POST['reg_password'] ) && is_string( $_POST['reg_password'] ) ? wp_unslash( $_POST['reg_password'] ) : '';
        if ( $clean['password'] !== '' && Options::get( 'sms_login_password_strength_enabled', true ) ) {
            $err = $this->validate_password_strength( $clean['password'] );
            if ( $err !== null ) {
                wp_send_json_error( [ 'msg' => $err, 'field' => 'reg_password', 'code' => 'weak_password' ] );
            }
        }
        $result = $this->create_verified_account( $mobile, $token, $clean, $custom_data );
        if ( is_wp_error( $result ) ) {
            $this->send_profile_error( $result );
        }
        $user = $result['user'];
        $checkout = $result['checkout'];
        // Checkout authenticates after the order, preserving its guest nonce and form state.
        if ( ! $checkout ) {
            $this->sign_in( $user );
        }
        wp_send_json_success( [ 'msg' => 'حساب شما با موفقیت ساخته شد.', 'redirect' => $this->safe_redirect(), 'checkout' => $checkout ] );
    }

    /** Serialize token consumption and uniqueness across simultaneous form submissions. */
    private function create_verified_account( string $mobile, string $token, array $clean, array $custom_data ) {
        global $wpdb;
        $keys = [ 'phone:' . $mobile ];
        if ( ! empty( $clean['email'] ) ) {
            $keys[] = 'email:' . strtolower( $clean['email'] );
        }
        sort( $keys );
        $locks = [];
        try {
            foreach ( $keys as $key ) {
                $lock = 'nabz_registration_' . $this->security_fingerprint( $key );
                if ( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $lock ) ) !== '1' ) {
                    return new \WP_Error( 'registration_busy', 'ثبت‌نام در حال پردازش است؛ کمی بعد دوباره تلاش کنید.' );
                }
                $locks[] = $lock;
            }
            if ( ! $this->register_token_is_valid( $mobile, $token ) ) {
                return new \WP_Error( 'token_expired', 'نشست ثبت‌نام منقضی شده است؛ دوباره کد تأیید دریافت کنید.' );
            }
            if ( $this->find_user( $mobile ) ) {
                return new \WP_Error( 'already_registered', 'این شماره قبلاً ثبت‌نام شده است. وارد شوید.' );
            }
            if ( ! empty( $clean['email'] ) && email_exists( $clean['email'] ) ) {
                return new \WP_Error( 'email_exists', 'این ایمیل قبلاً برای حساب دیگری ثبت شده است.', [ 'field' => 'email' ] );
            }
            $user = $this->create_user( $mobile, $clean );
            if ( ! $user ) {
                return new \WP_Error( 'registration_failed', 'ساخت حساب کاربری ناموفق بود.' );
            }
            CustomRegistrationFields::save_user( $user->ID, $custom_data );
            $checkout = $this->register_token_is_checkout( $mobile );
            $this->consume_register_token( $mobile );
            return [ 'user' => $user, 'checkout' => $checkout ];
        } finally {
            foreach ( array_reverse( $locks ) as $lock ) {
                $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
            }
        }
    }

    /** Return the same 0–4 score shown by the registration password meter. */
    private function password_strength_score( string $pwd ): int {
        if ( $pwd === '' ) {
            return 0;
        }
        $length = function_exists( 'mb_strlen' )
            ? mb_strlen( $pwd, 'UTF-8' )
            : ( preg_match_all( '/./us', $pwd, $matches ) ?: 0 );
        $score  = 0;
        if ( $length >= 8 ) {
            $score++;
        }
        if ( $length >= 12 ) {
            $score++;
        }
        if ( preg_match( '/[0-9]/', $pwd ) && preg_match( '/[A-Za-z\x{0600}-\x{06FF}]/u', $pwd ) ) {
            $score++;
        }
        if ( preg_match( '/[^A-Za-z0-9\x{0600}-\x{06FF}\s]/u', $pwd ) ) {
            $score++;
        }
        return min( $score, 4 );
    }

    /** Validate an explicitly supplied password against the medium threshold. */
    private function validate_password_strength( string $pwd ): ?string {
        if ( $this->password_strength_score( $pwd ) < 2 ) {
            return 'رمز عبور باید حداقل قدرت متوسط داشته باشد.';
        }
        return null;
    }

    private function client_ip(): string {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';
        return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : 'unknown';
    }

    /** Keep already-issued nonces/tokens from bypassing the master login switch. */
    private function reject_when_disabled(): void {
        if ( ! Options::get( 'sms_login_enabled', true ) ) {
            wp_send_json_error( [
                'msg'  => 'سرویس ورود پیامکی غیرفعال است.',
                'code' => 'disabled',
            ], 403 );
        }
    }

    /** OTP endpoints must follow the selected authentication method. */
    private function reject_when_otp_disabled(): void {
        if ( Options::get( 'sms_login_auth_method', 'otp' ) === 'password'
            && ( ! isset( $_POST['mode'] ) || $_POST['mode'] !== 'register' ) ) {
            wp_send_json_error( [
                'msg'  => 'ورود با کد یکبارمصرف غیرفعال است.',
                'code' => 'otp_disabled',
            ], 403 );
        }
    }

    private function security_fingerprint( string $value ): string {
        return substr( hash_hmac( 'sha256', $value, wp_salt( 'auth' ) ), 0, 20 );
    }

    private function mobile_transient_key( string $prefix, string $mobile ): string {
        return $prefix . $this->security_fingerprint( $mobile );
    }

    /**
     * Small storefront-side guard. The backend's PostgreSQL limiter remains
     * authoritative across replicas; this keeps obvious floods out of PHP/API.
     * Returns zero when accepted or the required wait in seconds when blocked.
     */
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

    public function ajax_password_login(): void {
        check_ajax_referer( 'nabz_login', '_wpnonce' );
        $this->reject_when_disabled();
        $method = (string) Options::get( 'sms_login_auth_method', 'otp' );
        if ( ! in_array( $method, [ 'password', 'both' ], true ) ) {
            wp_send_json_error( [ 'msg' => 'ورود با رمز عبور غیرفعال است.' ] );
        }
        $raw = $_POST['identifier'] ?? $_POST['mobile'] ?? '';
        $identifier = is_string( $raw ) ? trim( wp_unslash( $raw ) ) : '';
        $email_login = strpos( $identifier, '@' ) !== false;
        $mobile = $email_login ? '' : $this->normalize_mobile( $identifier );
        $identity = $email_login ? strtolower( $identifier ) : $mobile;
        $pwd    = isset( $_POST['password'] ) && is_string( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : '';
        $retry_after = max(
            $this->consume_local_limit( 'password_ip', $this->client_ip(), 30, 15 * MINUTE_IN_SECONDS ),
            $this->consume_local_limit( $email_login ? 'password_email' : 'password_mobile', $identity, 5, 15 * MINUTE_IN_SECONDS )
        );
        if ( $retry_after > 0 ) {
            $this->send_rate_limit( $retry_after );
        }
        $user = $email_login
            ? ( is_email( $identifier ) ? get_user_by( 'email', $identifier ) : false )
            : ( $mobile !== '' ? $this->find_user( $mobile ) : null );
        if ( $user && $email_login && ProfileFields::email_is_missing( $user ) ) {
            $user = null;
        }
        if ( defined( 'NABZ_DEV' ) && NABZ_DEV ) {
            Logger::info( 'dev_pwd_login', '[DEV] نتیجه جست‌وجوی کاربر ثبت شد.', [
                'mobile_hash' => $this->security_fingerprint( $mobile ),
                'found'       => (bool) $user,
            ] );
        }
        $password_valid = $user
            ? wp_check_password( $pwd, $user->user_pass, $user->ID )
            : wp_check_password( $pwd, '$wp$2y$12$L/Tt10cbTSYFxKo7GL1y5Ouh5IVrE.wGAl/UJ/1nXcjUbIAcZU.O2' );
        if ( ! $user || $pwd === '' || ! $password_valid ) {
            wp_send_json_error( [ 'msg' => 'ایمیل، شماره موبایل یا رمز عبور صحیح نیست.', 'code' => 'invalid_credentials' ] );
        }
        wp_send_json_success( $this->authenticated_login_payload( $user, $mobile ) );
    }

    /**
     * Send WordPress' native password-reset email without exposing whether an
     * address belongs to an account. The email link remains compatible with
     * core's one-time reset-key flow.
     */
    public function ajax_request_password_reset(): void {
        check_ajax_referer( 'nabz_login', '_wpnonce' );
        $this->reject_when_disabled();

        $raw_email = isset( $_POST['email'] ) && is_string( $_POST['email'] )
            ? trim( wp_unslash( $_POST['email'] ) )
            : '';
        $email = sanitize_email( $raw_email );
        if ( $email === '' || ! is_email( $raw_email ) ) {
            wp_send_json_error( [
                'msg'  => 'ایمیل واردشده معتبر نیست.',
                'code' => 'invalid_email',
            ] );
        }

        $retry_after = max(
            $this->consume_local_limit( 'password_reset_ip', $this->client_ip(), 10, 15 * MINUTE_IN_SECONDS ),
            $this->consume_local_limit( 'password_reset_email', strtolower( $email ), 3, 15 * MINUTE_IN_SECONDS )
        );
        if ( $retry_after > 0 ) {
            $this->send_rate_limit( $retry_after );
        }

        $user = get_user_by( 'email', $email );
        if ( ! $user || ProfileFields::email_is_missing( $user ) ) {
            // Do not disclose whether the email exists. Consume the same local
            // limits and return the same response as a real account.
            wp_send_json_success( [ 'msg' => 'اگر حسابی با این ایمیل وجود داشته باشد، لینک بازیابی برای شما ارسال می‌شود.' ] );
        }

        $result = retrieve_password( $email );
        if ( is_wp_error( $result ) ) {
            Logger::error( 'password_reset_email', 'ارسال ایمیل بازیابی رمز ناموفق بود.', [
                'email_hash' => $this->security_fingerprint( strtolower( $email ) ),
                'errors'     => $result->get_error_codes(),
            ] );
            wp_send_json_error( [
                'msg'  => 'ارسال ایمیل بازیابی رمز در حال حاضر ممکن نیست؛ کمی بعد دوباره تلاش کنید.',
                'code' => 'email_send_failed',
            ], 502 );
        }

        wp_send_json_success( [ 'msg' => 'اگر حسابی با این ایمیل وجود داشته باشد، لینک بازیابی برای شما ارسال می‌شود.' ] );
    }

    /** Enforce the administrator-selected strength policy on native reset forms. */
    public function validate_password_reset( $errors, $user ): void {
        if ( ! $errors instanceof \WP_Error || ! Options::get( 'sms_login_enabled', true ) || ! Options::get( 'sms_login_password_strength_enabled', true ) ) {
            return;
        }
        $password = isset( $_POST['pass1'] ) && is_string( $_POST['pass1'] )
            ? (string) wp_unslash( $_POST['pass1'] )
            : '';
        if ( $password !== '' ) {
            $message = $this->validate_password_strength( $password );
            if ( $message !== null && ! in_array( 'nabz_weak_password', $errors->get_error_codes(), true ) ) {
                $errors->add( 'nabz_weak_password', $message );
            }
        }
    }

    /* ============================================================
     * WooCommerce my-account integration
     * ============================================================ */

    public function maybe_redirect_myaccount(): void {
        if ( ! Options::get( 'sms_login_enabled', true ) ) {
            return;
        }
        if ( is_user_logged_in() ) {
            return;
        }
        if ( ! function_exists( 'is_account_page' ) || ! is_account_page() ) {
            return;
        }
        if ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url( 'lost-password' ) ) {
            return;
        }
        // فقط حالت «صفحه اختصاصی» از /my-account/ به صفحهٔ ورود هدایت می‌کند؛
        // حالت مدال روی همان صفحه باز می‌شود (interceptMyAccount در login.js).
        if ( (string) Options::get( 'sms_login_display_mode', 'popup' ) !== 'page' ) {
            return;
        }
        // Preserve the account destination through the dedicated login page so
        // a successful login returns the customer to My Account instead of
        // falling back to the home page.
        $target = $this->requested_redirect() ?: $this->current_request_url();
        wp_safe_redirect( add_query_arg( 'redirect_to', $target, self::login_url() ) );
        exit;
    }

    private bool $wc_login_buffering = false;

    public function wc_login_buffer_start(): void {
        if ( ! $this->should_replace_wc_form() ) {
            return;
        }
        ob_start();
        $this->wc_login_buffering = true;
    }

    public function wc_login_buffer_end(): void {
        if ( ! $this->wc_login_buffering ) {
            return;
        }
        // Discard WC's default login form output entirely and emit our SMS form instead.
        ob_end_clean();
        $this->wc_login_buffering = false;

        echo '<div class="nabz-auth-wrap" style="display:flex;justify-content:center;margin:24px 0;">';
        $logo   = esc_url( \Nabz\Support\LoginLogo::url() );
        $labels = $this->labels();
        $this->form_markup( $logo, $labels );
        echo '</div>';
    }

    private function should_replace_wc_form(): bool {
        if ( ! Options::get( 'sms_login_enabled', true ) ) {
            return false;
        }
        if ( is_user_logged_in() ) {
            return false;
        }
        // فرم لاگین همیشه مدال است؛ فرم پیش‌فرض ووکامرس با فرم ما جایگزین می‌شود.
        return true;
    }

    /* ============================================================
     * Helpers
     * ============================================================ */

    private function normalize_mobile( $raw ): string {
        $s = (string) wp_unslash( $raw );
        $s = strtr( $s, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ] );
        $m = preg_replace( '/[^0-9]/', '', $s );
        if ( $m === '' ) return '';
        // Normalize Iran formats: 989… → 09…, 9… → 09…
        if ( strlen( $m ) === 12 && strpos( $m, '98' ) === 0 ) {
            $m = '0' . substr( $m, 2 );
        } elseif ( strlen( $m ) === 10 && $m[0] === '9' ) {
            $m = '0' . $m;
        }
        if ( ! preg_match( '/^09\d{9}$/', $m ) ) {
            return '';
        }
        return $m;
    }

    private function find_user( string $mobile ): ?\WP_User {
        // WooCommerce + Digits/common profile meta, in local/international forms.
        $intl = '98' . substr( $mobile, 1 );
        $formats = [ $mobile, $intl, '+' . $intl, substr( $mobile, 1 ) ];
        foreach ( [ 'billing_phone', 'digits_phone', 'digits_phone_no', 'digt_phone', 'phone', 'mobile' ] as $meta_key ) {
            foreach ( $formats as $fmt ) {
                $users = get_users( [ 'meta_key' => $meta_key, 'meta_value' => $fmt, 'number' => 1 ] );
                if ( ! empty( $users ) ) return $users[0];
            }
        }

        // username با الگوی u_{digits} (حساب‌های ساخته‌شده توسط این پلاگین)
        $user = get_user_by( 'login', 'u_' . preg_replace( '/[^0-9]/', '', $mobile ) );
        return $user ?: null;
    }

    private function build_username( array $data, string $mobile ): string {
        $source = (string) Options::get( 'sms_login_username_source', 'phone' );
        $base   = '';

        switch ( $source ) {
            case 'first_name':
                // strict=true mirrors what wp_insert_user does internally
                $base = sanitize_user( $data['first_name'] ?? '', true );
                break;
            case 'last_name':
                $base = sanitize_user( $data['last_name'] ?? '', true );
                break;
            case 'name':
                $fn   = sanitize_user( $data['first_name'] ?? '', true );
                $ln   = sanitize_user( $data['last_name']  ?? '', true );
                $fn   = trim( $fn );
                $ln   = trim( $ln );
                $base = $fn !== '' && $ln !== '' ? $fn . '_' . $ln : $fn . $ln;
                break;
            case 'email':
                $email = sanitize_email( $data['email'] ?? '' );
                $base  = $email ? (string) strstr( $email, '@', true ) : '';
                break;
        }

        // fallback when strict sanitization strips all chars (e.g. Persian-only names)
        if ( strlen( $base ) < 3 ) {
            $base = 'u_' . preg_replace( '/[^0-9]/', '', $mobile );
        }

        $username = $base;
        $attempts = 0;
        while ( username_exists( $username ) && $attempts < 10 ) {
            $username = $base . '_' . wp_generate_password( 4, false, false );
            $attempts++;
        }

        return $username;
    }

    private function create_user( string $mobile, array $data ): ?\WP_User {
        $username = $this->build_username( $data, $mobile );

        $email = sanitize_email( (string) ( $data['email'] ?? '' ) );
        $placeholder_email = false;
        if ( $email === '' ) {
            $digits = preg_replace( '/[^0-9]/', '', $mobile );
            $email = 'nabz-' . ( $digits !== '' ? $digits : wp_generate_password( 12, false, false ) ) . '@nabz.invalid';
            $placeholder_email = true;
        }
        $pwd = (string) ( $data['password'] ?? '' );
        if ( $pwd === '' ) {
            $pwd = wp_generate_password( 32, true, true );
        }
        $uid = wp_insert_user( [
            'user_login'   => $username,
            'user_pass'    => $pwd,
            'user_email'   => $email,
            'first_name'   => $data['first_name'] ?? '',
            'last_name'    => $data['last_name']  ?? '',
            'display_name' => trim( ( $data['first_name'] ?? '' ) . ' ' . ( $data['last_name'] ?? '' ) ) ?: $username,
            'role'         => 'customer',
        ] );
        if ( is_wp_error( $uid ) ) {
            return null;
        }
        update_user_meta( $uid, 'billing_phone', $mobile );
        update_user_meta( $uid, 'phone', $mobile );
        update_user_meta( $uid, 'billing_first_name', $data['first_name'] ?? '' );
        update_user_meta( $uid, 'billing_last_name', $data['last_name'] ?? '' );
        update_user_meta( $uid, 'billing_email', $email );
        if ( $placeholder_email ) {
            ProfileFields::mark_placeholder_email( (int) $uid );
        }
        return get_user_by( 'id', $uid );
    }

    /** Existing users sign in immediately; optional profile fields never block login. */
    private function authenticated_login_payload( \WP_User $user, string $mobile ): array {
        $this->sign_in( $user );
        return [ 'msg' => 'با موفقیت وارد شدید…', 'redirect' => $this->safe_redirect() ];
    }

    /** Names, email and custom fields remain configurable and optional by default. */
    private function registration_fields(): array {
        $configured = (array) Options::get( 'sms_login_register_fields', ProfileFields::optional() );
        return array_values( array_merge(
            array_unique( array_intersect( ProfileFields::optional(), $configured ) ),
            CustomRegistrationFields::registration_field_ids()
        ) );
    }

    private function send_profile_error( \WP_Error $error ): void {
        $data  = $error->get_error_data();
        $field = is_array( $data ) && ! empty( $data['field'] ) ? (string) $data['field'] : '';
        if ( $field !== '' && strpos( $field, 'reg_' ) !== 0 ) {
            $field = 'reg_' . $field;
        }
        wp_send_json_error( [
            'msg'   => $error->get_error_message() ?: 'ذخیره اطلاعات حساب ناموفق بود.',
            'field' => $field,
            'code'  => $error->get_error_code(),
        ] );
    }

    private function sign_in( \WP_User $user ): void {
        wp_set_current_user( $user->ID );
        wp_set_auth_cookie( $user->ID, true );
        do_action( 'wp_login', $user->user_login, $user );
    }

    private function safe_redirect(): string {
        $to = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ) : '';
        if ( $to ) {
            $to = wp_validate_redirect( $to, home_url() );
        }
        return $to ?: home_url();
    }

    private function issue_register_token( string $mobile, bool $checkout = false ): string {
        $token = wp_generate_password( 32, false, false );
        set_transient( $this->mobile_transient_key( 'ssl_reg_', $mobile ), [ 'token' => $token, 'checkout' => $checkout ], 10 * MINUTE_IN_SECONDS );
        return $token;
    }

    /** Internal handoff shared by login and checkout, only after a successful OTP. */
    public function registration_after_verified_mobile( string $mobile, bool $checkout = false ): array {
        return [
            'register' => true,
            'mobile'   => $mobile,
            'token'    => $this->issue_register_token( $mobile, $checkout ),
            'fields'   => $this->registration_fields(),
        ];
    }

    private function register_token_is_valid( string $mobile, string $token ): bool {
        if ( $mobile === '' || $token === '' ) {
            return false;
        }
        $stored = get_transient( $this->mobile_transient_key( 'ssl_reg_', $mobile ) );
        $stored = is_array( $stored ) ? ( $stored['token'] ?? '' ) : $stored;
        return (bool) $stored && hash_equals( (string) $stored, $token );
    }

    private function register_token_is_checkout( string $mobile ): bool {
        $stored = get_transient( $this->mobile_transient_key( 'ssl_reg_', $mobile ) );
        return is_array( $stored ) && ! empty( $stored['checkout'] );
    }

    private function consume_register_token( string $mobile ): void {
        delete_transient( $this->mobile_transient_key( 'ssl_reg_', $mobile ) );
    }

    private function issue_profile_token( string $mobile, int $user_id ): string {
        $token = wp_generate_password( 32, false, false );
        set_transient( $this->mobile_transient_key( 'nabz_profile_', $mobile ), [
            'token'   => $token,
            'user_id' => $user_id,
        ], 10 * MINUTE_IN_SECONDS );
        return $token;
    }

    private function profile_user_from_token( string $mobile, string $token ): ?\WP_User {
        if ( $mobile === '' || $token === '' ) {
            return null;
        }
        $stored = get_transient( $this->mobile_transient_key( 'nabz_profile_', $mobile ) );
        if ( ! is_array( $stored ) || empty( $stored['token'] ) || empty( $stored['user_id'] ) ) {
            return null;
        }
        if ( ! hash_equals( (string) $stored['token'], $token ) ) {
            return null;
        }
        $user = get_user_by( 'id', (int) $stored['user_id'] );
        return $user ?: null;
    }

    private function consume_profile_token( string $mobile ): void {
        delete_transient( $this->mobile_transient_key( 'nabz_profile_', $mobile ) );
    }

}
