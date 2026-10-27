<?php
namespace Nabz\Cashback;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;

/**
 * Presents local cashback credit to WooCommerce as a protected virtual coupon.
 *
 * A coupon keeps the discount visible in both classic and block carts, lets
 * WooCommerce distribute it across line items, and avoids writing a public
 * shop_coupon post for every customer. The actual ledger debit is performed by
 * Lifecycle after the order has an immutable id.
 */
final class Cart {
    public const SESSION_KEY = 'nabz_cashback_use_wallet';

    private Service $service;
    private bool $syncing = false;

    public function __construct( Service $service ) {
        $this->service = $service;
    }

    public function register(): void {
        add_filter( 'woocommerce_get_shop_coupon_data', [ $this, 'virtual_coupon_data' ], 10, 2 );
        add_filter( 'woocommerce_coupon_is_valid', [ $this, 'validate_virtual_coupon' ], 10, 3 );
        add_filter( 'woocommerce_cart_totals_coupon_label', [ $this, 'coupon_label' ], 10, 2 );
        add_filter( 'woocommerce_order_item_get_name', [ $this, 'order_coupon_label' ], 10, 2 );
        add_filter( 'nabz_cashback_applied_amount', [ $this, 'applied_amount_irr' ], 10, 2 );
        add_action( 'woocommerce_before_calculate_totals', [ $this, 'sync_coupon' ], 5, 1 );
        // A wallet can change while a customer keeps checkout open (for
        // example, after another tab finishes an order). Refresh the virtual
        // coupon immediately before classic checkout creates its order and
        // during Store API draft updates so the order total and ledger debit
        // use the same current balance.
        add_action( 'woocommerce_before_checkout_process', [ $this, 'refresh_checkout_coupon' ], 1 );
        add_action( 'woocommerce_store_api_checkout_update_draft', [ $this, 'refresh_checkout_coupon' ], 1 );
        add_action( 'wp_ajax_nabz_cashback_toggle_wallet', [ $this, 'ajax_toggle' ] );
        add_action( 'wp_ajax_nopriv_nabz_cashback_toggle_wallet', [ $this, 'ajax_guest' ] );
    }

    /** Coupon code that cannot be guessed from the user id alone. */
    public static function coupon_code( int $user_id ): string {
        if ( $user_id <= 0 ) {
            return '';
        }
        $secret = function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : ( defined( 'AUTH_SALT' ) ? AUTH_SALT : 'nabz' );
        $token  = substr( hash_hmac( 'sha256', 'cashback|' . $user_id, $secret ), 0, 12 );
        return 'nbz-cashback-' . $user_id . '-' . $token;
    }

    /** Supply the in-memory coupon object only for the current logged-in user. */
    public function virtual_coupon_data( $data, $code ) {
        $user_id = get_current_user_id();
        if ( ! $this->service->enabled() || $user_id <= 0 || ! $this->is_wallet_code( (string) $code, $user_id ) ) {
            return $data;
        }

        $amount = max( 0.0, $this->service->from_irr( $this->service->spendable_balance_irr( $user_id ) ) );
        if ( $amount <= 0 ) {
            return $data;
        }

        return [
            'discount_type'         => 'fixed_cart',
            'amount'                => function_exists( 'wc_format_decimal' ) ? wc_format_decimal( $amount ) : (string) $amount,
            'individual_use'        => false,
            'usage_limit'           => 0,
            'usage_limit_per_user'  => 0,
            'limit_usage_to_x_items'=> null,
            'free_shipping'         => false,
            'exclude_sale_items'    => false,
            'email_restrictions'    => [],
        ];
    }

    /** Reject a copied/stale Nabz wallet coupon and every guest attempt. */
    public function validate_virtual_coupon( $valid, $coupon, $discounts = null ): bool {
        if ( ! is_object( $coupon ) || ! method_exists( $coupon, 'get_code' ) ) {
            return (bool) $valid;
        }
        $code = (string) $coupon->get_code();
        if ( strpos( $code, 'nbz-cashback-' ) !== 0 ) {
            return (bool) $valid;
        }
        $user_id = get_current_user_id();
        return $this->service->enabled()
            && $user_id > 0
            && $this->is_wallet_code( $code, $user_id )
            && $this->service->spendable_balance_irr( $user_id ) > 0;
    }

    public function coupon_label( string $label, $coupon ): string {
        if ( is_object( $coupon ) && method_exists( $coupon, 'get_code' ) && strpos( (string) $coupon->get_code(), 'nbz-cashback-' ) === 0 ) {
            return __( 'اعتبار کش‌بک', 'nabz-lite' );
        }
        return $label;
    }

