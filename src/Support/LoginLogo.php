<?php
namespace Nabz\Support;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;

/** Login branding follows site identity until the merchant chooses an image. */
final class LoginLogo {
    private function __construct() {}

    public static function url( ?array $settings = null ): string {
        $settings = $settings ?? Options::all();
        $attachment_id = absint( $settings['sms_login_logo_id'] ?? 0 );
        if ( $attachment_id > 0 && wp_attachment_is_image( $attachment_id ) ) {
            $url = wp_get_attachment_url( $attachment_id );
            if ( is_string( $url ) && $url !== '' ) {
                return esc_url_raw( $url );
            }
        }

        // Preserve existing URL-only choices from older plugin versions.
        $url = esc_url_raw( (string) ( $settings['sms_login_logo_url'] ?? '' ) );
        return $url !== '' ? $url : self::site_url();
    }

    public static function site_url(): string {
        $logo_id = absint( get_theme_mod( 'custom_logo', 0 ) );
        if ( $logo_id > 0 ) {
            $url = wp_get_attachment_url( $logo_id );
            if ( is_string( $url ) && $url !== '' ) {
                return esc_url_raw( $url );
            }
        }

        // Use the high-resolution site icon, rather than a tiny browser favicon.
        return esc_url_raw( get_site_icon_url( 512 ) );
    }
}
