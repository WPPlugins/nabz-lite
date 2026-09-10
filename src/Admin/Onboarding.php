<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;


use Nabz\Support\Icons;

/**
 * Step-by-step welcome tour shown once right after the plugin is activated.
 *
 * Activation sets the `nabz_onboarding_pending` option (see Plugin::on_activate).
 * While that flag is set, an animated full-screen overlay is injected into the
 * admin footer for users who can manage options. Finishing or skipping the tour
 * clears the flag via a nonce-protected AJAX call, so it never shows again.
 */
class Onboarding {
    private const OPTION = 'nabz_onboarding_pending';

    public function register(): void {
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
        add_action( 'admin_footer',          [ $this, 'render' ] );
        add_action( 'wp_ajax_nabz_onboarding_complete', [ $this, 'ajax_complete' ] );
    }

    private function should_show(): bool {
        if ( ! current_user_can( 'manage_options' ) ) {
            return false;
        }
        // ?nabz_tour=1 روی هر صفحهٔ پیشخوان، راهنما را برای مرور دوباره نشان می‌دهد.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin display flag; no state is changed.
        if ( isset( $_GET['nabz_tour'] ) ) {
            return true;
        }
        return (string) get_option( self::OPTION, '' ) === '1';
    }

    public function enqueue(): void {
        if ( ! $this->should_show() ) {
            return;
        }
        wp_enqueue_style( 'nabz-onboarding', NABZ_URL . 'assets/css/onboarding.css', [], NABZ_VERSION );
        wp_enqueue_script( 'nabz-onboarding', NABZ_URL . 'assets/js/onboarding.js', [], NABZ_VERSION, true );
        wp_localize_script( 'nabz-onboarding', 'NabzOnboarding', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'nabz_onboarding' ),
        ] );
    }

    public function ajax_complete(): void {
        check_ajax_referer( 'nabz_onboarding', '_wpnonce' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error();
        }
        delete_option( self::OPTION );
        wp_send_json_success();
    }

    /** key => admin page slug for the "go to this section" link. */
    private function steps(): array {
        return [
            [
                'icon'  => 'heart',
                'badge' => 'خوش آمدید',
                'title' => 'به نبض خوش آمدید',
                'desc'  => 'تحلیل فروش و CRM ووکامرس از همین حالا رایگان فعال‌اند. در چند گام کوتاه بخش‌های رایگان و پیش‌نمایش قابلیت‌های پریمیوم را می‌بینید.',
                'link'  => '',
                'tone'  => 'rose',
            ],
            [
                'icon'  => 'shield',
                'badge' => 'گام ۱',
                'title' => 'اتصال و اعتبار',
                'desc'  => 'قابلیت‌های رایگان نبض بدون اشتراک کار می‌کنند. هر زمان خواستید پیام بفرستید، حساب نبض و کیف پول ارسال را از این صفحه به سایت وصل کنید.',
                'link'  => 'nabz',
                'tone'  => 'emerald',
            ],
            [
                'icon'  => 'chart-line',
                'badge' => 'گام ۲',
                'title' => 'داشبورد فروش',
                'desc'  => 'فروش کل، نرخ بازگشت مشتری، LTV، نرخ ریزش و کوهورت‌های خرید را با داده‌های واقعی ووکامرس ببینید.',
                'link'  => 'nabz-sales',
                'tone'  => 'blue',
            ],
            [
                'icon'  => 'megaphone',
                'badge' => 'گام ۳',
                'title' => 'مشتریان و CRM',
                'desc'  => 'مشتریان را با RFM و رفتار خرید سگمنت‌بندی، جست‌وجو و تگ‌گذاری کنید؛ این بخش کاملاً رایگان و فعال است.',
                'link'  => 'nabz-customers',
                'tone'  => 'violet',
            ],
            [
                'icon'  => 'clock',
                'badge' => 'گام ۴',
                'title' => 'مدیریت پیام‌ها',
                'desc'  => 'پیام‌های تراکنشی را مدیریت کنید. رابط کمپین هوشمند را هم می‌بینید و با نبض پریمیوم می‌توانید آن را فعال کنید.',
                'link'  => 'nabz-messages',
                'tone'  => 'amber',
            ],
            [
                'icon'  => 'smartphone',
                'badge' => 'گام ۵',
                'title' => 'قابلیت‌های پریمیوم',
                'desc'  => 'کمپین هوشمند، آنالیتیکس پیام، بازگشت خودکار، اتوماسیون پیشرفته و ورود/پرداخت OTP در منو قابل پیش‌نمایش‌اند.',
                'link'  => 'nabz-analytics',
                'tone'  => 'teal',
            ],
            [
                'icon'  => 'list',
                'badge' => 'گام ۶',
                'title' => 'گزارش‌ها و لاگ',
                'desc'  => 'وضعیت صف ارسال و آخرین رویدادهای سامانه را ببینید؛ برای عیب‌یابی سریع، جزئیات هر رویداد این‌جا ثبت می‌شود.',
                'link'  => 'nabz-logs',
                'tone'  => 'slate',
            ],
            [
                'icon'  => 'check-circle',
                'badge' => 'آماده‌اید!',
                'title' => 'همه‌چیز آماده است',
                'desc'  => 'از داشبورد فروش و CRM شروع کنید؛ اتصال سرویس ارسال و ارتقا به Premium هر زمان که نیاز داشتید در دسترس است.',
                'link'  => 'nabz-sales',
                'tone'  => 'emerald',
                'cta'   => 'بزن بریم 🚀',
            ],
        ];
    }

    public function render(): void {
        if ( ! $this->should_show() ) {
            return;
        }
        $steps = $this->steps();
        $total = count( $steps );
        ?>
        <div class="nbz-onb" id="nbz-onb" role="dialog" aria-modal="true" aria-label="راهنمای شروع نبض" hidden>
            <div class="nbz-onb__backdrop" data-onb-skip></div>
            <div class="nbz-onb__modal" role="document">
                <button type="button" class="nbz-onb__close" data-onb-skip aria-label="رد کردن راهنما">
                    <?php echo wp_kses( Icons::get( 'x-circle' ), Icons::allowed_html() ); ?>
                </button>

                <div class="nbz-onb__bar"><span class="nbz-onb__bar-fill" style="width:0%"></span></div>

                <div class="nbz-onb__stage">
                    <?php foreach ( $steps as $i => $st ) :
                        $url = $st['link'] !== '' ? admin_url( 'admin.php?page=' . $st['link'] ) : '';
                    ?>
                        <section class="nbz-onb__step<?php echo $i === 0 ? ' is-active' : ''; ?>" data-onb-step="<?php echo (int) $i; ?>" data-tone="<?php echo esc_attr( $st['tone'] ); ?>"<?php echo $i === 0 ? '' : ' hidden'; ?>>
                            <div class="nbz-onb__art">
                                <span class="nbz-onb__blob nbz-onb__blob--1"></span>
                                <span class="nbz-onb__blob nbz-onb__blob--2"></span>
                                <span class="nbz-onb__ring"></span>
                                <span class="nbz-onb__icon"><?php echo wp_kses( Icons::get( $st['icon'] ), Icons::allowed_html() ); ?></span>
                            </div>
                            <span class="nbz-onb__badge"><?php echo esc_html( $st['badge'] ); ?></span>
                            <h2 class="nbz-onb__title"><?php echo esc_html( $st['title'] ); ?></h2>
                            <p class="nbz-onb__desc"><?php echo esc_html( $st['desc'] ); ?></p>
                            <?php if ( $url !== '' && empty( $st['cta'] ) ) : ?>
                                <a class="nbz-onb__golink" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener">
                                    رفتن به این بخش <?php echo wp_kses( Icons::get( 'corner-down-right' ), Icons::allowed_html() ); ?>
                                </a>
                            <?php elseif ( ! empty( $st['cta'] ) ) : ?>
                                <a class="nbz-onb__golink nbz-onb__golink--cta" href="<?php echo esc_url( $url ); ?>" data-onb-finish-link>
                                    <?php echo esc_html( $st['cta'] ); ?>
                                </a>
                            <?php endif; ?>
                        </section>
                    <?php endforeach; ?>
                </div>

                <div class="nbz-onb__dots">
                    <?php for ( $i = 0; $i < $total; $i++ ) : ?>
                        <button type="button" class="nbz-onb__dot<?php echo $i === 0 ? ' is-active' : ''; ?>" data-onb-dot="<?php echo (int) $i; ?>" aria-label="گام <?php echo (int) ( $i + 1 ); ?>"></button>
                    <?php endfor; ?>
                </div>

                <div class="nbz-onb__nav">
                    <button type="button" class="nbz-onb__btn nbz-onb__btn--ghost" data-onb-prev hidden>قبلی</button>
                    <span class="nbz-onb__count"><span data-onb-current>1</span> / <?php echo (int) $total; ?></span>
                    <button type="button" class="nbz-onb__btn nbz-onb__btn--primary" data-onb-next>بعدی</button>
                    <button type="button" class="nbz-onb__btn nbz-onb__btn--primary" data-onb-finish hidden>پایان</button>
                </div>
            </div>
        </div>
        <?php
    }
}