    /** Keep the friendly label in order details and transactional emails. */
    public function order_coupon_label( string $name, $item ): string {
        if ( is_object( $item ) && is_a( $item, 'WC_Order_Item_Coupon' ) && method_exists( $item, 'get_code' ) ) {
            if ( strpos( (string) $item->get_code(), 'nbz-cashback-' ) === 0 ) {
                return __( 'اعتبار کش‌بک', 'nabz-lite' );
            }
        }
        return $name;
    }

    /** Apply/remove the virtual coupon before WooCommerce totals are calculated. */
    public function sync_coupon( $cart ): void {
        if ( $this->syncing || ! is_object( $cart ) || ! method_exists( $cart, 'has_discount' ) ) {
            return;
        }
        if ( is_admin() && ! wp_doing_ajax() ) {
            return;
        }

        $user_id = get_current_user_id();
        $this->remove_foreign_wallet_coupons( $cart, $user_id );
        if ( $user_id <= 0 ) {
            return;
        }
        $code = self::coupon_code( $user_id );
        if ( $code === '' ) {
            return;
        }

        $this->syncing = true;
        try {
            $should_use = $this->should_use_wallet()
                && $this->service->enabled()
                && $this->service->spendable_balance_irr( $user_id ) > 0;
            if ( $should_use && ! $cart->has_discount( $code ) ) {
                $cart->apply_coupon( $code );
            } elseif ( ! $should_use && $cart->has_discount( $code ) ) {
                $cart->remove_coupon( $code );
            }
        } finally {
            $this->syncing = false;
        }
    }

    /**
     * Rebuild the wallet coupon from the authoritative balance before checkout.
     *
     * WooCommerce may keep the same applied coupon code in the session while
     * its virtual amount was calculated earlier. Removing and applying the
     * account-bound code again makes `virtual_coupon_data()` read the latest
     * ledger balance before WooCommerce copies cart totals into an order.
     */
    public function refresh_checkout_coupon( ...$ignored ): void {
        if ( function_exists( 'wc_load_cart' ) && ( ! function_exists( 'WC' ) || ! WC()->cart ) ) {
            wc_load_cart();
        }
        if ( ! function_exists( 'WC' ) || ! WC()->cart || ! is_object( WC()->cart ) ) {
            return;
        }

        $cart = WC()->cart;
        if ( $this->syncing || ! method_exists( $cart, 'has_discount' ) ) {
            return;
        }

        $user_id = get_current_user_id();
        $this->remove_foreign_wallet_coupons( $cart, $user_id );
        if ( $user_id <= 0 ) {
            return;
        }
        $code = self::coupon_code( $user_id );
        if ( $code === '' ) {
            return;
        }

        $this->syncing = true;
        try {
            // Re-creating the virtual coupon is intentional. The current
            // balance may be lower or higher than the amount held by the
            // checkout page since its last totals calculation.
            if ( $cart->has_discount( $code ) && method_exists( $cart, 'remove_coupon' ) ) {
                $cart->remove_coupon( $code );
            }

            $should_use = $this->should_use_wallet()
                && $this->service->enabled()
                && $this->service->spendable_balance_irr( $user_id ) > 0;
            if ( $should_use && method_exists( $cart, 'apply_coupon' ) ) {
                $cart->apply_coupon( $code );
            }
        } finally {
            $this->syncing = false;
        }

        if ( method_exists( $cart, 'calculate_totals' ) ) {
            $cart->calculate_totals();
        }
        if ( method_exists( $cart, 'set_session' ) ) {
            $cart->set_session();
        }
    }

    public function ajax_guest(): void {
        wp_send_json_error( [
            'code'    => 'login_required',
            'message' => __( 'برای استفاده از کیف پول ابتدا وارد حسابتان شوید.', 'nabz-lite' ),
        ], 401 );
    }

