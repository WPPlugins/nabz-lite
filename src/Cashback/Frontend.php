<?php
namespace Nabz\Cashback;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;
use Nabz\Support\Dates;
use Nabz\Support\Icons;

/** Storefront presentation for the free cashback wallet. */
final class Frontend {
    private Service $service;
    private bool $cart_rendered = false;
    private bool $checkout_rendered = false;
    private bool $store_api_registered = false;
    private bool $product_rendered = false;

    public function __construct( Service $service ) {
        $this->service = $service;
    }

    public function register(): void {
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

        add_action( 'woocommerce_single_product_summary', [ $this, 'render_product_offer' ], 25 );
        add_action( 'woocommerce_before_add_to_cart_form', [ $this, 'render_product_offer' ], 8 );
        add_filter( 'woocommerce_available_variation', [ $this, 'variation_data' ], 10, 3 );
        add_action( 'woocommerce_before_shop_loop_item_title', [ $this, 'render_loop_badge' ], 8 );
        add_action( 'woocommerce_before_cart', [ $this, 'render_cart_wallet' ], 8 );
        add_action( 'woocommerce_cart_totals_before_order_total', [ $this, 'render_cart_earning_row' ], 8 );
        add_action( 'woocommerce_cart_totals_after_order_total', [ $this, 'render_cart_snapshot' ] );
        add_filter( 'woocommerce_update_order_review_fragments', [ $this, 'checkout_fragments' ] );
        add_action( 'woocommerce_before_checkout_form', [ $this, 'render_checkout_wallet' ], 8 );
        add_action( 'woocommerce_review_order_before_order_total', [ $this, 'render_checkout_earning_row' ], 8 );

        // Cart and Checkout Blocks do not run the classic template hooks.
        add_filter( 'render_block', [ $this, 'inject_woocommerce_block' ], 20, 3 );
        add_action( 'woocommerce_blocks_loaded', [ $this, 'register_store_api_extension' ] );
        add_action( 'rest_api_init', [ $this, 'register_store_api_extension' ], 5 );

        add_action( 'init', [ $this, 'register_account_endpoint' ] );
        add_filter( 'woocommerce_get_query_vars', [ $this, 'account_query_vars' ] );
        add_filter( 'woocommerce_account_menu_items', [ $this, 'account_menu_items' ] );
        add_action( 'woocommerce_account_cashback_endpoint', [ $this, 'render_account_endpoint' ] );
        add_action( 'woocommerce_account_dashboard', [ $this, 'render_account_dashboard' ], 12 );

        add_shortcode( 'nabz_cashback_balance', [ $this, 'shortcode_balance' ] );
        add_shortcode( 'nabz_cashback_offer', [ $this, 'shortcode_offer' ] );
        add_shortcode( 'nabz_cashback_wallet', [ $this, 'shortcode_wallet' ] );
        add_action( 'widgets_init', static function (): void {
            register_widget( CashbackWidget::class );
        } );

        add_action( 'wp_footer', [ $this, 'render_modal' ], 30 );
        add_action( 'wp_footer', [ $this, 'render_toggle_forms' ], 99 );
        add_action( 'admin_post_nabz_cashback_toggle_wallet', [ $this, 'handle_wallet_toggle' ] );
        add_action( 'admin_post_nopriv_nabz_cashback_toggle_wallet', [ $this, 'handle_wallet_toggle' ] );
    }

    public function enqueue_assets(): void {
        if ( ! $this->enabled() ) {
            return;
        }
        $css = NABZ_PATH . 'assets/css/cashback.css';
        $js  = NABZ_PATH . 'assets/js/cashback.js';
        $confirm_css = NABZ_PATH . 'assets/css/confirm-modal.css';
        $confirm_js  = NABZ_PATH . 'assets/js/confirm-modal.js';
        wp_enqueue_style( 'nabz-confirm-modal', NABZ_URL . 'assets/css/confirm-modal.css', [], is_readable( $confirm_css ) ? (string) filemtime( $confirm_css ) : NABZ_VERSION );
        wp_enqueue_script( 'nabz-confirm-modal', NABZ_URL . 'assets/js/confirm-modal.js', [], is_readable( $confirm_js ) ? (string) filemtime( $confirm_js ) : NABZ_VERSION, true );
        wp_enqueue_style(
            'nabz-cashback',
            NABZ_URL . 'assets/css/cashback.css',
            [],
            is_readable( $css ) ? (string) filemtime( $css ) : NABZ_VERSION
        );
        wp_enqueue_script(
            'nabz-cashback',
            NABZ_URL . 'assets/js/cashback.js',
            [ 'nabz-confirm-modal', 'jquery' ],
            is_readable( $js ) ? (string) filemtime( $js ) : NABZ_VERSION,
            true
        );

        $context = '';
        if ( function_exists( 'is_cart' ) && is_cart() ) {
            $context = 'cart';
        } elseif ( function_exists( 'is_checkout' ) && is_checkout() && ! is_order_received_page() ) {
            $context = 'checkout';
        }
        wp_localize_script( 'nabz-cashback', 'NabzCashback', [
            'percent'        => $this->percent(),
            'currencySymbol' => function_exists( 'get_woocommerce_currency_symbol' ) ? get_woocommerce_currency_symbol() : 'ریال',
            'currencyPosition' => (string) get_option( 'woocommerce_currency_pos', 'right_space' ),
            'priceDecimals'  => function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 0,
            'modalDelay'     => max( 0, min( 120, (int) $this->option( 'cashback_modal_delay_seconds', [], 3 ) ) ),
            'modalOnce'      => (bool) $this->option( 'cashback_modal_once_per_session', [], true ),
            'modalStorageKey'=> 'nabz_cashback_modal_seen_v1',
            'blockContext'   => $context,
            'blockWalletHtml'=> $context !== '' && (bool) $this->option( 'cashback_' . $context . '_widget', [ 'cashback_cart_widget_enabled' ], true )
                ? $this->wallet_markup( 'blocks-' . $context ) : '',
            'storeApiNamespace' => 'nabz-cashback',
            'walletCouponCode'  => is_user_logged_in() ? Cart::coupon_code( get_current_user_id() ) : '',
            'walletCouponLabel' => 'اعتبار کش‌بک',
            'i18n' => [
                'working' => 'در حال به‌روزرسانی…',
            ],
        ] );
    }

