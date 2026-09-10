<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;


use Nabz\Api\Client;
use Nabz\Container;
use Nabz\Product\Features;
use Nabz\Settings\Options;

class LicensePage {
    private const OTP_SMS_COST_IRR      = 3000;
    private const STANDARD_SMS_COST_IRR = 4000;

    private Client $client;

    public function __construct( Container $c ) {
        $this->client = $c->get( Client::class );
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $settings = Options::all();
        $breaker  = get_option( 'nabz_breaker', [] );
        $premium_active = Features::premium_active();
        $has_connection = trim( (string) ( $settings['installation_token'] ?? '' ) ) !== '';
        $needs_premium_license = Features::addon_loaded() && ! $premium_active;

        // Keep calculations in rials to match the API, but show monetary values
        // in tomans throughout the UI.
        $is_v1             = ( $settings['api_flavor'] ?? '' ) === Client::FLAVOR_V1;
        $balance           = (int) ( $is_v1 ? ( $settings['wallet_balance_irr'] ?? 0 ) : ( $settings['sms_credit_balance'] ?? 0 ) );
        $display_balance   = $is_v1 ? intdiv( max( 0, $balance ), 10 ) : max( 0, $balance );
        $display_otp_cost  = intdiv( self::OTP_SMS_COST_IRR, 10 );
        $display_sms_cost  = intdiv( self::STANDARD_SMS_COST_IRR, 10 );
        $balance_label     = $is_v1 ? 'اعتبار کیف پول' : 'اعتبار پیامک باقی‌مانده';
        $balance_unit      = $is_v1 ? 'تومان' : 'پیامک';
        $otp_capacity      = $is_v1 ? intdiv( max( 0, $balance ), self::OTP_SMS_COST_IRR ) : max( 0, $balance );
        $sms_capacity      = $is_v1 ? intdiv( max( 0, $balance ), self::STANDARD_SMS_COST_IRR ) : max( 0, $balance );

        $connected   = ! empty( $settings['backend_connected'] );
        $last_sync   = (int) ( $settings['last_sync'] ?? 0 );
        $sync_error  = (string) ( $settings['last_sync_error'] ?? '' );
        $last_sync_h = $last_sync > 0
            ? sprintf(
                /* translators: %s: human-readable time difference */
                '%s پیش',
                human_time_diff( $last_sync, time() )
            )
            : 'هنوز همگام‌سازی نشده';
        ?>
        <div class="wrap">

            <hr class="wp-header-end">

            <div class="nabz-wrap">

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'shield-alt' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        نبض — اتصال و اعتبار
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'activate-license', 'اتصال و اعتبار' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h1>
                    <p class="ss-header__subtitle">در این صفحه وضعیت اتصال سرویس‌ها و کیف پول را می‌بینید.</p>
                </div>
                <span class="ss-header__badge">نسخه <?php echo esc_html( NABZ_VERSION ); ?></span>
            </div>

            <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only notices returned by nonce-protected admin-post handlers. ?>
            <?php if ( ! empty( $_GET['synced'] ) ) : ?>
                <div class="notice notice-<?php echo $connected ? 'success' : 'error'; ?>"><p>
                    <?php echo $connected ? 'همگام‌سازی با سرور با موفقیت انجام شد.' : 'همگام‌سازی ناموفق بود: ' . esc_html( $sync_error ?: 'خطای نامشخص' ); ?>
                </p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['err'] ) ) : ?>
                <div class="notice notice-error"><p><?php echo esc_html( sanitize_text_field( (string) wp_unslash( $_GET['err'] ) ) ); ?></p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['msg'] ) ) : ?>
                <div class="notice notice-warning"><p><?php echo esc_html( sanitize_text_field( (string) wp_unslash( $_GET['msg'] ) ) ); ?></p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['welcome'] ) ) : ?>
                <div class="notice notice-success"><p>سرویس ارسال پیام برای این سایت با موفقیت متصل شد.</p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['premium_setup'] ) && $needs_premium_license ) : ?>
                <div class="notice notice-warning"><p><strong>برای فعال‌شدن نبض پریمیوم، لایسنس این سایت را وارد و تأیید کنید.</strong> تا پیش از تأیید، همهٔ قابلیت‌های Pro قفل هستند.</p></div>
            <?php endif; ?>
            <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>

            <?php if ( is_array( $breaker ) && ( $breaker['state'] ?? '' ) === 'open' ) : ?>
                <div class="notice notice-warning"><p>توجه: مدار حفاظتی ارتباط با سرور باز است — تماس‌های خروجی موقتاً متوقف شده‌اند.</p></div>
            <?php endif; ?>

            <?php if ( ! $has_connection || $needs_premium_license ) : ?>
                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'globe' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                <?php echo $needs_premium_license ? 'فعال‌سازی لایسنس نبض پریمیوم' : 'اتصال سرویس ارسال پیام'; ?>
                            </h2>
                            <p class="ss-card__desc">
                                <?php if ( $needs_premium_license ) : ?>
                                    کلید لایسنس همین دامنه را وارد کنید. نصب‌بودن افزونه به‌تنهایی هیچ قابلیت Pro را فعال نمی‌کند.
                                <?php else : ?>
                                    امکانات محلی نبض رایگان و فعال‌اند. فقط برای ارسال پیام و شارژ کیف پول، حساب نبض را به این سایت متصل کنید.
                                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'nabz_reg_activate_license' ); ?>
                        <input type="hidden" name="action" value="nabz_reg_activate_license">
                        <div class="ss-card__body">
                            <div class="ss-field">
                                <label class="ss-field__label" for="nabz_connection_key"><?php echo $needs_premium_license ? 'کلید لایسنس نبض پریمیوم' : 'کلید اتصال حساب نبض'; ?></label>
                                <input id="nabz_connection_key" class="nbz-license-key-input" name="license_key" type="text" dir="ltr" required autocomplete="off" autocapitalize="off" spellcheck="false" placeholder="<?php echo esc_attr( $needs_premium_license ? 'کلید لایسنس را وارد کنید' : 'کلید اتصال را وارد کنید' ); ?>">
                                <p class="ss-field__hint">این کلید فقط یک‌بار با هویت همین نصب مبادله و سپس از وردپرس پاک می‌شود.<?php echo $has_connection ? ' واردکردن کلید جدید، اتصال قبلی را جایگزین می‌کند.' : ''; ?></p>
                            </div>
                            <div class="ss-kv" style="margin-top:18px">
                                <div class="ss-kv__row">
                                    <span class="ss-kv__key">دامنهٔ متصل‌شونده</span>
                                    <span class="ss-kv__val"><span class="ss-code" dir="ltr"><?php echo esc_html( Client::current_domain() ); ?></span></span>
                                </div>
                            </div>
                            <p class="ss-field__hint" style="margin:18px 0 0">
                                حساب یا کلید اتصال ندارید؟
                                <a href="https://nabz.business/account" target="_blank" rel="noopener noreferrer">ورود یا ساخت حساب در nabz.business</a>
                            </p>
                        </div>
                        <div class="ss-card__footer">
                            <button type="submit" class="button button-primary">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'yes' ), \Nabz\Support\Icons::allowed_html() ); ?> <?php echo $needs_premium_license ? 'تأیید و فعال‌سازی پریمیوم' : 'اتصال سرویس ارسال'; ?>
                            </button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <div class="ss-stats">
                <div class="ss-stat ss-stat--success">
                    <p class="ss-stat__label">نسخهٔ در حال استفاده:</p>
                    <div class="ss-stat__value">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'yes-alt' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        <?php echo $premium_active ? 'پریمیوم' : 'لایت'; ?>
                    </div>
                </div>
                <div class="ss-stat">
                    <p class="ss-stat__label"><?php echo esc_html( $balance_label ); ?></p>
                    <div class="ss-stat__value">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'email' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        <?php if ( $is_v1 ) : ?>
                            <span class="nbz-money">
                                <span class="nbz-money__amount"><?php echo esc_html( number_format_i18n( $display_balance  ) ); ?></span>
                                <span class="nbz-money__unit">تومان</span>
                            </span>
                        <?php else : ?>
                            <?php echo esc_html( number_format_i18n( $display_balance ) . ' ' . esc_html( $balance_unit  ) ); ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ss-stat <?php echo $connected ? 'ss-stat--success' : 'ss-stat--danger'; ?>">
                    <p class="ss-stat__label">سرویس ارسال پیام</p>
                    <div class="ss-stat__value">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( $connected ? 'yes-alt' : 'dismiss' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        <?php echo $connected ? 'متصل' : 'قطع'; ?>
                    </div>
                </div>
            </div>

            <div class="ss-card">
                <div class="ss-card__header">
                    <h2 class="ss-card__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'info-outline' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        وضعیت نسخه‌ها و سرویس
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'activate-license', 'وضعیت نسخه‌ها و سرویس' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h2>
                </div>
                <div class="ss-card__body">
                    <div class="ss-kv">
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">نام سایت</span>
                            <span class="ss-kv__val"><?php echo esc_html( $settings['site_name'] ?: '—' ); ?></span>
                        </div>
                        <div class="ss-kv__row">
                            <span class="ss-kv__key"><?php echo esc_html( $is_v1 ? 'اعتبار کیف پول' : 'اعتبار پیامک' ); ?></span>
                            <span class="ss-kv__val">
                                <?php if ( $is_v1 ) : ?>
                                    <span class="nbz-money">
                                        <span class="nbz-money__amount"><?php echo esc_html( number_format_i18n( $display_balance  ) ); ?></span>
                                        <span class="nbz-money__unit">تومان</span>
                                    </span>
                                <?php else : ?>
                                    <?php echo esc_html( number_format_i18n( $display_balance ) . ' ' . esc_html( $balance_unit  ) ); ?>
                                <?php endif; ?>
                            </span>
                        </div>
                        <?php if ( $is_v1 ) : ?>
                        <div class="ss-kv__row">
                            <span class="ss-kv__key ss-kv__key--with-help">
                                <span>معادل پیامک OTP</span>
                                <button
                                    type="button"
                                    class="nbz-capacity-help"
                                    data-nbz-capacity-help
                                    data-tooltip="راهنمای محاسبه"
                                    aria-label="راهنمای محاسبه پیامک OTP"
                                    aria-haspopup="dialog"
                                    aria-controls="nbz-sms-capacity-help"
                                    aria-expanded="false"
                                ><?php echo wp_kses( \Nabz\Support\Icons::get( 'info' ), \Nabz\Support\Icons::allowed_html() ); ?></button>
                            </span>
                            <span class="ss-kv__val"><?php echo esc_html( number_format_i18n( $otp_capacity  ) ); ?> پیامک یک‌بخشی</span>
                        </div>
                        <div class="ss-kv__row">
                            <span class="ss-kv__key ss-kv__key--with-help">
                                <span>معادل پیامک عادی</span>
                                <button
                                    type="button"
                                    class="nbz-capacity-help"
                                    data-nbz-capacity-help
                                    data-tooltip="راهنمای محاسبه"
                                    aria-label="راهنمای محاسبه پیامک عادی"
                                    aria-haspopup="dialog"
                                    aria-controls="nbz-sms-capacity-help"
                                    aria-expanded="false"
                                ><?php echo wp_kses( \Nabz\Support\Icons::get( 'info' ), \Nabz\Support\Icons::allowed_html() ); ?></button>
                            </span>
                            <span class="ss-kv__val"><?php echo esc_html( number_format_i18n( $sms_capacity  ) ); ?> پیامک یک‌بخشی</span>
                        </div>
                        <?php endif; ?>
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">دامنه فعلی</span>
                            <span class="ss-kv__val"><span class="ss-code"><?php echo esc_html( Client::current_domain() ); ?></span></span>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ( $is_v1 ) : ?>
            <div class="nbz-modal nbz-capacity-modal" id="nbz-sms-capacity-help" hidden>
                <div class="nbz-modal__backdrop" data-nbz-capacity-close></div>
                <div
                    class="nbz-modal__box nbz-capacity-modal__box"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="nbz-sms-capacity-title"
                    aria-describedby="nbz-sms-capacity-desc"
                    tabindex="-1"
                    data-nbz-capacity-dialog
                >
                    <div class="nbz-modal__head">
                        <h2 class="nbz-modal__title" id="nbz-sms-capacity-title">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'info' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            اعتبار پیامک چطور محاسبه می‌شود؟
                        </h2>
                        <button type="button" class="nbz-modal__close" data-nbz-capacity-close aria-label="بستن">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'x-circle' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        </button>
                    </div>
                    <div class="nbz-modal__body nbz-capacity-modal__body">
                        <p id="nbz-sms-capacity-desc">
                            کیف پول شما یک اعتبار مشترک دارد. اعداد این صفحه نشان می‌دهند اگر تمام اعتبار فعلی فقط برای یک نوع پیام مصرف شود، تقریباً چند پیامک قابل ارسال است.
                        </p>

                        <div class="nbz-capacity-modal__rates">
                            <article class="nbz-capacity-rate nbz-capacity-rate--otp">
                                <span class="nbz-capacity-rate__icon"><?php echo wp_kses( \Nabz\Support\Icons::get( 'shield' ), \Nabz\Support\Icons::allowed_html() ); ?></span>
                                <div>
                                    <strong>پیامک OTP</strong>
                                    <span>کد ورود و تأیید هویت</span>
                                </div>
                                <b>
                                    <span class="nbz-money">
                                        <span class="nbz-money__amount"><?php echo esc_html( number_format_i18n( $display_otp_cost  ) ); ?></span>
                                        <span class="nbz-money__unit">تومان</span>
                                    </span>
                                </b>
                            </article>
                            <article class="nbz-capacity-rate">
                                <span class="nbz-capacity-rate__icon"><?php echo wp_kses( \Nabz\Support\Icons::get( 'message' ), \Nabz\Support\Icons::allowed_html() ); ?></span>
                                <div>
                                    <strong>پیامک عادی</strong>
                                    <span>سفارش، اطلاع‌رسانی و کمپین</span>
                                </div>
                                <b>
                                    <span class="nbz-money">
                                        <span class="nbz-money__amount"><?php echo esc_html( number_format_i18n( $display_sms_cost  ) ); ?></span>
                                        <span class="nbz-money__unit">تومان</span>
                                    </span>
                                </b>
                                <small>برای هر بخش</small>
                            </article>
                        </div>

                        <div class="nbz-capacity-formula">
                            <span>محاسبه با اعتبار فعلی شما</span>
                            <strong>
                                <span class="nbz-money">
                                    <span class="nbz-money__amount"><?php echo esc_html( number_format_i18n( $display_balance  ) ); ?></span>
                                    <span class="nbz-money__unit">تومان</span>
                                </span>
                            </strong>
                            <div>
                                <p>
                                    <b><?php echo esc_html( number_format_i18n( $display_balance  ) ); ?></b>
                                    ÷ <b><?php echo esc_html( number_format_i18n( $display_otp_cost  ) ); ?></b>
                                    = حدود <strong><?php echo esc_html( number_format_i18n( $otp_capacity  ) ); ?> پیامک OTP</strong>
                                </p>
                                <p>
                                    <b><?php echo esc_html( number_format_i18n( $display_balance  ) ); ?></b>
                                    ÷ <b><?php echo esc_html( number_format_i18n( $display_sms_cost  ) ); ?></b>
                                    = حدود <strong><?php echo esc_html( number_format_i18n( $sms_capacity  ) ); ?> پیامک عادی</strong>
                                </p>
                            </div>
                        </div>

                        <div class="nbz-capacity-notes">
                            <h3>«یک‌بخشی» یعنی چه؟</h3>
                            <p>پیام فارسی تا ۷۰ نویسه معمولاً یک بخش است. اگر متن بلندتر شود، پیام چندبخشی می‌شود و هزینه هر بخش جداگانه از کیف پول کم خواهد شد. در پیام‌های چندبخشی فارسی، هر بخش معمولاً ظرفیت کمتری دارد.</p>
                            <p>پیام انگلیسی معمولاً تا ۱۶۰ نویسه یک‌بخشی است. نوع نویسه‌ها، لینک و متن نهایی می‌تواند تعداد بخش‌ها را تغییر دهد؛ نبض تعداد واقعی بخش‌ها را هنگام ارسال محاسبه می‌کند.</p>
                            <p class="nbz-capacity-notes__shared"><?php echo wp_kses( \Nabz\Support\Icons::get( 'info' ), \Nabz\Support\Icons::allowed_html() ); ?> مصرف OTP و پیامک عادی از همین کیف پول مشترک کم می‌شود؛ این دو عدد اعتبار جداگانه نیستند.</p>
                        </div>

                        <div class="nbz-capacity-modal__actions">
                            <button type="button" class="button button-primary" data-nbz-capacity-close>متوجه شدم</button>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="ss-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'globe' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            وضعیت اتصال به سرور
                            <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'sync-and-connection', 'وضعیت اتصال به سرور' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                        </h2>
                        <p class="ss-card__desc">آخرین وضعیت همگام‌سازی افزونه با پنل پیامک هوشمند و آدرس فراخوانیِ کنترل از راه دور.</p>
                    </div>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0">
                        <?php wp_nonce_field( 'nabz_sync_now' ); ?>
                        <input type="hidden" name="action" value="nabz_sync_now">
                        <button type="submit" class="button">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'controls-play' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            همگام‌سازی مجدد
                        </button>
                    </form>
                </div>
                <div class="ss-card__body">
                    <div class="ss-kv">
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">وضعیت ارتباط</span>
                            <span class="ss-kv__val">
                                <?php if ( $connected ) : ?>
                                    <span class="ss-badge ss-badge--success"><span class="ss-dot"></span> متصل</span>
                                <?php else : ?>
                                    <span class="ss-badge ss-badge--danger"><span class="ss-dot"></span> قطع</span>
                                <?php endif; ?>
                            </span>
                        </div>
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">آخرین همگام‌سازی موفق</span>
                            <span class="ss-kv__val"><?php echo esc_html( $last_sync_h ); ?></span>
                        </div>
                        <?php if ( ! $connected && $sync_error !== '' ) : ?>
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">آخرین خطا</span>
                            <span class="ss-kv__val"><span class="ss-code"><?php echo esc_html( $sync_error ); ?></span></span>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->
        <?php
    }

    /** Manual "sync now": re-announce to the backend on demand. */
    public function sync_now(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( -1 );
        }
        check_admin_referer( 'nabz_sync_now' );

        // Bypass the per-minute heartbeat throttle for an explicit user action.
        Options::set( 'last_heartbeat_attempt', 0 );
        $this->client->announce();

        wp_safe_redirect( add_query_arg( [ 'page' => 'nabz', 'synced' => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }
}
