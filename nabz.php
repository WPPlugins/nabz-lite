<?php
/**
 * Plugin Name: نبض لایت (Nabz Lite)
 * Plugin URI:  https://nabz.business/
 * Description: نسخهٔ رایگان نبض برای تحلیل فروش، CRM مشتریان و پیام‌های تراکنشی ووکامرس.
 * Version:     1.4.5
 * Author:      Ali Beheshti
 * Author URI:  https://abeheshti.ir/
 * Text Domain: nabz-lite
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'NABZ_VERSION', '1.4.5' );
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
