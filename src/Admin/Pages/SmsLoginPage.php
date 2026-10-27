<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use Nabz\Admin\PremiumPreview;
use Nabz\Auth\SmsLogin;
use Nabz\Auth\CustomRegistrationFields;
use Nabz\Container;
use Nabz\Product\Features;
use Nabz\Settings\Options;

class SmsLoginPage {
    private Container $c;

    private const META_VALUES_NONCE = 'nabz_custom_meta_values';

    public function __construct( Container $c ) {
        $this->c = $c;
    }

    public static function meta_values_nonce(): string {
        return wp_create_nonce( self::META_VALUES_NONCE );
    }

    /** Return existing scalar values for a user-meta key to the field editor. */
    public function ajax_custom_meta_values(): void {
        PremiumPreview::deny_post( Features::SMS_LOGIN, 'nabz-login' );
        check_ajax_referer( self::META_VALUES_NONCE );

        $raw_key = isset( $_POST['meta_key'] )
            ? trim( (string) wp_unslash( $_POST['meta_key'] ) )
            : '';
        $key = CustomRegistrationFields::sanitize_meta_key( $raw_key );
        if ( $key === '' ) {
            wp_send_json_error( [ 'message' => 'این Meta Key برای فیلد سفارشی قابل استفاده نیست.' ], 400 );
        }

        $values = CustomRegistrationFields::discover_meta_values( $key );
        wp_send_json_success( [
            'key'    => $key,
            'values' => $values,
            'total'  => count( $values ),
        ] );
    }

    /**
     * Accept only a real image attachment selected from this WordPress site.
     * A pre-existing URL is retained solely for backwards compatibility.
     */
    private function posted_image_setting( string $url_key, string $id_key ): array {
        $current_url = esc_url_raw( (string) Options::get( $url_key, '' ) );
        $current_id  = absint( Options::get( $id_key, 0 ) );
        $posted_id   = isset( $_POST[ $id_key ] ) ? absint( $_POST[ $id_key ] ) : 0;
        $posted_url  = isset( $_POST[ $url_key ] ) ? esc_url_raw( wp_unslash( $_POST[ $url_key ] ) ) : '';

        $selected_url = ( new \Nabz\Admin\Views\SmsLoginView() )->attachment_image_url( $posted_id );
        if ( $selected_url !== '' ) {
            return [ $selected_url, $posted_id ];
        }
        if ( $posted_url === '' ) {
            return [ '', 0 ];
        }
        if ( $posted_url === $current_url ) {
            return [ $current_url, $current_id ];
        }

        // Never accept a hand-crafted external URL from the hidden form field.
        return [ $current_url, $current_id ];
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $s = Options::all();
        $fields = array_values( array_intersect(
            \Nabz\Auth\ProfileFields::optional(),
            (array) ( $s['sms_login_register_fields'] ?? \Nabz\Auth\ProfileFields::optional() )
        ) );
        ( new \Nabz\Admin\Views\SmsLoginView() )->render(
            $s, $fields, CustomRegistrationFields::definitions(), SmsLogin::login_url()
        );
    }

