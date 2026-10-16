<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use Nabz\Container;
use Nabz\Product\Features;
use Nabz\Settings\Options;

class TimingPage {
    public function __construct( Container $c ) {}

    public function render(): void {
        if ( current_user_can( 'manage_options' ) ) {
            ( new \Nabz\Admin\Views\TimingView() )->render( Options::all() );
        }
    }

    public function save(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'دسترسی کافی ندارید.', 'خطای دسترسی', [ 'response' => 403 ] );
        }
        check_admin_referer( 'nabz_save_timing' );
        $advanced = Features::available( Features::ADVANCED_AUTOMATION );
        $fields = [ 'delivery_eta_days' ];
        if ( $advanced ) {
            $fields = array_merge( $fields, [
                'post_purchase_delay_days', 'inactive_customer_days',
                'loyal_min_orders', 'loyal_window_days', 'high_views_threshold',
                'reorder_delay_days', 'reorder_category',
                'alert_sales_drop_percent', 'alert_sales_drop_window',
            ] );
        }
        $update = [];
        foreach ( $fields as $f ) {
            if ( isset( $_POST[ $f ] ) ) {
                $update[ $f ] = max( 0, (int) $_POST[ $f ] );
            }
        }
        $update = array_merge( $update, \Nabz\Settings\CartRecovery::posted_settings( $_POST ) );
        if ( isset( $update['delivery_eta_days'] ) ) {
            $update['delivery_eta_days'] = min( 365, $update['delivery_eta_days'] );
        }
        // Checkbox toggles (absent = off).
        $toggles = [];
        if ( $advanced ) {
            $toggles = array_merge( $toggles, [ 'reorder_enabled', 'alert_sales_drop_enabled', 'alert_whale_cart_enabled' ] );
        }
        foreach ( $toggles as $f ) {
            $update[ $f ] = ! empty( $_POST[ $f ] );
        }
        // «Set & forget»: enabling reorder also enables its SMS type so the
        // merchant doesn't have to flip it in the Messages page too.
        if ( ! empty( $update['reorder_enabled'] ) ) {
            $msgs = (array) ( $update['enabled_messages'] ?? Options::get( 'enabled_messages', [] ) );
            $msgs['reorder_reminder'] = true;
            $update['enabled_messages'] = $msgs;
        }
        Options::update( $update );
        wp_safe_redirect( add_query_arg( [ 'page' => 'nabz-timing', 'updated' => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }
}
