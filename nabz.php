<?php
/**
 * Plugin Name: نبض لایت | افزایش فروش
 * Plugin URI:  https://nabz.business/
 * Description: ابزار رایگان افزایش فروش ووکامرس با مدیریت مشتریان، تحلیل فروش، کش‌بک، بازیابی سبد رهاشده و ورود پیامکی.
 * Version:     1.5.22
 * Author:      Ali Beheshti
 * Text Domain: nabz-lite
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'NABZ_VERSION', '1.5.22' );
define( 'NABZ_EDITION', 'lite' );
define( 'NABZ_FILE', __FILE__ );
define( 'NABZ_PATH', plugin_dir_path( __FILE__ ) );
define( 'NABZ_URL', plugin_dir_url( __FILE__ ) );
define( 'NABZ_BASENAME', plugin_basename( __FILE__ ) );

// All order reads/writes use WooCommerce CRUD objects. Declare HPOS support
// before WooCommerce initializes its feature controller.
add_action( 'before_woocommerce_init', static function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'cart_checkout_blocks',
            __FILE__,
            true
        );
    }
} );

// Composer autoload if available, fallback to a tiny PSR-4 autoloader.
if ( file_exists( NABZ_PATH . 'vendor/autoload.php' ) ) {
    require_once NABZ_PATH . 'vendor/autoload.php';
} else {
    spl_autoload_register( static function ( $class ) {
        $prefix = 'Nabz\\';
        if ( strpos( $class, $prefix ) !== 0 ) {
            return;
        }
        $relative = str_replace( '\\', DIRECTORY_SEPARATOR, substr( $class, strlen( $prefix ) ) );
        $file = NABZ_PATH . 'src' . DIRECTORY_SEPARATOR . $relative . '.php';
        if ( is_readable( $file ) ) {
            require_once $file;
        }
    } );
}

register_activation_hook( __FILE__, [ \Nabz\Plugin::class, 'on_activate' ] );
register_deactivation_hook( __FILE__, [ \Nabz\Plugin::class, 'on_deactivate' ] );

add_action( 'plugins_loaded', static function () {
    \Nabz\Plugin::instance()->boot();
} );

add_action( 'admin_notices', static function () {
    if ( current_user_can( 'activate_plugins' ) && defined( 'NABZ_PREMIUM_VERSION' ) && version_compare( NABZ_PREMIUM_VERSION, '1.3.0', '<' ) ) {
        echo '<div class="notice notice-warning"><p><strong>نبض پریمیوم را به نسخهٔ ۱.۳.۰ یا جدیدتر به‌روزرسانی کنید.</strong> امکانات لایت فعال‌اند؛ اجرای امکانات پریمیوم پس از به‌روزرسانی افزودنی از سر گرفته می‌شود.</p></div>';
    }
} );