    public function render_product_offer(): void {
        if ( $this->product_rendered || ! (bool) $this->option( 'cashback_product_widget', [ 'cashback_product_badge_enabled' ], true ) ) {
            return;
        }
        global $product;
        if ( $product instanceof \WC_Product ) {
            $markup = $this->product_offer_markup( $product, 'single' );
            $this->product_rendered = $markup !== '';
            echo wp_kses( $markup, self::allowed_html() );
        }
    }

    public function variation_data( array $data, $product, $variation ): array {
        if ( $this->enabled() ) {
            $data['nabz_cashback_unit_estimate'] = $this->service->from_irr( $this->estimate_product( $variation ) );
        }
        return $data;
    }

    public function render_loop_badge(): void {
        if ( ! $this->enabled() || ! (bool) $this->option( 'cashback_loop_badge', [ 'cashback_product_badge_enabled' ], true ) ) {
            return;
        }
        global $product;
        if ( ! $product instanceof \WC_Product ) {
            return;
        }
        $amount = $this->estimate_product( $product );
        $label  = $amount > 0
            ? $this->format_plain( $amount ) . ' کش‌بک'
            : $this->format_percent() . '٪ کش‌بک';
        echo '<span class="nbz-cashback-badge nbz-cashback-badge--loop" role="note">';
        echo wp_kses( Icons::get( 'gift' ), Icons::allowed_html() );
        echo '<span class="nbz-cashback-badge__label">' . esc_html( $label ) . '</span></span>';
    }

    /** @param mixed $product */
    public function product_offer_markup( $product, string $context = 'shortcode' ): string {
        if ( ! $this->enabled() || ! $product instanceof \WC_Product ) {
            return '';
        }
        $amount = $this->estimate_product( $product );
        $copy   = (string) $this->option(
            'cashback_product_text',
            [ 'cashback_badge_text' ],
            'با این خرید {percent}٪ کش‌بک بگیرید'
        );
        $copy = $this->replace_copy( $copy, $amount, null, 'data-nbz-cashback-product-estimate' );
        $detail = $amount > 0
            ? 'پس از تکمیل سفارش، <span data-nbz-cashback-product-estimate>' . $this->format_amount( $amount ) . '</span> اعتبار برای خرید بعدی می‌گیرید.'
            : 'اعتبار پس از تکمیل سفارش به کیف پول شما اضافه و در خرید بعدی قابل استفاده می‌شود.';

        return '<aside class="nbz-cashback-offer nbz-cashback-offer--' . esc_attr( sanitize_html_class( $context ) ) . '" role="note" data-nbz-cashback-product-offer="' . (int) $product->get_id() . '" data-nbz-cashback-unit-estimate="' . esc_attr( (string) $this->service->from_irr( $amount ) ) . '">'
            . '<span class="nbz-cashback-offer__icon">' . Icons::get( 'gift' ) . '</span>'
            . '<span class="nbz-cashback-offer__copy"><strong>' . $copy . '</strong><small>' . wp_kses_post( $detail ) . '</small></span>'
            . '</aside>';
    }

    public function render_cart_wallet(): void {
        if ( $this->cart_rendered || ! (bool) $this->option( 'cashback_cart_widget', [ 'cashback_cart_widget_enabled' ], true ) ) {
            return;
        }
        $this->cart_rendered = true;
        echo wp_kses( $this->wallet_markup( 'cart' ), self::allowed_html() );
    }

    public function render_checkout_wallet(): void {
        if ( $this->checkout_rendered || ! (bool) $this->option( 'cashback_checkout_widget', [ 'cashback_cart_widget_enabled' ], true ) ) {
            return;
        }
        $this->checkout_rendered = true;
        echo wp_kses( $this->wallet_markup( 'checkout' ), self::allowed_html() );
    }

    public function render_cart_earning_row(): void {
        $this->render_earning_row( 'cart' );
    }

    public function render_checkout_earning_row(): void {
        $this->render_earning_row( 'checkout' );
    }

    /** Travels with WooCommerce's existing AJAX totals response, including zero/disabled carts. */
    public function render_cart_snapshot(): void {
        $markup = (bool) $this->option( 'cashback_cart_widget', [ 'cashback_cart_widget_enabled' ], true )
            ? $this->wallet_markup( 'cart' ) : '';
        echo '<tr hidden class="nbz-cashback-cart-snapshot"><td><template data-nbz-cashback-cart-snapshot>'
            . wp_kses( $markup, self::allowed_html() ) . '</template></td></tr>';
    }

    public function checkout_fragments( array $fragments ): array {
        $fragments['[data-nbz-cashback-wallet="checkout"]'] = (bool) $this->option( 'cashback_checkout_widget', [ 'cashback_cart_widget_enabled' ], true )
            ? wp_kses( $this->wallet_markup( 'checkout' ), self::allowed_html() ) : '';
        return $fragments;
    }