    /** Nonce-protected wallet toggle used by both classic and block carts. */
    public function ajax_toggle(): void {
        check_ajax_referer( 'nabz_cashback_toggle', 'nonce' );
        $user_id = get_current_user_id();
        if ( $user_id <= 0 ) {
            $this->ajax_guest();
        }
        if ( ! $this->service->enabled() ) {
            wp_send_json_error( [
                'code'    => 'cashback_disabled',
                'message' => __( 'کش‌بک فعال نیست.', 'nabz-lite' ),
            ], 409 );
        }

        if ( function_exists( 'wc_load_cart' ) && ( ! function_exists( 'WC' ) || ! WC()->cart ) ) {
            wc_load_cart();
        }
        if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->cart ) {
            wp_send_json_error( [
                'code'    => 'cart_unavailable',
                'message' => __( 'سبد خرید در دسترس نیست. صفحه را تازه کنید.', 'nabz-lite' ),
            ], 409 );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- check_ajax_referer above authenticates the request.
        $use = isset( $_POST['use'] ) && in_array( (string) wp_unslash( $_POST['use'] ), [ '1', 'true', 'yes', 'on' ], true );
        WC()->session->set( self::SESSION_KEY, $use ? '1' : '0' );
        $this->sync_coupon( WC()->cart );
        WC()->cart->calculate_totals();
        if ( method_exists( WC()->cart, 'set_session' ) ) {
            WC()->cart->set_session();
        }

        $using = $use && WC()->cart->has_discount( self::coupon_code( $user_id ) );
        wp_send_json_success( [
            'using'      => $using,
            'balance'    => $this->service->format_irr( $this->service->balance_irr( $user_id ) ),
            'earning'    => $this->service->format_irr( $this->service->estimate_cart_irr( WC()->cart ) ),
            'message'    => $using
                ? __( 'اعتبار کیف پول روی سبد خرید اعمال شد.', 'nabz-lite' )
                : ( $use
                    ? __( 'اعتبار قابل استفاده‌ای برای این سبد وجود ندارد؛ باقیمانده در کیف پول شما حفظ می‌شود.', 'nabz-lite' )
                    : __( 'استفاده از اعتبار کیف پول برداشته شد.', 'nabz-lite' ) ),
        ] );
    }

    public function should_use_wallet(): bool {
        if ( ! function_exists( 'WC' ) || ! WC()->session ) {
            return false;
        }
        $stored = WC()->session->get( self::SESSION_KEY, null );
        if ( $stored === null ) {
            $stored = Options::get( 'cashback_auto_apply', false ) ? '1' : '0';
            WC()->session->set( self::SESSION_KEY, $stored );
        }
        return (string) $stored === '1';
    }

    /** Current cart discount for the storefront wallet card, in canonical IRR. */
    public function applied_amount_irr( $amount, $user_id ): int {
        $user_id = (int) $user_id;
        if ( $user_id <= 0 || $user_id !== get_current_user_id() || ! function_exists( 'WC' ) || ! WC()->cart ) {
            return max( 0, (int) $amount );
        }
        $code = self::coupon_code( $user_id );
        if ( ! WC()->cart->has_discount( $code ) || ! method_exists( WC()->cart, 'get_coupon_discount_amount' ) ) {
            return 0;
        }
        // WooCommerce stores the taxable part separately. `false` asks for the
        // customer's full discount, keeping the wallet debit equal to the order
        // total reduction when prices include tax.
        return $this->service->to_irr( max( 0.0, (float) WC()->cart->get_coupon_discount_amount( $code, false ) ) );
    }

    /** Amount represented by the Nabz coupon on a persisted order. */
    public function order_discount_irr( $order ): int {
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_items' ) ) {
            return 0;
        }
        $user_id = (int) $order->get_user_id();
        $currency = method_exists( $order, 'get_currency' ) ? (string) $order->get_currency() : null;
        $amount = 0.0;
        foreach ( $order->get_items( 'coupon' ) as $item ) {
            if ( ! is_object( $item ) || ! method_exists( $item, 'get_code' ) ) {
                continue;
            }
            $code = (string) $item->get_code();
            if ( strpos( $code, 'nbz-cashback-' ) !== 0 || ( $user_id > 0 && ! $this->is_wallet_code( $code, $user_id ) ) ) {
                continue;
            }
            $amount += method_exists( $item, 'get_discount' ) ? (float) $item->get_discount() : 0.0;
            $amount += method_exists( $item, 'get_discount_tax' ) ? (float) $item->get_discount_tax() : 0.0;
        }
        return $this->service->to_irr( $amount, $currency );
    }

    private function is_wallet_code( string $code, int $user_id ): bool {
        return hash_equals( self::coupon_code( $user_id ), function_exists( 'wc_format_coupon_code' ) ? wc_format_coupon_code( $code ) : strtolower( trim( $code ) ) );
    }

    /** Remove a wallet coupon left by a logout or account switch. */
    private function remove_foreign_wallet_coupons( $cart, int $user_id ): void {
        if ( ! method_exists( $cart, 'get_applied_coupons' ) || ! method_exists( $cart, 'remove_coupon' ) ) {
            return;
        }
        foreach ( (array) $cart->get_applied_coupons() as $code ) {
            $code = (string) $code;
            if ( strpos( $code, 'nbz-cashback-' ) !== 0 ) {
                continue;
            }
            if ( $user_id <= 0 || ! $this->is_wallet_code( $code, $user_id ) ) {
                $cart->remove_coupon( $code );
            }
        }
    }
}
