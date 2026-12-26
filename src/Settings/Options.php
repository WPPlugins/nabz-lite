<?php
namespace Nabz\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Typed accessor around wp_options. All plugin settings live under a single option
 * (`nabz_settings`) plus a couple of dedicated rows used as caches.
 */
class Options {
    private const OPTION = 'nabz_settings';

    /** Remove obsolete product-license/keypair caches while preserving account and wallet data. */
    public static function remove_legacy_licensing(): void {
        $data = get_option( self::OPTION, [] );
        if ( ! is_array( $data ) ) {
            return;
        }
        $changed = false;
        foreach ( [ 'license_key', 'license_hint', 'license_active', 'license_status',
            'license_expires_at', 'license_grace_until', 'last_license_check', 'latest_plugin_version',
            'installation_id', 'installation_public_key', 'installation_private_key',
            'account_installation_error', 'account_site_status', 'account_site_active' ] as $key ) {
            if ( array_key_exists( $key, $data ) ) {
                unset( $data[ $key ] );
                $changed = true;
            }
        }
        if ( $changed ) {
            update_option( self::OPTION, $data, false );
        }
    }

    /**
     * Default settings. Keep them flat — no nesting.
     *
     * @return array<string,mixed>
     */
    public static function defaults(): array {
        return [
            'installation_token'       => '', // historical option name for the account API token
            'last_inventory_sync'      => 0,
            'last_inventory_hash'      => '',
            'remote_secret'            => '',
            'active_message_types'     => [],
            'active_channels'          => [ 'sms' ],
            // Messenger routing: message_type => platform code. Absent means the
            // event stays on SMS. `messenger_linked_platforms` mirrors which
            // platforms currently have a linked line, so routing never needs a
            // network call on the queueing path.
            'messenger_routes'         => [],
            'messenger_linked_platforms' => [],
            // Store-message transport preferences. Login/checkout OTP uses its
            // dedicated synchronous SMS path and is intentionally independent.
            'sms_channel_enabled'      => true,
            'default_messenger_channel' => '',
            'sms_credit_balance'       => 0,   // legacy backend: remaining message count
            'wallet_balance_irr'       => 0,   // nabz.business (v1): wallet balance in rials
            'wallet_balance_unified'   => false,
            'site_name'                => '',
            // Optional administrator-confirmed business category used by smart
            // campaign analysis. Empty keeps the product-category inference.
            'business_category'       => '',

            // ── کش‌بک و کیف پول فروشگاه ──
            // This is a local WooCommerce store-credit balance and is completely
            // separate from `wallet_balance_irr`, which pays for Nabz messages.
            'cashback_enabled'                 => false,
            'cashback_percent'                 => 5,
            // Number of days each earned grant remains spendable. Zero means
            // no expiry; the date is fixed on the grant when the order is paid.
            'cashback_expiry_days'             => 30,
            'cashback_auto_apply'              => false,
            'cashback_product_widget'          => true,
            'cashback_loop_badge'              => true,
            'cashback_cart_widget'             => true,
            'cashback_checkout_widget'         => true,
            'cashback_account_widget'          => true,
            'cashback_product_badge_enabled'   => true,
            'cashback_cart_widget_enabled'     => true,
            'cashback_modal_enabled'           => true,
            'cashback_account_enabled'         => true,
            'cashback_modal_once_per_session'  => true,
            'cashback_modal_delay_seconds'     => 3,
            'cashback_product_text'            => 'با خرید این محصول {percent}٪ کش‌بک بگیرید',
            'cashback_badge_text'              => 'با خرید این محصول {percent}٪ کش‌بک بگیرید',
            'cashback_cart_text'               => 'پس از تکمیل این خرید، {amount} کش‌بک برای خرید بعدی می‌گیرید.',
            'cashback_account_title'           => 'اعتبار کش‌بک من',
            'cashback_modal_title'             => 'از هر خرید کش‌بک بگیرید',
            'cashback_modal_text'              => 'با تکمیل این خرید، {percent}٪ از مبلغ واجد شرایط به کیف پول شما برمی‌گردد و در خرید بعدی قابل استفاده است.',
            'cashback_modal_button_text'       => 'مشاهده سبد خرید',
            // Lite may send one reminder this many days before a grant
            // expires. The earning/redemption engine itself always stays free.
            'cashback_expiry_reminder_days'    => 3,

            // Which backend contract this site is talking to: 'v1' (nabz.business)
            // or 'legacy' (self-hosted nabz-server). Set on every successful announce.
            'api_flavor'               => '',

            // Backend connection telemetry (set by Client::announce()).
            'backend_connected'        => false,
            'last_sync'                => 0,        // unix ts of last successful announce
            'last_customer_refresh'    => 0,        // unix ts of last completed RFM/customer snapshot
            'last_daily_refresh'       => 0,        // unix ts of the full daily maintenance pipeline
            'last_sync_error'          => '',       // last announce error (empty = healthy)

            'tasks_per_minute'         => 60,
            'job_max_attempts'         => 5,
            'abandoned_cart_delay_min' => 7 * 60,        // 7 hours by default
            'abandoned_cart_discount_percent' => 0,     // Explicit opt-in; one coupon per account.
            'delivery_eta_days'        => 0,            // Calendar days after shipment; zero means unknown.
            'post_purchase_delay_days' => 7,
            'inactive_customer_days'   => 30,
            'loyal_min_orders'         => 5,
            'loyal_window_days'        => 90,
            'high_views_threshold'     => 100,

            // Revenue attribution (last-touch within a window).
            'attribution_window_hours' => 72,
            'attribution_clicked_only' => true,

            // Win-back automation (set & forget sequence for quiet customers).
            'winback_enabled'          => false,
            'winback_segments'         => [ 'at_risk', 'dormant' ],
            'winback_step_gap_days'    => 4,
            'winback_discount_percent' => 15,
            'winback_cooldown_days'    => 90,

            // One-click reorder reminder for consumable goods.
            'reorder_enabled'          => false,
            'reorder_delay_days'       => 30,
            'reorder_category'         => 0,   // 0 = all products; else restrict to a product category term id

            // Frictionless cart-recovery: abandoned-cart SMS links straight to a
            // restored cart + checkout (one click to pay).
            'frictionless_cart_enabled' => true,

            // Smart admin alerts.
            'alert_sales_drop_enabled' => false,
            'alert_sales_drop_percent' => 30,  // alert when a day is this % below the trailing average
            'alert_sales_drop_window'  => 14,  // trailing average window (days)
            'alert_whale_cart_enabled' => false,

            'sms_login_enabled'        => true,
            'sms_login_auto_register'  => true,
            // When enabled, an explicitly supplied registration password must
            // reach at least the same "medium" score shown by the form meter.
            'sms_login_password_strength_enabled' => true,

            // ── حساب مرکزی نبض و اتصال دامنه ──
            // The values below are used only by the admin-side Lite account
            // connection. An authenticated account may receive the same
            // installation token from the server without exposing a raw key.
            'account_session_cookie'   => '',
            'account_csrf_token'       => '',
            'account_user_id'          => 0,
            'account_phone'            => '',
            'account_balance_irr'      => 0, // Compatibility alias of wallet_balance_irr.
            'account_last_sync'        => 0,
            'account_last_error'       => '',

            // Auth method: 'otp' | 'password' | 'both'. OTP is the
            // frictionless default; password login remains an explicit choice.
            'sms_login_auth_method'    => 'otp',
            // حالت نمایش فرم اصلی: 'popup' (مدال) | 'page' (صفحه اختصاصی).
            // شورت‌کد [nabz_login] و تریگر data-nabz-login در هر دو حالت همیشه فعال‌اند.
            'sms_login_display_mode'   => 'popup',
            // Slug for the virtual login page (حالت «صفحه اختصاصی»)
            'sms_login_page_slug'      => 'login',
            // Brand customization
            'sms_login_brand_title'    => '',
            'sms_login_brand_subtitle' => '',
            'sms_login_logo_id'        => 0,
            'sms_login_logo_url'       => '',
            'sms_login_bg_image_id'    => 0,
            'sms_login_bg_image_url'   => '',
            'sms_login_accent_color'   => '#0a0a0a',
            // Layout style: 'card' | 'split' | 'minimal'
            'sms_login_layout'         => 'card',
            // Two-column (split) customization
            'sms_login_two_col_form_side'  => 'right',       // 'right' | 'left' (which side the form sits on)
            'sms_login_two_col_bg_color'   => '#0a0a0a',     // background color of the visual/complementary column
            'sms_login_two_col_image_id'   => 0,             // WordPress Media Library attachment ID
            'sms_login_two_col_image_url'  => '',            // image shown on the opposite side
            'sms_login_two_col_heading'    => 'به خانواده ما خوش آمدید',
            'sms_login_two_col_subtext'    => 'با ثبت‌نام، از تخفیف‌های ویژه و دسترسی سریع به سفارش‌ها بهره‌مند شوید.',
            'sms_login_two_col_benefits'   => [
                'ورود سریع با شماره موبایل',
                'دسترسی آسان به سفارش‌ها و پیگیری ارسال',
                'دریافت تخفیف‌های ویژه و پیشنهادهای اختصاصی',
                'پشتیبانی سریع و مستقیم',
                'خرید امن با درگاه پرداخت معتبر',
            ],
            // Login fields user must supply (mobile is always implicit)
            'sms_login_login_fields'   => [], // [] for OTP-only
            // Optional profile fields shown after mobile verification.
            'sms_login_register_fields'=> [ 'first_name', 'last_name', 'email' ],
            // Select-based registration fields stored as ordinary user_meta.
            // Sharing the same meta key makes them compatible with Digits.
            'sms_login_custom_fields'  => [],
            // Show "register" tab/section
            'sms_login_register_open'  => true,
            'sms_login_username_source'=> 'phone',
            // Force phone unique (one user per mobile)
            'sms_login_unique_phone'   => true,

            // ── باکس ترغیب به ورود ──
            // Floating "login to get a discount" CTA box. Depends on sms_login_enabled
            // — has no effect (and its settings tab is locked) while SMS login is off.
            'product_login_cta_enabled'  => false,
            'product_login_cta_position' => 'right',   // 'left' | 'right' (bottom corner)
            'product_login_cta_icon'     => 'tag',     // icon key from Nabz\Support\Icons
            'product_login_cta_discount' => 10,        // n — substituted into {discount}
            // Which pages the box appears on. Values: product, shop, cart, checkout, home, blog, everywhere
            'product_login_cta_pages'    => [ 'product' ],
            // Show to guests / logged-in users, each with its own text.
            'product_login_cta_show_guest' => true,
            'product_login_cta_show_user'  => false,
            'product_login_cta_text'       => 'برای دریافت کد تخفیف {discount}٪ کافیست وارد شوید',
            'product_login_cta_text_user'  => 'به جمع ما خوش آمدید! کد تخفیف {discount}٪ ویژه‌ی شماست:',
            'product_login_cta_button'     => 'ورود و دریافت تخفیف',
            // Reveal trigger: 'immediate' | 'scroll' | 'time' + its value (pixels or seconds).
            'product_login_cta_trigger'       => 'immediate',
            'product_login_cta_trigger_value' => 0,

            // ── ورود OTP در صفحه پرداخت (checkout) ──
            // Guest clicks "place order" → OTP modal verifies the billing phone →
            // the checkout POST carries a proof token → the server creates/logs-in
            // the customer while the order is processed (no page reload).
            // Depends on sms_login_enabled.
            'checkout_otp_enabled'      => false,
            // When to require authentication: at the place-order button (the
            // original OTP checkout flow), when a guest enters the cart or
            // checkout, or on one of those two surfaces only. `page_entry` is
            // retained as the legacy value for the old cart+checkout mode.
            'checkout_otp_login_timing' => 'place_order',
            // Hide WooCommerce's white blockUI spinner on the checkout page.
            'checkout_otp_hide_blockui' => true,
            // Branded overlay text shown while the order request mints the gateway redirect.
            'checkout_otp_overlay_text' => 'در حال انتقال به درگاه پرداخت…',

            // ── مسیر ارسال پیامک‌ها ──
            // تیک کلی ارسال پیامک به مشتریان (تراکنشی و تبلیغاتی). کد ورود (otp_login)
            // مستقل از این گزینه همیشه ارسال می‌شود تا فرایند ورود نشکند.
            'notify_customers_enabled' => true,
            // ارسال پیامک اطلاع‌رسانی سفارش جدید به مدیران فروشگاه.
            'notify_admin_enabled'     => false,
            // لیست مدیران دریافت‌کننده‌ی پیامک: هر مورد ['name'=>..,'phone'=>..].
            'admin_recipients'         => [],

            // Campaigns are composed explicitly by an administrator, so their
            // send path is always available and has no separate event switch.
            'enabled_messages'         => [ 'campaign' => true ], // map: type => bool
            'enabled_admin_messages'   => [], // map: type => bool (admin variant)
            // When enabled, entering a new shipment tracking code on an order
            // automatically queues the one-shot shipment notification.
            'order_tracking_auto_send' => true,

            // Merchant-authored campaign message templates. Recipients and
            // uploaded files are deliberately not persisted with a template.
            'campaign_templates'        => [],
            // Store-wide guardrail for promotional contact pressure. Smart
            // audience previews and the actual queue path both use this value.
            'campaign_frequency_cap_hours' => 72,
        ];
    }