    private function render_earning_row( string $context ): void {
        $setting = $context === 'checkout' ? 'cashback_checkout_widget' : 'cashback_cart_widget';
        if ( ! $this->enabled() || ! (bool) $this->option( $setting, [ 'cashback_cart_widget_enabled' ], true ) ) {
            return;
        }
        $estimate = $this->estimate_cart();
        if ( $estimate <= 0 ) {
            return;
        }
        ?>
        <tr class="nbz-cashback-totals-row">
            <th>کش‌بک این خرید</th>
            <td data-title="کش‌بک این خرید"><strong data-nbz-cashback-estimate><?php echo wp_kses_post( $this->format_amount( $estimate ) ); ?></strong><small>پس از تکمیل سفارش؛ قابل استفاده در خرید بعدی</small></td>
        </tr>
        <?php
    }

    /** Full wallet card shared by hooks, blocks, shortcodes and the widget. */
    public function wallet_markup( string $context = 'shortcode' ): string {
        if ( ! $this->enabled() ) {
            return '';
        }
        $context_class = sanitize_html_class( $context );
        $estimate      = $this->estimate_cart();
        $copy          = $this->replace_copy(
            (string) $this->option( 'cashback_cart_text', [], 'بعد از تکمیل سفارش، {amount} برای خرید بعدی می‌گیرید.' ),
            $estimate
        );
        $title = (string) $this->option( 'cashback_account_title', [], 'کیف پول کش‌بک' );

        if ( ! is_user_logged_in() ) {
            $login = function_exists( 'wc_get_page_permalink' )
                ? add_query_arg( 'redirect_to', $this->current_url(), wc_get_page_permalink( 'myaccount' ) )
                : wp_login_url( $this->current_url() );
            return '<section class="nbz-cashback-wallet nbz-cashback-wallet--' . esc_attr( $context_class ) . ' nbz-cashback-wallet--guest" role="region" aria-label="کش‌بک فروشگاه" data-nbz-cashback-wallet="' . esc_attr( $context ) . '">'
                . '<span class="nbz-cashback-wallet__mark">' . Icons::get( 'gift' ) . '</span>'
                . '<div class="nbz-cashback-wallet__main"><strong>' . esc_html( $title ) . '</strong><p>' . $copy . '</p><small>برای دیدن موجودی و استفاده از اعتبار وارد حساب شوید.</small></div>'
                . '<a class="nbz-cashback-button nbz-cashback-button--ghost" href="' . esc_url( $login ) . '">ورود به حساب</a></section>';
        }

        $user_id = get_current_user_id();
        $balance = $this->balance( $user_id );
        $spendable = method_exists( $this->service, 'spendable_balance_irr' ) ? $this->service->spendable_balance_irr( $user_id ) : $balance;
        $applied = $this->applied_amount( $user_id );
        $using   = $this->wallet_requested();
        $expiry  = $this->next_expiry( $user_id );
        $is_account = strpos( $context, 'account' ) !== false || strpos( $context, 'widget' ) !== false;

        $status = '';
        if ( $applied > 0 ) {
            $status = '<div class="nbz-cashback-wallet__applied" role="status">' . Icons::get( 'check-circle' ) . '<span>' . $this->format_amount( $applied ) . ' از اعتبار روی این سفارش اعمال شد.</span></div>';
        } elseif ( $using && $spendable > 0 && ! $is_account ) {
            $status = '<div class="nbz-cashback-wallet__applied" role="status">' . Icons::get( 'check-circle' ) . '<span>استفاده از موجودی برای این سفارش فعال است.</span></div>';
        }

        $expiry_markup = '';
        if ( $expiry['date'] !== '' ) {
            $expiry_markup = '<span class="nbz-cashback-wallet__expiry">' . Icons::get( 'clock' )
                . '<span>' . ( $expiry['amount'] > 0 ? $this->format_amount( $expiry['amount'] ) . ' تا ' : 'نزدیک‌ترین انقضا: ' )
                . esc_html( $this->format_date( $expiry['date'] ) ) . '</span></span>';
        }

        $action = '';
        if ( $is_account ) {
            $cart_url = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' );
            $action = '<a class="nbz-cashback-button" href="' . esc_url( $cart_url ) . '">استفاده در سبد خرید</a>';
        } elseif ( $spendable > 0 || $applied > 0 ) {
            $form_id = $using ? 'nbz-cashback-remove-form' : 'nbz-cashback-apply-form';
            $action = '<button class="nbz-cashback-button' . ( $using ? ' nbz-cashback-button--ghost' : '' ) . '" type="submit" form="' . esc_attr( $form_id ) . '" data-nbz-cashback-wallet-toggle>'
                . esc_html( $using ? 'حذف اعتبار از سفارش' : 'استفاده از موجودی' ) . '</button>';
        }

        return '<section class="nbz-cashback-wallet nbz-cashback-wallet--' . esc_attr( $context_class ) . '" role="region" aria-label="کیف پول کش‌بک" data-nbz-cashback-wallet="' . esc_attr( $context ) . '">'
            . '<div class="nbz-cashback-wallet__head"><span class="nbz-cashback-wallet__mark">' . Icons::get( 'gift' ) . '</span><div><small>' . esc_html( $title ) . '</small><strong data-nbz-cashback-balance>' . $this->format_amount( $balance ) . '</strong></div></div>'
            . '<div class="nbz-cashback-wallet__main"><p>' . $copy . '</p>' . $status . $expiry_markup . '</div>'
            . '<div class="nbz-cashback-wallet__action">' . $action . '</div></section>';
    }

