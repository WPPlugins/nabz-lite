<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

use Nabz\Product\Features;

/** Render shared Premium interfaces as locked previews in Lite. */
final class PremiumPreview {
    private function __construct() {}

    public static function render_page( string $feature, ?callable $renderer = null ): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( Features::available( $feature ) && $renderer !== null ) {
            $renderer();
            return;
        }

        echo '<div class="wrap nbz-premium-preview-page">';
        echo '<hr class="wp-header-end">';
        self::render_gate( $feature, true );
        echo '<div class="nbz-premium-preview__surface" data-nbz-premium-preview>';
        ob_start();
        PremiumPreviewData::render( $feature );
        // First-party views escape each value; locking changes controls without stripping SVG or static CSS.
        echo self::lock_markup( (string) ob_get_clean(), $feature === Features::SMS_LOGIN ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped shared view output, never user HTML.
        echo '</div></div>';
    }

    /** Render real shared settings without loading paid data providers or handlers. */
    public static function render_section( string $feature, string $context = '' ): void {
        if ( Features::available( $feature ) ) {
            do_action( 'nabz_render_premium_section_' . sanitize_key( $feature ) );
            return;
        }
        echo '<section class="nbz-premium-preview-section">';
        self::render_gate( $feature, false );
        echo '<div class="nbz-premium-preview__surface" data-nbz-premium-preview>';
        ob_start();
        PremiumPreviewData::render( $feature, true, $context );
        // First-party views escape each value; locking changes controls without stripping SVG or static CSS.
        echo self::lock_markup( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped shared view output, never user HTML.
        echo '</div></section>';
    }

    public static function open_section( string $feature ): void {
        if ( Features::available( $feature ) ) {
            return;
        }
        echo '<section class="nbz-premium-preview-section">';
        self::render_gate( $feature, false );
        echo '<div class="nbz-premium-preview__surface" data-nbz-premium-preview>';
        ob_start();
    }

    public static function close_section( string $feature ): void {
        if ( Features::available( $feature ) ) {
            return;
        }
        // First-party views escape each value; locking changes controls without stripping SVG or static CSS.
        echo self::lock_markup( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped shared view output, never user HTML.
        echo '</div></section>';
    }

    public static function menu_title( string $title, string $feature ): string {
        if ( Features::available( $feature ) ) {
            return $title;
        }
        return $title . ' <span class="nabz-pro-menu-badge">PRO</span>';
    }

    public static function deny_post( string $feature, string $page ): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
                wp_send_json_error( [
                    'code'    => 'nabz_forbidden',
                    'message' => 'دسترسی کافی ندارید.',
                ], 403 );
            }
            wp_die( 'دسترسی کافی ندارید.', 'خطای دسترسی', [ 'response' => 403 ] );
        }
        if ( Features::available( $feature ) ) {
            return;
        }
        if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
            wp_send_json_error( [
                'code'    => 'nabz_premium_required',
                'message' => 'این قابلیت به افزونهٔ پریمیوم و اشتراک فعال نبض نیاز دارد.',
                'upgrade' => Features::upgrade_url( $feature ),
            ], 403 );
        }
        wp_safe_redirect( add_query_arg( [
            'page'             => sanitize_key( $page ),
            'premium_required' => sanitize_key( $feature ),
        ], admin_url( 'admin.php' ) ) );
        exit;
    }

    private static function render_gate( string $feature, bool $page ): void {
        $meta          = Features::meta( $feature );
        $addon_loaded  = Features::addon_loaded();
        $title         = $addon_loaded
            ? 'اشتراک فعال نبض پریمیوم لازم است'
            : 'این قابلیت در نبض پریمیوم فعال می‌شود';
        $button        = $addon_loaded ? 'وضعیت اشتراک' : 'دریافت پریمیوم';
        $target_url    = $addon_loaded
            ? admin_url( 'admin.php?page=nabz#nabz-premium-subscription' )
            : Features::upgrade_url( $feature );
        $modifier      = $page ? ' nbz-premium-gate--page' : ' nbz-premium-gate--section';
        ?>
        <div class="nbz-premium-gate<?php echo esc_attr( $modifier ); ?>" role="note">
            <span class="nbz-premium-gate__mark"><?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?> پریمیوم</span>
            <div class="nbz-premium-gate__copy">
                <strong><?php echo esc_html( $title ); ?></strong>
                <span><b><?php echo esc_html( $meta['label'] ); ?>:</b> <?php echo esc_html( $meta['description'] ); ?></span>
                <small>همهٔ تنظیمات قابل مشاهده‌اند؛ تغییر، ذخیره و اجرا در نسخهٔ پریمیوم فعال می‌شود. تب‌ها و توضیحات را می‌توانید مرور کنید.</small>
            </div>
            <a class="button button-primary nbz-premium-gate__cta" href="<?php echo esc_url( $target_url ); ?>"<?php echo $addon_loaded ? '' : ' target="_blank" rel="noopener noreferrer"'; ?>>
                <?php echo esc_html( $button ); ?>
            </a>
        </div>
        <?php
    }

    /**
     * These tags are produced by our escaped PHP views, never by user HTML.
     * Parse only opening controls, respecting quoted attributes (including >).
     * Native disabled controls work without JS; forms become non-submitting
     * containers. Keep the existing server entitlement guards independently.
     */
    public static function lock_markup( string $html, bool $interactive_login = false ): string {
        $html = preg_replace( '~</form\s*>~i', '</div>', $html );
        return (string) preg_replace_callback(
            '~<(input|textarea|select|button|a|form|fieldset|div)\b(?:[^>\"\']|\"[^\"]*\"|\'[^\']*\')*>~i',
            static function ( array $match ) use ( $interactive_login ): string {
                $tag = strtolower( $match[1] );
                $attrs = wp_kses_hair( substr( $match[0], strlen( $match[1] ) + 1, -1 ), wp_allowed_protocols() );
                if ( $tag === 'div' ) {
                    unset( $attrs['inert'] );
                } elseif ( $tag === 'fieldset' ) {
                    $attrs['disabled'] = [ 'value' => 'disabled' ];
                    $attrs['data-nbz-preview-dependent'] = [ 'value' => '' ];
                } elseif ( $tag === 'form' ) {
                    $tag = 'div';
                    unset( $attrs['action'], $attrs['method'], $attrs['enctype'], $attrs['onsubmit'] );
                } elseif ( $tag === 'a' ) {
                    $classes = ' ' . ( $attrs['class']['value'] ?? '' ) . ' ';
                    if ( strpos( $classes, ' nbz-help-link ' ) !== false || isset( $attrs['data-nbz-preview-nav'] ) ) {
                        return $match[0];
                    }
                    unset( $attrs['href'], $attrs['target'] );
                    $attrs['role'] = [ 'value' => 'link' ];
                    $attrs['tabindex'] = [ 'value' => '-1' ];
                    $attrs['aria-disabled'] = [ 'value' => 'true' ];
                } elseif ( $interactive_login && $tag === 'input'
                    && in_array( $attrs['type']['value'] ?? '', [ 'radio', 'checkbox' ], true )
                    && in_array( $attrs['name']['value'] ?? '', [ 'sms_login_auth_method', 'sms_login_display_mode', 'product_login_cta_enabled', 'product_login_cta_pages[]' ], true )
                ) {
                    $attrs['data-nbz-preview-control'] = [ 'value' => '' ];
                } elseif ( $tag !== 'button' || ( ! isset( $attrs['data-tab-target'] ) && ! isset( $attrs['data-campaign-mode'] )
                    && ! ( $interactive_login && ( isset( $attrs['data-ss-preview'] ) || isset( $attrs['data-ss-close'] ) || isset( $attrs['data-nbz-demo-tab'] ) ) ) ) ) {
                    $attrs['disabled'] = [ 'value' => 'disabled' ];
                    $attrs['aria-disabled'] = [ 'value' => 'true' ];
                    $attrs['title'] = [ 'value' => 'قفل است — ویژهٔ نبض پریمیوم' ];
                }
                $out = '<' . $tag;
                foreach ( $attrs as $name => $attr ) {
                    $out .= ' ' . $name . '="' . esc_attr( $attr['value'] ) . '"';
                }
                return $out . '>';
            },
            $html
        );
    }
}