    public static function all(): array {
        $data = get_option( self::OPTION, [] );
        if ( ! is_array( $data ) ) {
            $data = [];
        }
        $defaults = self::defaults();

        // A few older migrations and direct integrations persisted checkbox
        // values as strings (for example, "false" or "0").  PHP treats any
        // non-empty string as truthy, so a disabled feature could accidentally
        // remain active at runtime even though the admin UI showed it off.
        // Normalize only keys whose canonical default is boolean; all other
        // settings retain their original scalar/list types.
        foreach ( $defaults as $key => $default ) {
            if ( ! is_bool( $default ) || ! array_key_exists( $key, $data ) ) {
                continue;
            }
            $data[ $key ] = self::normalize_boolean( $data[ $key ], $default );
        }

        // Older versions cached the same wallet twice. Prefer the OTP account
        // snapshot until the next authoritative wallet response reconciles it.
        if ( empty( $data['wallet_balance_unified'] )
            && ! empty( $data['account_session_cookie'] )
            && ! empty( $data['account_last_sync'] )
            && array_key_exists( 'account_balance_irr', $data ) ) {
            $data['wallet_balance_irr'] = max( 0, (int) $data['account_balance_irr'] );
        }
        $data['account_balance_irr'] = max( 0, (int) ( $data['wallet_balance_irr'] ?? 0 ) );
        return array_merge( $defaults, $data );
    }