    public function inject_woocommerce_block( string $content, array $block, $instance = null ): string {
        if ( ! $this->enabled() || strpos( $content, 'data-nbz-cashback-wallet' ) !== false ) {
            return $content;
        }
        $name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
        if ( $name === 'woocommerce/product-price' && function_exists( 'is_product' ) && is_product()
            && ! $this->product_rendered && (bool) $this->option( 'cashback_product_widget', [ 'cashback_product_badge_enabled' ], true )
        ) {
            $product_id = (int) ( $instance->context['postId'] ?? $block['context']['postId'] ?? get_queried_object_id() );
            if ( $product_id === (int) get_queried_object_id() ) {
                $markup = $this->product_offer_markup( wc_get_product( $product_id ), 'single' );
                $this->product_rendered = $markup !== '';
                return $content . wp_kses( $markup, self::allowed_html() );
            }
        }
        if ( $name === 'woocommerce/cart' && (bool) $this->option( 'cashback_cart_widget', [ 'cashback_cart_widget_enabled' ], true ) ) {
            return '<div class="nbz-cashback-block-slot" data-nbz-cashback-block-slot="cart">' . $this->wallet_markup( 'blocks-cart' ) . '</div>' . $content;
        }
        if ( $name === 'woocommerce/checkout' && (bool) $this->option( 'cashback_checkout_widget', [ 'cashback_cart_widget_enabled' ], true ) ) {
            return '<div class="nbz-cashback-block-slot" data-nbz-cashback-block-slot="checkout">' . $this->wallet_markup( 'blocks-checkout' ) . '</div>' . $content;
        }
        return $content;
    }

    /** Expose live amounts on the Cart Store API response used by Woo Blocks. */
    public function register_store_api_extension(): void {
        if ( $this->store_api_registered || ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
            return;
        }
        $schema = 'Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\CartSchema';
        if ( ! class_exists( $schema ) ) {
            return;
        }
        $this->store_api_registered = true;
        woocommerce_store_api_register_endpoint_data( [
            'endpoint'        => $schema::IDENTIFIER,
            'namespace'       => 'nabz-cashback',
            'data_callback'   => [ $this, 'store_api_data' ],
            'schema_callback' => [ $this, 'store_api_schema' ],
            'schema_type'     => ARRAY_A,
        ] );
    }

    /** @return array<string,mixed> */
    public function store_api_data(): array {
        $enabled  = $this->enabled();
        $user_id  = get_current_user_id();
        // Keep the disabled state authoritative for Blocks as well as classic
        // templates. Existing ledger grants remain untouched, but a disabled
        // program must not advertise a spendable balance or a pending wallet
        // request through a stale Store API response.
        $balance  = $enabled && $user_id > 0 ? $this->balance( $user_id ) : 0;
        $estimate = $enabled ? $this->estimate_cart() : 0;
        return [
            'enabled'            => $enabled,
            'percent'            => $enabled ? $this->percent() : 0,
            'balance_irr'        => $balance,
            'balance_formatted'  => $this->format_plain( $balance ),
            'estimate_irr'       => $estimate,
            'estimate_formatted' => $this->format_plain( $estimate ),
            'wallet_requested'   => $enabled ? $this->wallet_requested() : false,
        ];
    }

    /** @return array<string,array<string,mixed>> */
    public function store_api_schema(): array {
        return [
            'enabled'            => [ 'description' => 'Whether Nabz cashback is enabled.', 'type' => 'boolean', 'readonly' => true ],
            'percent'            => [ 'description' => 'Cashback earning percentage.', 'type' => 'number', 'readonly' => true ],
            'balance_irr'        => [ 'description' => 'Customer balance in IRR.', 'type' => 'integer', 'readonly' => true ],
            'balance_formatted'  => [ 'description' => 'Localized customer balance.', 'type' => 'string', 'readonly' => true ],
            'estimate_irr'       => [ 'description' => 'Estimated cart earning in IRR.', 'type' => 'integer', 'readonly' => true ],
            'estimate_formatted' => [ 'description' => 'Localized estimated earning.', 'type' => 'string', 'readonly' => true ],
            'wallet_requested'   => [ 'description' => 'Whether wallet use is requested.', 'type' => 'boolean', 'readonly' => true ],
        ];
    }

    public function register_account_endpoint(): void {
        self::add_account_endpoint();
    }

    /** Register during normal init and directly from the activation hook. */
    public static function add_account_endpoint(): void {
        if ( function_exists( 'add_rewrite_endpoint' ) ) {
            add_rewrite_endpoint( 'cashback', EP_ROOT | EP_PAGES );
        }
    }

    public function account_query_vars( array $vars ): array {
        $vars['cashback'] = 'cashback';
        return $vars;
    }

    public function account_menu_items( array $items ): array {
        if ( ! $this->enabled() || ! (bool) $this->option( 'cashback_account_widget', [ 'cashback_account_enabled' ], true ) ) {
            return $items;
        }
        $label = (string) $this->option( 'cashback_account_title', [], 'کیف پول کش‌بک' );
        $out   = [];
        foreach ( $items as $key => $value ) {
            if ( $key === 'customer-logout' ) {
                $out['cashback'] = $label;
            }
            $out[ $key ] = $value;
        }
        if ( ! isset( $out['cashback'] ) ) {
            $out['cashback'] = $label;
        }
        return $out;
    }

