<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

use Nabz\Product\Features;

/** Render paid screens inside the free base plugin without allowing interaction. */
final class PremiumPreview {
    private function __construct() {}

    public static function render_page( string $feature, ?callable $renderer = null ): void {
        if ( Features::available( $feature ) && $renderer !== null ) {
            $renderer();
            return;
        }

        echo '<div class="wrap nbz-premium-preview-page">';
        echo '<hr class="wp-header-end">';
        self::render_gate( $feature, true );
        echo '<div class="nbz-premium-preview__surface" inert aria-hidden="true">';
        self::render_mockup( $feature );
        echo '</div></div>';
    }

    /** Render a non-functional product mockup; no paid implementation is loaded. */
    public static function render_section( string $feature ): void {
        if ( Features::available( $feature ) ) {
            do_action( 'nabz_render_premium_section_' . sanitize_key( $feature ) );
            return;
        }
        echo '<section class="nbz-premium-preview-section">';
        self::render_gate( $feature, false );
        echo '<div class="nbz-premium-preview__surface" inert aria-hidden="true">';
        self::render_mockup( $feature );
        echo '</div></section>';
    }

    public static function open_section( string $feature ): void {
        if ( Features::available( $feature ) ) {
            return;
        }
        echo '<section class="nbz-premium-preview-section">';
        self::render_gate( $feature, false );
        echo '<div class="nbz-premium-preview__surface" inert aria-hidden="true">';
    }

    public static function close_section( string $feature ): void {
        if ( Features::available( $feature ) ) {
            return;
        }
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
                'message' => 'برای استفاده از این قابلیت، نبض پریمیوم و اشتراک فعال لازم است.',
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
            ? 'اشتراک نبض پریمیوم را فعال کنید'
            : 'این قابلیت در نبض پریمیوم فعال می‌شود';
        $button        = $addon_loaded ? 'فعال‌سازی اشتراک پریمیوم' : 'دریافت نبض پریمیوم';
        $target_url    = $addon_loaded
            ? add_query_arg( [ 'page' => 'nabz', 'premium_setup' => 1 ], admin_url( 'admin.php' ) )
            : Features::upgrade_url( $feature );
        $modifier      = $page ? ' nbz-premium-gate--page' : ' nbz-premium-gate--section';
        ?>
        <div class="nbz-premium-gate<?php echo esc_attr( $modifier ); ?>" role="note">
            <span class="nbz-premium-gate__mark" aria-hidden="true">PRO</span>
            <div class="nbz-premium-gate__copy">
                <strong><?php echo esc_html( $title ); ?></strong>
                <span><b><?php echo esc_html( $meta['label'] ); ?>:</b> <?php echo esc_html( $meta['description'] ); ?></span>
                <small>رابط کامل قابلیت پایین همین صفحه قابل مشاهده است؛ پس از فعال‌سازی بدون تغییر تنظیمات باز می‌شود.</small>
            </div>
            <a class="button button-primary nbz-premium-gate__cta" href="<?php echo esc_url( $target_url ); ?>"<?php echo $addon_loaded ? '' : ' target="_blank" rel="noopener noreferrer"'; ?>>
                <?php echo esc_html( $button ); ?>
            </a>
        </div>
        <?php
    }

    /** Static HTML only: it demonstrates the product without containing paid logic. */
    private static function render_mockup( string $feature ): void {
        $meta = Features::meta( $feature );
        $cards = [
            Features::SMART_CAMPAIGNS => [ 'انتخاب مخاطب', 'پیشنهاد هوشمند', 'برآورد هزینه' ],
            Features::MESSAGE_ANALYTICS => [ 'پیام‌های ارسال‌شده', 'نرخ کلیک', 'تبدیل به سفارش' ],
            Features::WINBACK_AUTOMATION => [ 'مشتریان در حال بازگشت', 'درآمد بازیافته', 'مراحل دنباله' ],
            Features::ADVANCED_AUTOMATION => [ 'سبد رهاشده', 'یادآور خرید مجدد', 'هشدارهای مدیر' ],
            Features::SMS_LOGIN => [ 'ورود با موبایل', 'تأیید پرداخت', 'برندینگ فرم' ],
            Features::MESSENGERS => [ 'حساب‌های متصل', 'کانال پیش‌فرض', 'مسیر هر پیام' ],
        ];
        $items = $cards[ $feature ] ?? [ 'تنظیمات', 'وضعیت اجرا', 'گزارش عملکرد' ];
        ?>
        <div class="nabz-wrap nbz-premium-static-mockup">
            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title"><?php echo esc_html( $meta['label'] ); ?></h1>
                    <p class="ss-header__subtitle"><?php echo esc_html( $meta['description'] ); ?></p>
                </div>
                <span class="ss-header__badge">پیش‌نمایش</span>
            </div>
            <div class="ss-stats">
                <?php foreach ( $items as $index => $label ) : ?>
                    <div class="ss-stat<?php echo $index === 1 ? ' ss-stat--success' : ''; ?>">
                        <p class="ss-stat__label"><?php echo esc_html( $label ); ?></p>
                        <div class="ss-stat__value"><?php echo esc_html( $index === 0 ? '۱۲۸' : ( $index === 1 ? '۲۴٪' : '۳ فعال' ) ); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="ss-card">
                <div class="ss-card__header"><div><h2 class="ss-card__title">نمای کلی تنظیمات</h2><p class="ss-card__desc">این ماکاپ فقط شکل و کاربرد قابلیت را نشان می‌دهد و هیچ داده‌ای را پردازش یا ذخیره نمی‌کند.</p></div></div>
                <div class="ss-card__body">
                    <table class="widefat striped"><tbody>
                        <?php foreach ( $items as $label ) : ?>
                            <tr><td><?php echo esc_html( $label ); ?></td><td><span class="button button-small">پیکربندی</span></td></tr>
                        <?php endforeach; ?>
                    </tbody></table>
                </div>
            </div>
        </div>
        <?php
    }
}