    /**
     * Normalize a persisted checkbox value without allowing malformed data to
     * become truthy through PHP's ordinary `(bool)` cast.
     *
     * @param mixed $value
     */
    public static function normalize_boolean( $value, bool $default ): bool {
        if ( is_bool( $value ) ) {
            return $value;
        }
        if ( is_int( $value ) || is_float( $value ) ) {
            if ( $value === 1 || $value === 1.0 ) {
                return true;
            }
            if ( $value === 0 || $value === 0.0 ) {
                return false;
            }
            return $default;
        }
        if ( ! is_string( $value ) ) {
            return $default;
        }

        $value = strtolower( trim( $value ) );
        if ( in_array( $value, [ '1', 'true', 'yes', 'on' ], true ) ) {
            return true;
        }
        if ( in_array( $value, [ '', '0', 'false', 'no', 'off' ], true ) ) {
            return false;
        }
        if ( is_numeric( $value ) ) {
            $number = (float) $value;
            if ( $number === 1.0 ) {
                return true;
            }
            if ( $number === 0.0 ) {
                return false;
            }
        }
        // Invalid legacy values must never turn a disabled feature on merely
        // because PHP casts a non-empty string to true.
        return $default;
    }

    public static function get( string $key, $default = null ) {
        $all = self::all();
        return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
    }