    public function render_account_dashboard(): void {
        if ( ! $this->enabled() || ! is_user_logged_in() || ! (bool) $this->option( 'cashback_account_widget', [ 'cashback_account_enabled' ], true ) ) {
            return;
        }
        $url = function_exists( 'wc_get_account_endpoint_url' ) ? wc_get_account_endpoint_url( 'cashback' ) : '#';
        $summary = '<div class="nbz-cashback-account-summary">' . $this->wallet_markup( 'account-dashboard' )
            . '<a class="nbz-cashback-account-summary__link" href="' . esc_url( $url ) . '">مشاهده گردش کامل اعتبار</a></div>';
        echo wp_kses( $summary, self::allowed_html() );
    }

    public function render_account_endpoint(): void {
        if ( ! $this->enabled() || ! is_user_logged_in() ) {
            echo '<p class="nbz-cashback-empty">کش‌بک فروشگاه در حال حاضر فعال نیست.</p>';
            return;
        }
        $title        = (string) $this->option( 'cashback_account_title', [], 'کیف پول کش‌بک من' );
        $transactions = $this->transactions( get_current_user_id(), 20 );
        echo '<div class="nbz-cashback-account"><header class="nbz-cashback-account__header"><span>اعتبار وفاداری فروشگاه</span><h2>' . esc_html( $title ) . '</h2><p>اعتبار هر خرید پس از تکمیل سفارش ثبت می‌شود و می‌توانید آن را در سفارش‌های بعدی مصرف کنید.</p></header>';
        echo wp_kses( $this->wallet_markup( 'account' ), self::allowed_html() );
        echo '<section class="nbz-cashback-history" aria-labelledby="nbz-cashback-history-title"><div class="nbz-cashback-history__head"><div><span>گردش کیف پول</span><h3 id="nbz-cashback-history-title">تاریخچه اعتبار</h3></div><small>۲۰ رویداد آخر</small></div>';
        if ( empty( $transactions ) ) {
            echo '<div class="nbz-cashback-empty">هنوز تراکنشی ثبت نشده است. پس از اولین خرید واجد شرایط، اعتبار شما اینجا دیده می‌شود.</div>';
        } else {
            echo '<div class="nbz-cashback-history__table-wrap"><table><thead><tr><th>رویداد</th><th>مبلغ</th><th>تاریخ</th><th>انقضا</th></tr></thead><tbody>';
            foreach ( $transactions as $transaction ) {
                if ( ! is_array( $transaction ) ) {
                    continue;
                }
                $type   = $this->transaction_type( $transaction );
                $amount = $this->transaction_amount( $transaction );
                $date   = (string) ( $transaction['created_at'] ?? $transaction['occurred_at'] ?? '' );
                $expiry = (string) ( $transaction['expires_at'] ?? '' );
                $positive = $amount >= 0 && ! in_array( $type['key'], [ 'debit', 'redeemed', 'expire', 'expired', 'revoke', 'revoked' ], true );
                echo '<tr><td data-label="رویداد"><span class="nbz-cashback-history__type nbz-cashback-history__type--' . esc_attr( $type['tone'] ) . '">' . esc_html( $type['label'] ) . '</span></td>';
                echo '<td data-label="مبلغ"><strong class="nbz-cashback-history__amount nbz-cashback-history__amount--' . ( $positive ? 'plus' : 'minus' ) . '">' . esc_html( $positive ? '+' : '−' ) . wp_kses_post( $this->format_amount( abs( $amount ) ) ) . '</strong></td>';
                echo '<td data-label="تاریخ">' . esc_html( $this->format_date( $date ) ) . '</td><td data-label="انقضا">' . esc_html( $expiry !== '' ? $this->format_date( $expiry ) : 'بدون انقضا' ) . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section></div>';
    }

    public function shortcode_balance( $atts = [] ): string {
        if ( ! $this->enabled() ) {
            return '';
        }
        if ( ! is_user_logged_in() ) {
            return $this->wallet_markup( 'shortcode-balance' );
        }
        $balance = $this->balance( get_current_user_id() );
        return '<span class="nbz-cashback-balance-shortcode" role="status"><small>موجودی کش‌بک</small><strong>' . $this->format_amount( $balance ) . '</strong></span>';
    }

    public function shortcode_offer( $atts = [] ): string {
        if ( ! $this->enabled() ) {
            return '';
        }
        $atts = shortcode_atts( [ 'product_id' => 0 ], is_array( $atts ) ? $atts : [], 'nabz_cashback_offer' );
        $product = null;
        if ( ! empty( $atts['product_id'] ) && function_exists( 'wc_get_product' ) ) {
            $product = wc_get_product( absint( $atts['product_id'] ) );
        }
        if ( ! $product ) {
            global $product;
        }
        if ( $product instanceof \WC_Product ) {
            return $this->product_offer_markup( $product, 'shortcode' );
        }
        return '<aside class="nbz-cashback-offer nbz-cashback-offer--shortcode" role="note"><span class="nbz-cashback-offer__icon">' . Icons::get( 'gift' ) . '</span><span class="nbz-cashback-offer__copy"><strong>' . esc_html( $this->format_percent() ) . '٪ کش‌بک بگیرید</strong><small>پس از تکمیل خرید به کیف پول شما اضافه و در سفارش بعدی قابل استفاده می‌شود.</small></span></aside>';
    }

    public function shortcode_wallet( $atts = [] ): string {
        return $this->wallet_markup( 'shortcode-wallet' );
    }

    public function render_widget_content( string $view = 'balance' ): string {
        return $view === 'offer' ? $this->shortcode_offer() : $this->wallet_markup( 'widget' );
    }

    public function render_modal(): void {
        if ( ! $this->enabled() || ! (bool) $this->option( 'cashback_modal_enabled', [], true ) || is_admin() ) {
            return;
        }
        $show = ( function_exists( 'is_product' ) && is_product() )
            || ( function_exists( 'is_shop' ) && is_shop() )
            || ( function_exists( 'is_product_category' ) && is_product_category() )
            || ( function_exists( 'is_cart' ) && is_cart() );
        if ( ! (bool) apply_filters( 'nabz_cashback_should_show_modal', $show ) ) {
            return;
        }
        global $product;
        $amount = $product instanceof \WC_Product ? $this->estimate_product( $product ) : $this->estimate_cart();
        $title  = $this->replace_copy( (string) $this->option( 'cashback_modal_title', [], 'از هر خرید کش‌بک بگیرید' ), $amount );
        $body   = $this->replace_copy( (string) $this->option( 'cashback_modal_text', [], 'با تکمیل خرید، {percent}٪ به کیف پول شما برمی‌گردد و برای سفارش بعدی قابل استفاده است.' ), $amount );
        $button = (string) $this->option( 'cashback_modal_button_text', [], 'مشاهده سبد خرید' );
        $cart   = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' );
        ?>
        <div class="nbz-cashback-modal" data-nbz-cashback-modal hidden aria-hidden="true">
            <div class="nbz-cashback-modal__backdrop" data-nbz-cashback-modal-close></div>
            <section class="nbz-cashback-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="nbz-cashback-modal-title" tabindex="-1">
                <button class="nbz-cashback-modal__close" type="button" aria-label="بستن پیام کش‌بک" data-nbz-cashback-modal-close>×</button>
                <div class="nbz-cashback-modal__medal" aria-hidden="true"><?php echo wp_kses( Icons::get( 'gift' ), Icons::allowed_html() ); ?><span><?php echo esc_html( $this->format_percent() ); ?>٪</span></div>
                <span class="nbz-cashback-modal__eyebrow">هدیهٔ خرید بعدی شما</span>
                <h2 id="nbz-cashback-modal-title"><?php echo wp_kses_post( $title ); ?></h2>
                <p><?php echo wp_kses_post( nl2br( $body ) ); ?></p>
                <div class="nbz-cashback-modal__steps" aria-label="روش دریافت کش‌بک"><span><i>۱</i>خرید را تکمیل کنید</span><span><i>۲</i>اعتبار بگیرید</span><span><i>۳</i>در خرید بعدی خرج کنید</span></div>
                <a class="nbz-cashback-button" href="<?php echo esc_url( $cart ); ?>"><?php echo esc_html( $button ); ?></a>
                <button class="nbz-cashback-modal__later" type="button" data-nbz-cashback-modal-close>بعداً</button>
            </section>
        </div>
        <?php
    }

    public function render_toggle_forms(): void {
        if ( ! $this->enabled() || ! is_user_logged_in() ) {
            return;
        }
        foreach ( [ 'apply' => 1, 'remove' => 0 ] as $name => $apply ) {
            echo '<form id="nbz-cashback-' . esc_attr( $name ) . '-form" class="nbz-cashback-detached-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"';
            if ( ! $apply ) {
                echo ' data-nbz-confirm="اعتبار کش‌بک از این سفارش حذف شود؟ موجودی کیف پول شما حفظ می‌شود." data-nbz-confirm-title="حذف اعتبار از سفارش" data-nbz-confirm-button="حذف اعتبار" data-nbz-confirm-danger="true"';
            }
            echo '>';
            wp_nonce_field( 'nabz_cashback_toggle_wallet' );
            echo '<input type="hidden" name="action" value="nabz_cashback_toggle_wallet"><input type="hidden" name="apply" value="' . (int) $apply . '"><input type="hidden" name="redirect_to" value="' . esc_url( $this->current_url() ) . '"></form>';
        }
    }

    /**
     * Allow only the elements and attributes used by first-party Cashback UI.
     *
     * @return array<string,array<string,bool>>
     */
    public static function allowed_html(): array {
        $allowed = wp_kses_allowed_html( 'post' );
        $common  = [
            'aria-hidden'                       => true,
            'aria-label'                        => true,
            'aria-labelledby'                   => true,
            'aria-modal'                        => true,
            'class'                             => true,
            'data-nbz-cashback-balance'         => true,
            'data-nbz-cashback-estimate'        => true,
            'data-nbz-cashback-product-estimate' => true,
            'data-nbz-cashback-product-offer'   => true,
            'data-nbz-cashback-unit-estimate'   => true,
            'data-nbz-cashback-wallet'          => true,
            'data-nbz-cashback-wallet-toggle'   => true,
            'form'                              => true,
            'hidden'                            => true,
            'id'                                => true,
            'role'                              => true,
            'tabindex'                          => true,
            'type'                              => true,
        ];

        foreach ( [ 'aside', 'button', 'div', 'section', 'small', 'span', 'strong' ] as $tag ) {
            $allowed[ $tag ] = array_merge( $allowed[ $tag ] ?? [], $common );
        }

        return array_merge( $allowed, Icons::allowed_html() );
    }

    public function handle_wallet_toggle(): void {
        check_admin_referer( 'nabz_cashback_toggle_wallet' );
        $fallback = function_exists( 'wc_get_cart_url' ) ? wc_get_cart_url() : home_url( '/' );
        if ( ! is_user_logged_in() ) {
            $login = function_exists( 'wc_get_page_permalink' )
                ? add_query_arg( 'redirect_to', $fallback, wc_get_page_permalink( 'myaccount' ) )
                : wp_login_url( $fallback );
            wp_safe_redirect( $login );
            exit;
        }
        if ( function_exists( 'wc_load_cart' ) && ( ! function_exists( 'WC' ) || ! WC()->session ) ) {
            wc_load_cart();
        }
        // The detached classic-checkout form can outlive the admin setting
        // that rendered it.  Do not let a stale POST re-enable wallet use (or
        // fire the wallet-toggled action) while the cashback program is off.
        if ( ! $this->enabled() ) {
            if ( function_exists( 'wc_add_notice' ) ) {
                wc_add_notice( 'کش‌بک در حال حاضر فعال نیست.', 'error' );
            }
            $redirect = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( (string) $_POST['redirect_to'] ) ) : $fallback;
            wp_safe_redirect( wp_validate_redirect( $redirect, $fallback ) );
            exit;
        }
        $apply = isset( $_POST['apply'] )
            && '1' === sanitize_text_field( wp_unslash( (string) $_POST['apply'] ) );
        if ( function_exists( 'WC' ) && WC()->session ) {
            WC()->session->set( 'nabz_cashback_use_wallet', $apply );
        }
        do_action( 'nabz_cashback_wallet_toggled', $apply, get_current_user_id() );
        if ( function_exists( 'WC' ) && WC()->cart ) {
            WC()->cart->calculate_totals();
        }
        if ( function_exists( 'wc_add_notice' ) ) {
            wc_add_notice( $apply ? 'استفاده از اعتبار کش‌بک برای این سفارش فعال شد.' : 'اعتبار کش‌بک از این سفارش حذف شد.', 'success' );
        }
        $redirect = isset( $_POST['redirect_to'] ) ? esc_url_raw( wp_unslash( (string) $_POST['redirect_to'] ) ) : $fallback;
        wp_safe_redirect( wp_validate_redirect( $redirect, $fallback ) );
        exit;
    }

    private function enabled(): bool {
        if ( method_exists( $this->service, 'enabled' ) ) {
            return (bool) $this->service->enabled();
        }
        if ( method_exists( $this->service, 'is_enabled' ) ) {
            return (bool) $this->service->is_enabled();
        }
        return (bool) $this->option( 'cashback_enabled', [], false );
    }

    private function percent(): float {
        if ( method_exists( $this->service, 'percent' ) ) {
            return (float) $this->service->percent();
        }
        if ( method_exists( $this->service, 'get_percent' ) ) {
            return (float) $this->service->get_percent();
        }
        return (float) $this->option( 'cashback_percent', [], 5 );
    }

    private function balance( int $user_id ): int {
        if ( method_exists( $this->service, 'balance_irr' ) ) {
            return max( 0, (int) $this->service->balance_irr( $user_id ) );
        }
        if ( method_exists( $this->service, 'get_available_balance' ) ) {
            return max( 0, (int) $this->service->get_available_balance( $user_id ) );
        }
        return max( 0, (int) apply_filters( 'nabz_cashback_available_balance', 0, $user_id ) );
    }

    /** @param mixed $product */
    private function estimate_product( $product ): int {
        if ( method_exists( $this->service, 'estimate_product_irr' ) ) {
            return max( 0, (int) $this->service->estimate_product_irr( $product ) );
        }
        $price = $product instanceof \WC_Product ? (float) wc_get_price_to_display( $product ) : 0.0;
        if ( method_exists( $this->service, 'get_earning_preview' ) ) {
            return max( 0, (int) $this->service->get_earning_preview( $price ) );
        }
        return max( 0, (int) round( $price * $this->percent() / 100 ) );
    }

    private function estimate_cart(): int {
        if ( method_exists( $this->service, 'estimate_cart_irr' ) ) {
            return max( 0, (int) $this->service->estimate_cart_irr( function_exists( 'WC' ) ? WC()->cart : null ) );
        }
        $total = function_exists( 'WC' ) && WC()->cart ? (float) WC()->cart->get_cart_contents_total() : 0.0;
        if ( method_exists( $this->service, 'get_earning_preview' ) ) {
            return max( 0, (int) $this->service->get_earning_preview( $total ) );
        }
        return max( 0, (int) round( $total * $this->percent() / 100 ) );
    }

    private function applied_amount( int $user_id ): int {
        if ( method_exists( $this->service, 'get_applied_amount' ) ) {
            return max( 0, (int) $this->service->get_applied_amount( $user_id ) );
        }
        return max( 0, (int) apply_filters( 'nabz_cashback_applied_amount', 0, $user_id ) );
    }

    private function wallet_requested(): bool {
        if ( function_exists( 'WC' ) && WC()->session ) {
            $stored = WC()->session->get( 'nabz_cashback_use_wallet', null );
            if ( $stored !== null ) {
                return (bool) $stored;
            }
        }
        return (bool) $this->option( 'cashback_auto_apply', [], false );
    }

    /** @return array{date:string,amount:int} */
    private function next_expiry( int $user_id ): array {
        if ( ! method_exists( $this->service, 'next_expiry' ) ) {
            return [ 'date' => '', 'amount' => 0 ];
        }
        $value = $this->service->next_expiry( $user_id );
        if ( is_string( $value ) ) {
            return [ 'date' => $value, 'amount' => 0 ];
        }
        if ( ! is_array( $value ) ) {
            return [ 'date' => '', 'amount' => 0 ];
        }
        return [
            'date'   => (string) ( $value['expires_at'] ?? $value['date'] ?? '' ),
            'amount' => max( 0, (int) ( $value['amount_irr'] ?? $value['amount'] ?? 0 ) ),
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function transactions( int $user_id, int $limit ): array {
        if ( ! method_exists( $this->service, 'transactions' ) ) {
            return [];
        }
        $rows = $this->service->transactions( $user_id, $limit, 0 );
        return is_array( $rows ) ? array_values( $rows ) : [];
    }

    private function format_amount( int $amount ): string {
        if ( method_exists( $this->service, 'format_irr' ) ) {
            return wp_kses_post( (string) $this->service->format_irr( $amount ) );
        }
        if ( function_exists( 'wc_price' ) ) {
            return wp_kses_post( wc_price( $amount ) );
        }
        return esc_html( number_format_i18n( $amount ) . ' ریال' );
    }

    private function format_plain( int $amount ): string {
        return trim( html_entity_decode( wp_strip_all_tags( $this->format_amount( $amount ) ), ENT_QUOTES, get_bloginfo( 'charset' ) ?: 'UTF-8' ) );
    }

    private function format_percent(): string {
        $value = rtrim( rtrim( number_format( $this->percent(), 2, '.', '' ), '0' ), '.' );
        return Dates::fa_digits( str_replace( '.', '٫', $value ) );
    }

    private function replace_copy( string $copy, int $amount = 0, ?int $balance = null, string $amount_attribute = 'data-nbz-cashback-estimate' ): string {
        $days = method_exists( $this->service, 'expiry_days' )
            ? max( 0, (int) $this->service->expiry_days() )
            : max( 0, (int) $this->option( 'cashback_expiry_days', [], 30 ) );
        $balance = $balance === null && is_user_logged_in() ? $this->balance( get_current_user_id() ) : (int) $balance;
        $safe = esc_html( $copy );
        return strtr( $safe, [
            '{percent}' => esc_html( $this->format_percent() ),
            '{days}'    => $days > 0 ? esc_html( Dates::fa_digits( number_format_i18n( $days ) ) ) : 'بدون انقضا',
            '{amount}'  => '<span ' . $amount_attribute . '>' . $this->format_amount( $amount ) . '</span>',
            '{balance}' => '<span data-nbz-cashback-balance>' . $this->format_amount( max( 0, $balance ) ) . '</span>',
        ] );
    }

    /** @return array{key:string,label:string,tone:string} */
    private function transaction_type( array $row ): array {
        $key = sanitize_key( (string) ( $row['type'] ?? $row['kind'] ?? $row['event'] ?? 'credit' ) );
        $types = [
            'credit'   => [ 'اعتبار خرید', 'earned' ],
            'earned'   => [ 'اعتبار خرید', 'earned' ],
            'debit'    => [ 'استفاده در سفارش', 'spent' ],
            'redeemed' => [ 'استفاده در سفارش', 'spent' ],
            'restore'  => [ 'بازگشت اعتبار', 'restored' ],
            'restored' => [ 'بازگشت اعتبار', 'restored' ],
            'expired'  => [ 'اعتبار منقضی‌شده', 'expired' ],
            'expire'   => [ 'اعتبار منقضی‌شده', 'expired' ],
            'revoked'  => [ 'اصلاح اعتبار', 'expired' ],
            'revoke'   => [ 'اصلاح اعتبار', 'expired' ],
        ];
        $meta = $types[ $key ] ?? [ 'گردش اعتبار', 'neutral' ];
        return [ 'key' => $key, 'label' => $meta[0], 'tone' => $meta[1] ];
    }

    private function transaction_amount( array $row ): int {
        foreach ( [ 'amount_irr', 'delta_irr', 'amount', 'remaining_irr' ] as $key ) {
            if ( isset( $row[ $key ] ) ) {
                return (int) $row[ $key ];
            }
        }
        return 0;
    }

    private function format_date( string $date ): string {
        if ( trim( $date ) === '' ) {
            return '—';
        }
        return Dates::fa_digits( Dates::jalali( $date, false ) );
    }

    private function current_url(): string {
        $uri = isset( $_SERVER['REQUEST_URI'] )
            ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) )
            : '/';
        if ( $uri === '' || $uri[0] !== '/' ) {
            $uri = '/';
        }

        $request_path = (string) wp_parse_url( $uri, PHP_URL_PATH );
        $home_path    = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
        if ( $home_path !== '' ) {
            $prefix = '/' . $home_path;
            if ( $request_path === $prefix || strpos( $request_path, $prefix . '/' ) === 0 ) {
                $uri = substr( $uri, strlen( $prefix ) );
                if ( $uri === '' || $uri[0] !== '/' ) {
                    $uri = '/' . ltrim( $uri, '/' );
                }
            }
        }

        return home_url( $uri );
    }

    /** Read explicitly stored canonical values first, then migration aliases. */
    private function option( string $key, array $aliases, $default ) {
        $stored = get_option( 'nabz_settings', [] );
        if ( is_array( $stored ) ) {
            if ( array_key_exists( $key, $stored ) ) {
                return $this->normalize_option_value( $stored[ $key ], $default );
            }
            foreach ( $aliases as $alias ) {
                if ( array_key_exists( $alias, $stored ) ) {
                    return $this->normalize_option_value( $stored[ $alias ], $default );
                }
            }
        }
        return Options::get( $key, $default );
    }

    /** Keep legacy checkbox values fail-closed in storefront accessors. */
    private function normalize_option_value( $value, $default ) {
        if ( ! is_bool( $default ) ) {
            return $value;
        }
        return Options::normalize_boolean( $value, $default );
    }
}