    public function save(): void {
        PremiumPreview::deny_post( Features::SMS_LOGIN, 'nabz-login' );
        check_admin_referer( 'nabz_save_login' );
        $allowed_methods  = [ 'otp', 'password', 'both' ];
        $allowed_displays = [ 'page', 'popup' ];
        $allowed_layouts  = [ 'card', 'split', 'minimal' ];
        $allowed_fields        = [ 'first_name', 'last_name', 'email' ];
        $allowed_username_srcs = [ 'phone', 'email' ];
        $username_src = isset( $_POST['sms_login_username_source'] )
            ? sanitize_key( wp_unslash( $_POST['sms_login_username_source'] ) ) : 'phone';
        $username_src = in_array( $username_src, $allowed_username_srcs, true ) ? $username_src : 'phone';

        $method  = isset( $_POST['sms_login_auth_method'] )  ? sanitize_key( wp_unslash( $_POST['sms_login_auth_method'] ) )  : 'otp';
        $display = isset( $_POST['sms_login_display_mode'] ) ? sanitize_key( wp_unslash( $_POST['sms_login_display_mode'] ) ) : 'popup';
        $layout  = isset( $_POST['sms_login_layout'] )       ? sanitize_key( wp_unslash( $_POST['sms_login_layout'] ) )       : 'card';
        $slug    = isset( $_POST['sms_login_page_slug'] )    ? sanitize_title( wp_unslash( $_POST['sms_login_page_slug'] ) )  : 'login';
        $accent  = isset( $_POST['sms_login_accent_color'] ) ? sanitize_hex_color( (string) wp_unslash( $_POST['sms_login_accent_color'] ) ) : '';
        [ $logo, $logo_id ] = $this->posted_image_setting( 'sms_login_logo_url', 'sms_login_logo_id' );
        [ $bg, $bg_id ]     = $this->posted_image_setting( 'sms_login_bg_image_url', 'sms_login_bg_image_id' );
        $title   = isset( $_POST['sms_login_brand_title'] )    ? sanitize_text_field( wp_unslash( $_POST['sms_login_brand_title'] ) )    : '';
        $subtitle= isset( $_POST['sms_login_brand_subtitle'] ) ? sanitize_text_field( wp_unslash( $_POST['sms_login_brand_subtitle'] ) ) : '';

        $reg_fields = isset( $_POST['sms_login_register_fields'] ) && is_array( $_POST['sms_login_register_fields'] )
            ? array_values( array_intersect( $allowed_fields, array_map( 'sanitize_key', wp_unslash( $_POST['sms_login_register_fields'] ) ) ) )
            : [];
        $custom_fields = isset( $_POST['sms_login_custom_fields'] ) && is_array( $_POST['sms_login_custom_fields'] )
            ? CustomRegistrationFields::sanitize_definitions( (array) wp_unslash( $_POST['sms_login_custom_fields'] ) )
            : [];
        if ( $username_src === 'email' && ! in_array( 'email', $reg_fields, true ) ) {
            $username_src = 'phone';
        }
        $login_fields = isset( $_POST['sms_login_login_fields'] ) && is_array( $_POST['sms_login_login_fields'] )
            ? array_values( array_intersect( $allowed_fields, array_map( 'sanitize_key', wp_unslash( $_POST['sms_login_login_fields'] ) ) ) )
            : [];

        // Two-column layout fields
        $two_col_side    = isset( $_POST['sms_login_two_col_form_side'] ) ? sanitize_key( wp_unslash( $_POST['sms_login_two_col_form_side'] ) ) : 'right';
        $two_col_side    = in_array( $two_col_side, [ 'left', 'right' ], true ) ? $two_col_side : 'right';
        $two_col_bg      = isset( $_POST['sms_login_two_col_bg_color'] ) ? sanitize_hex_color( (string) wp_unslash( $_POST['sms_login_two_col_bg_color'] ) ) : '';
        [ $two_col_image, $two_col_image_id ] = $this->posted_image_setting( 'sms_login_two_col_image_url', 'sms_login_two_col_image_id' );
        $two_col_heading = isset( $_POST['sms_login_two_col_heading'] ) ? sanitize_text_field( wp_unslash( $_POST['sms_login_two_col_heading'] ) ) : '';
        $two_col_subtext = isset( $_POST['sms_login_two_col_subtext'] ) ? sanitize_textarea_field( wp_unslash( $_POST['sms_login_two_col_subtext'] ) ) : '';
        $two_col_benefits_raw = isset( $_POST['sms_login_two_col_benefits'] ) && is_array( $_POST['sms_login_two_col_benefits'] )
            ? wp_unslash( $_POST['sms_login_two_col_benefits'] )
            : [];
        $two_col_benefits = [];
        foreach ( $two_col_benefits_raw as $b ) {
            $b = trim( sanitize_text_field( (string) $b ) );
            if ( $b !== '' ) $two_col_benefits[] = $b;
            if ( count( $two_col_benefits ) >= 5 ) break;
        }

        // Login CTA box
        $allowed_cta_icons = [ 'tag', 'gift', 'percent', 'megaphone', 'heart', 'cart' ];
        $allowed_cta_pages = [ 'product', 'shop', 'cart', 'checkout', 'home', 'blog', 'everywhere' ];
        $cta_position = isset( $_POST['product_login_cta_position'] ) ? sanitize_key( wp_unslash( $_POST['product_login_cta_position'] ) ) : 'right';
        $cta_position = in_array( $cta_position, [ 'left', 'right' ], true ) ? $cta_position : 'right';
        $cta_icon     = isset( $_POST['product_login_cta_icon'] ) ? sanitize_key( wp_unslash( $_POST['product_login_cta_icon'] ) ) : 'tag';
        $cta_icon     = in_array( $cta_icon, $allowed_cta_icons, true ) ? $cta_icon : 'tag';
        $cta_discount = isset( $_POST['product_login_cta_discount'] ) ? (int) $_POST['product_login_cta_discount'] : 10;
        $cta_discount = max( 0, min( 100, $cta_discount ) );
        $cta_text      = isset( $_POST['product_login_cta_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['product_login_cta_text'] ) ) : '';
        $cta_text_user = isset( $_POST['product_login_cta_text_user'] ) ? sanitize_textarea_field( wp_unslash( $_POST['product_login_cta_text_user'] ) ) : '';
        $cta_button   = isset( $_POST['product_login_cta_button'] ) ? sanitize_text_field( wp_unslash( $_POST['product_login_cta_button'] ) ) : '';
        $cta_pages    = isset( $_POST['product_login_cta_pages'] ) && is_array( $_POST['product_login_cta_pages'] )
            ? array_values( array_intersect( $allowed_cta_pages, array_map( 'sanitize_key', wp_unslash( $_POST['product_login_cta_pages'] ) ) ) )
            : [];
        $cta_trigger  = isset( $_POST['product_login_cta_trigger'] ) ? sanitize_key( wp_unslash( $_POST['product_login_cta_trigger'] ) ) : 'immediate';
        $cta_trigger  = in_array( $cta_trigger, [ 'immediate', 'scroll', 'time' ], true ) ? $cta_trigger : 'immediate';
        $cta_trigval  = isset( $_POST['product_login_cta_trigger_value'] ) ? max( 0, (int) $_POST['product_login_cta_trigger_value'] ) : 0;

        // Checkout OTP
        $chk_overlay = isset( $_POST['checkout_otp_overlay_text'] ) ? sanitize_text_field( wp_unslash( $_POST['checkout_otp_overlay_text'] ) ) : '';
        $chk_timing  = isset( $_POST['checkout_otp_login_timing'] )
            ? sanitize_key( wp_unslash( $_POST['checkout_otp_login_timing'] ) )
            : 'place_order';
        $chk_timing  = in_array( $chk_timing, [ 'place_order', 'cart_entry', 'checkout_entry', 'page_entry' ], true ) ? $chk_timing : 'place_order';

        $sms_login_enabled = ! empty( $_POST['sms_login_enabled'] );

        $update = [
            'sms_login_enabled'        => $sms_login_enabled,
            'sms_login_auto_register'  => true, // کاربر جدید همیشه ساخته می‌شود.
            'sms_login_password_strength_enabled' => ! empty( $_POST['sms_login_password_strength_enabled'] ),
            'sms_login_unique_phone'   => ! empty( $_POST['sms_login_unique_phone'] ),
            'sms_login_auth_method'    => in_array( $method,  $allowed_methods,  true ) ? $method  : 'otp',
            'sms_login_display_mode'   => in_array( $display, $allowed_displays, true ) ? $display : 'popup',
            'sms_login_layout'         => in_array( $layout,  $allowed_layouts,  true ) ? $layout  : 'card',
            'sms_login_page_slug'      => $slug ?: 'login',
            'sms_login_accent_color'   => $accent ?: '#0a0a0a',
            'sms_login_logo_id'        => $logo_id,
            'sms_login_logo_url'       => $logo,
            'sms_login_bg_image_id'    => $bg_id,
            'sms_login_bg_image_url'   => $bg,
            'sms_login_brand_title'    => $title,
            'sms_login_brand_subtitle' => $subtitle,
            'sms_login_register_fields' => $reg_fields,
            'sms_login_custom_fields'   => $custom_fields,
            'sms_login_username_source' => $username_src,
            'sms_login_login_fields'   => $login_fields,
            'sms_login_two_col_form_side' => $two_col_side,
            'sms_login_two_col_bg_color'  => $two_col_bg ?: '#0a0a0a',
            'sms_login_two_col_image_id'  => $two_col_image_id,
            'sms_login_two_col_image_url' => $two_col_image,
            'sms_login_two_col_heading'   => $two_col_heading,
            'sms_login_two_col_subtext'   => $two_col_subtext,
            'sms_login_two_col_benefits'  => $two_col_benefits,
            'product_login_cta_enabled'  => ! empty( $_POST['product_login_cta_enabled'] ),
            'product_login_cta_position' => $cta_position,
            'product_login_cta_icon'     => $cta_icon,
            'product_login_cta_discount' => $cta_discount,
            'product_login_cta_pages'    => $cta_pages,
            'product_login_cta_show_guest' => ! empty( $_POST['product_login_cta_show_guest'] ),
            'product_login_cta_show_user'  => ! empty( $_POST['product_login_cta_show_user'] ),
            'product_login_cta_text'       => $cta_text,
            'product_login_cta_text_user'  => $cta_text_user,
            'product_login_cta_button'     => $cta_button,
            'product_login_cta_trigger'       => $cta_trigger,
            'product_login_cta_trigger_value' => $cta_trigval,
            'checkout_otp_enabled'        => ! empty( $_POST['checkout_otp_enabled'] ),
            'checkout_otp_login_timing'   => $chk_timing,
            'checkout_otp_hide_blockui'   => ! empty( $_POST['checkout_otp_hide_blockui'] ),
            'checkout_otp_overlay_text'   => $chk_overlay,
        ];

        // The CTA and checkout OTP cards are locked whenever the master SMS
        // login switch is off.  A locked card must not be writable through a
        // hand-crafted POST either (the browser overlay is only presentation);
        // leave its last valid configuration intact until the master is turned
        // on again.  This mirrors the dependency handling on CashbackPage and
        // prevents an off-screen child toggle from being silently enabled.
        if ( ! $sms_login_enabled ) {
            foreach ( [
                'product_login_cta_enabled',
                'product_login_cta_position',
                'product_login_cta_icon',
                'product_login_cta_discount',
                'product_login_cta_pages',
                'product_login_cta_show_guest',
                'product_login_cta_show_user',
                'product_login_cta_text',
                'product_login_cta_text_user',
                'product_login_cta_button',
                'product_login_cta_trigger',
                'product_login_cta_trigger_value',
                'checkout_otp_enabled',
                'checkout_otp_login_timing',
                'checkout_otp_hide_blockui',
                'checkout_otp_overlay_text',
            ] as $dependent_key ) {
                unset( $update[ $dependent_key ] );
            }
        }

        Options::update( $update );

        // Slug change requires permalink flush
        flush_rewrite_rules( false );

        wp_safe_redirect( add_query_arg( [ 'page' => 'nabz-login', 'updated' => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }
}