    public static function set( string $key, $value ): void {
        self::update( [ $key => $value ] );
    }

    /**
     * Customer-facing store name used in every SMS parameter set.
     *
     * The backend's synced `site_name` may be the registered domain, so the
     * WordPress site title is authoritative. The synced value remains a safe
     * fallback for installations whose title has not been configured yet.
     */
    public static function site_display_name(): string {
        $name = trim( wp_strip_all_tags( (string) get_option( 'blogname', '' ) ) );
        if ( $name !== '' ) {
            return $name;
        }
        return trim( wp_strip_all_tags( (string) self::get( 'site_name', '' ) ) );
    }

    public static function update( array $partial ): void {
        if ( array_key_exists( 'wallet_balance_irr', $partial ) || array_key_exists( 'account_balance_irr', $partial ) ) {
            $balance = max( 0, (int) ( $partial['wallet_balance_irr'] ?? $partial['account_balance_irr'] ) );
            $partial['wallet_balance_irr'] = $balance;
            $partial['account_balance_irr'] = $balance;
            $partial['wallet_balance_unified'] = true;
        }
        $all = array_merge( self::all(), $partial );
        update_option( self::OPTION, $all, false );
    }

    /** Remove obsolete local SMS configuration left by pre-v7 installations. */
    public static function purge_legacy_sms_settings(): void {
        $data = get_option( self::OPTION, [] );
        if ( ! is_array( $data ) ) {
            return;
        }
        $changed = false;
        foreach ( [
            'backend_url',
            'custom_templates',
            'kavenegar_template_map',
            'kavenegar_template_map_admin',
            'kavenegar_token_map',
            'kavenegar_token_map_admin',
            'checkout_otp_account_fields',
        ] as $key ) {
            if ( array_key_exists( $key, $data ) ) {
                unset( $data[ $key ] );
                $changed = true;
            }
        }
        if ( $changed ) {
            update_option( self::OPTION, $data, false );
        }
    }

    public static function is_message_enabled( string $type ): bool {
        if ( $type === 'campaign' ) {
            return true;
        }
        $enabled = self::get( 'enabled_messages', [] );
        return ! empty( $enabled[ $type ] );
    }

    /** The revocable site credential survives expiry of the owner's portal session. */
    public static function account_connected(): bool {
        return strlen( trim( (string) self::get( 'installation_token', '' ) ) ) >= 8
            && (int) self::get( 'account_user_id', 0 ) > 0;
    }

    /** Delivery uses the configured personal panel or the connected Nabz account. */
    public static function delivery_connected(): bool {
        if ( \Nabz\Sms\GatewaySettings::external() ) { return \Nabz\Sms\GatewaySettings::ready(); }
        return self::account_connected();
    }

    public static function connection_status_label(): string {
        return self::delivery_connected() ? 'متصل' : 'متصل نیست';
    }

    public static function active_message_types(): array {
        if ( \Nabz\Sms\GatewaySettings::external() ) { return array_keys( \Nabz\Sms\LocalTemplates::all() ); }
        $types = self::get( 'active_message_types', [] );
        return is_array( $types ) ? $types : [];
    }

    /** Delivery channels available from the authenticated API account. */
    public static function active_channels(): array {
        $channels = self::get( 'active_channels', [ 'sms' ] );
        if ( ! is_array( $channels ) ) {
            return [ 'sms' ];
        }
        $channels = array_values( array_unique( array_filter( array_map( 'sanitize_key', $channels ) ) ) );
        return $channels ?: [ 'sms' ];
    }

    /**
     * Enabled message triggers (event hooks) — the keys of `enabled_messages`
     * whose switch is on, e.g. ['payment_success','order_completed','otp_login'].
     * This is what gets pushed to the backend on every announce.
     *
     * @return array<int,string>
     */
    public static function active_triggers(): array {
        $enabled = self::get( 'enabled_messages', [] );
        if ( ! is_array( $enabled ) ) {
            $enabled = [];
        }
        $enabled['campaign'] = true;
        return array_values( array_unique( array_merge(
            array_keys( array_filter( $enabled ) ),
            \Nabz\Sms\SuggestedJourneys::active_event_types()
        ) ) );
    }

    /**
     * Normalized list of admin SMS recipients. Drops malformed/phone-less rows.
     *
     * @return array<int,array{name:string,phone:string}>
     */
    public static function admin_recipients(): array {
        $list = self::get( 'admin_recipients', [] );
        if ( ! is_array( $list ) ) {
            return [];
        }
        $out = [];
        foreach ( $list as $r ) {
            if ( ! is_array( $r ) ) {
                continue;
            }
            $phone = isset( $r['phone'] ) ? trim( (string) $r['phone'] ) : '';
            if ( $phone === '' ) {
                continue;
            }
            $out[] = [
                'name'  => isset( $r['name'] ) ? (string) $r['name'] : '',
                'phone' => $phone,
            ];
        }
        return $out;
    }

    public static function tasks_per_minute(): int {
        $n = (int) self::get( 'tasks_per_minute', 60 );
        return max( 1, min( 60, $n ) );
    }
}
