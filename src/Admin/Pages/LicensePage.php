<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;


use Nabz\Api\Client;
use Nabz\Auth\BusinessAccount;
use Nabz\Container;
use Nabz\Product\Features;
use Nabz\Product\PremiumEntitlement;
use Nabz\Settings\Options;
use Nabz\Support\LogFormatter;

class LicensePage {
    private const OTP_SMS_COST_IRR      = 3000;
    private const STANDARD_SMS_COST_IRR = 4000;

    private Client $client;
    private Container $container;

    public function __construct( Container $c ) {
        $this->container = $c;
        $this->client = $c->get( Client::class );
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $settings = Options::all();
        $breaker  = get_option( 'nabz_breaker', [] );
        $premium_installed = Features::edition() === 'premium';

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
        $connection_status_label = Options::connection_status_label();
        $account     = BusinessAccount::state();
        $account_authenticated = ! empty( $account['authenticated'] );
        $last_sync   = (int) ( $settings['last_sync'] ?? 0 );
        $sync_error  = (string) ( ( $settings['last_sync_error'] ?? '' ) ?: ( $settings['account_last_error'] ?? '' ) );
        $sync_error  = $sync_error !== '' ? LogFormatter::error( $sync_error ) : '';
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
                        <img class="ss-header__logo" src="<?php echo esc_url( NABZ_URL . 'assets/img/logo-mark.svg' ); ?>" alt="" width="36" height="36">
                        نبض — اتصال و اعتبار
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'activate-license', 'اتصال و اعتبار' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h1>
                    <p class="ss-header__subtitle" data-nbz-page-subtitle><?php echo $account_authenticated ? 'در این صفحه وضعیت اتصال سرویس‌ها و کیف پول را می‌بینید.' : 'برای اتصال به حساب نبض با کد تأیید پیامکی وارد شوید.'; ?></p>
                </div>
            </div>

            <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only notices returned by nonce-protected admin-post handlers. ?>
            <?php if ( ! empty( $_GET['synced'] ) ) : ?>
                <div class="notice notice-<?php echo $connected ? 'success' : 'error'; ?>"><p>
                    <?php echo $connected ? 'همگام‌سازی با سرور با موفقیت انجام شد.' : 'همگام‌سازی ناموفق بود: ' . esc_html( $sync_error ?: 'خطای نامشخص' ); ?>
                </p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['err'] ) ) : ?>
                <div class="notice notice-error"><p><?php echo esc_html( LogFormatter::error( sanitize_text_field( (string) wp_unslash( $_GET['err'] ) ) ) ); ?></p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['msg'] ) ) : ?>
                <div class="notice notice-warning"><p><?php echo esc_html( sanitize_text_field( (string) wp_unslash( $_GET['msg'] ) ) ); ?></p></div>
            <?php endif; ?>

            <?php if ( isset( $_GET['welcome'] ) ) : ?>
                <div class="notice notice-success"><p>سرویس ارسال پیام برای این سایت با موفقیت متصل شد.</p></div>
            <?php endif; ?>

            <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>

            <?php $this->render_premium_subscription(); ?>

            <div class="ss-card nbz-account-card nbz-account-status-card" data-nbz-account-card data-authenticated="<?php echo $account_authenticated ? '1' : '0'; ?>">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'info-outline' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            حساب نبض
                            <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'activate-license', 'حساب نبض' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                        </h2>
                        <p class="ss-card__desc" data-nbz-account-description><?php echo $account_authenticated ? 'وضعیت حساب و اتصال همین دامنه را اینجا ببینید.' : 'برای اتصال به حساب نبض با کد تأیید پیامکی وارد شوید.'; ?></p>
                    </div>
                    <span class="ss-badge ss-badge--success" data-nbz-account-badge<?php echo $account_authenticated ? '' : ' hidden'; ?>><span class="ss-dot"></span> واردشده</span>
                </div>
                <div class="ss-card__body">
                    <?php $this->render_account_panel( $account ); ?>
                    <div data-nbz-account-details<?php echo $account_authenticated ? '' : ' hidden'; ?>>
            <?php if ( is_array( $breaker ) && ( $breaker['state'] ?? '' ) === 'open' ) : ?>
                <div class="notice notice-warning"><p>توجه: مدار حفاظتی ارتباط با سرور باز است — تماس‌های خروجی موقتاً متوقف شده‌اند.</p></div>
            <?php endif; ?>

            <div class="ss-stats">
                <div class="ss-stat ss-stat--success">
                    <p class="ss-stat__label">نسخهٔ در حال استفاده:</p>
                    <div class="nbz-edition-stat__body">
                        <div class="ss-stat__value">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'yes-alt' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            <?php echo $premium_installed ? 'پریمیوم' : 'لایت'; ?>
                        </div>
                    </div>
                </div>
                <div class="ss-stat nbz-wallet-stat" id="nabz-message-credit">
                    <div class="nbz-wallet-stat__heading">
                        <p class="ss-stat__label"><?php echo esc_html( $balance_label ); ?></p>
                        <?php if ( $is_v1 ) : ?>
                            <button type="button" class="nbz-wallet-topup" data-nbz-wallet-open aria-haspopup="dialog" aria-controls="nbz-wallet-topup" aria-expanded="false">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'plus' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                شارژ کیف پول
                            </button>
                        <?php endif; ?>
                    </div>
                    <div class="ss-stat__value">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'email' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        <?php if ( $is_v1 ) : ?>
                            <span class="nbz-money">
                                <span class="nbz-money__amount" data-nbz-wallet-balance><?php echo esc_html( number_format_i18n( $display_balance  ) ); ?></span>
                                <span class="nbz-money__unit">تومان</span>
                            </span>
                        <?php else : ?>
                            <?php echo esc_html( number_format_i18n( $display_balance ) . ' ' . esc_html( $balance_unit  ) ); ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="ss-stat <?php echo $connected ? 'ss-stat--success' : 'ss-stat--danger'; ?>" data-nbz-message-connection>
                    <p class="ss-stat__label">سرویس ارسال پیام</p>
                    <div class="ss-stat__value">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( $connected ? 'yes-alt' : 'dismiss' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        <span data-nbz-message-connection-label><?php echo $connected ? 'متصل' : 'قطع'; ?></span>
                    </div>
                </div>
            </div>

                    <div class="ss-kv">
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">شماره موبایل</span>
                            <span class="ss-kv__val nbz-account-phone-value">
                                <span dir="ltr" data-nbz-account-phone><?php echo esc_html( (string) ( $account['phone_display'] ?? '—' ) ); ?></span>
                                <button type="button" class="button-link nbz-account-logout-button" data-nbz-account-logout-open>خروج از حساب</button>
                            </span>
                        </div>
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">وضعیت سرویس ارسال</span>
                            <span class="ss-kv__val" data-nbz-delivery-status><?php echo esc_html( $connection_status_label ); ?></span>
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
                            <span class="ss-kv__val"><span data-nbz-wallet-capacity="<?php echo esc_attr( self::OTP_SMS_COST_IRR ); ?>"><?php echo esc_html( number_format_i18n( $otp_capacity ) ); ?></span> پیامک یک‌بخشی</span>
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
                            <span class="ss-kv__val"><span data-nbz-wallet-capacity="<?php echo esc_attr( self::STANDARD_SMS_COST_IRR ); ?>"><?php echo esc_html( number_format_i18n( $sms_capacity ) ); ?></span> پیامک یک‌بخشی</span>
                        </div>
                        <?php endif; ?>
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">دامنه فعلی</span>
                            <span class="ss-kv__val"><span class="ss-code"><?php echo esc_html( Client::current_domain() ); ?></span></span>
                        </div>
                    </div>
            <?php if ( $is_v1 ) : ?>
            <div class="nbz-modal nbz-wallet-modal" id="nbz-wallet-topup" hidden>
                <div class="nbz-modal__backdrop" data-nbz-wallet-close></div>
                <div class="nbz-modal__box" role="dialog" aria-modal="true" aria-labelledby="nbz-wallet-title" aria-describedby="nbz-wallet-description" tabindex="-1" data-nbz-wallet-dialog>
                    <div class="nbz-modal__head">
                        <h2 class="nbz-modal__title" id="nbz-wallet-title">شارژ کیف پول</h2>
                        <button type="button" class="nbz-modal__close" data-nbz-wallet-close aria-label="بستن"><?php echo wp_kses( \Nabz\Support\Icons::get( 'x-circle' ), \Nabz\Support\Icons::allowed_html() ); ?></button>
                    </div>
                    <form class="nbz-modal__body" data-nbz-wallet-form novalidate>
                        <p id="nbz-wallet-description">مبلغ شارژ را انتخاب کنید. فاکتور همین سایت در نبض باز می‌شود و پس از پرداخت، اعتبار به کیف پول متصل آن اضافه می‌شود.</p>
                        <p class="nbz-wallet-domain" dir="ltr"><?php echo esc_html( Client::current_domain() ); ?></p>
                        <div class="nbz-wallet-presets" role="group" aria-label="مبلغ‌های پیشنهادی">
                            <?php foreach ( [ 100000, 300000, 500000, 1000000 ] as $preset ) : ?>
                            <button type="button" data-nbz-wallet-preset="<?php echo esc_attr( $preset ); ?>" aria-pressed="false"><?php echo esc_html( number_format_i18n( $preset ) ); ?> <span>تومان</span></button>
                            <?php endforeach; ?>
                        </div>
                        <div class="ss-field">
                            <label class="ss-field__label" for="nbz-wallet-amount">مبلغ دلخواه (تومان)</label>
                            <input id="nbz-wallet-amount" class="ss-input" type="text" inputmode="numeric" autocomplete="off" dir="ltr" data-nbz-wallet-amount aria-describedby="nbz-wallet-range">
                            <p class="ss-field__hint" id="nbz-wallet-range" data-nbz-wallet-range>حداقل ۱۰٬۰۰۰ تومان</p>
                        </div>
                        <p class="ss-status" data-nbz-wallet-status role="status" aria-live="polite"></p>
                        <button type="submit" class="button button-primary" data-nbz-wallet-submit>ادامه و مشاهده فاکتور</button>
                    </form>
                </div>
            </div>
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
                                    <span class="nbz-money__amount" data-nbz-wallet-balance><?php echo esc_html( number_format_i18n( $display_balance ) ); ?></span>
                                    <span class="nbz-money__unit">تومان</span>
                                </span>
                            </strong>
                            <div>
                                <p>
                                    <b data-nbz-wallet-balance><?php echo esc_html( number_format_i18n( $display_balance ) ); ?></b>
                                    ÷ <b><?php echo esc_html( number_format_i18n( $display_otp_cost  ) ); ?></b>
                                    = حدود <strong><span data-nbz-wallet-capacity="<?php echo esc_attr( self::OTP_SMS_COST_IRR ); ?>"><?php echo esc_html( number_format_i18n( $otp_capacity ) ); ?></span> پیامک OTP</strong>
                                </p>
                                <p>
                                    <b data-nbz-wallet-balance><?php echo esc_html( number_format_i18n( $display_balance ) ); ?></b>
                                    ÷ <b><?php echo esc_html( number_format_i18n( $display_sms_cost  ) ); ?></b>
                                    = حدود <strong><span data-nbz-wallet-capacity="<?php echo esc_attr( self::STANDARD_SMS_COST_IRR ); ?>"><?php echo esc_html( number_format_i18n( $sms_capacity ) ); ?></span> پیامک عادی</strong>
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

            <div class="ss-card nbz-server-status-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'globe' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            وضعیت اتصال به سرور
                            <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'sync-and-connection', 'وضعیت اتصال به سرور' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                        </h2>
                        <p class="ss-card__desc">آخرین وضعیت همگام‌سازی افزونه با پنل پیامک هوشمند و آدرس فراخوانیِ کنترل از راه دور.</p>
                    </div>
                    <div class="nbz-server-status-actions">
                        <button type="button" class="button" data-nbz-account-refresh>به‌روزرسانی وضعیت</button>
                    </div>
                </div>
                <div class="ss-card__body">
                    <div class="ss-kv">
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">وضعیت ارتباط</span>
                            <span class="ss-kv__val">
                                <?php if ( $connected ) : ?>
                                    <span class="ss-badge ss-badge--success" data-nbz-connection-badge><span class="ss-dot"></span> متصل</span>
                                <?php else : ?>
                                    <span class="ss-badge ss-badge--danger" data-nbz-connection-badge><span class="ss-dot"></span> قطع</span>
                                <?php endif; ?>
                            </span>
                        </div>
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">آخرین همگام‌سازی موفق</span>
                            <span class="ss-kv__val"><?php echo esc_html( $last_sync_h ); ?></span>
                        </div>
                        <?php if ( ! $connected && $sync_error !== '' ) : ?>
                        <div class="ss-kv__row" data-nbz-sync-error-row>
                            <span class="ss-kv__key">آخرین خطا</span>
                            <span class="ss-kv__val"><span class="ss-code" data-nbz-sync-error><?php echo esc_html( $sync_error ); ?></span></span>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div><!-- /[data-nbz-account-details] -->
                </div><!-- /.ss-card__body -->
            </div><!-- /.nbz-account-status-card -->
            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->
        <?php
    }

    /** @param array<string,mixed> $account */
    private function render_account_panel( array $account ): void {
        $authenticated = ! empty( $account['authenticated'] );
        $error_message = (string) ( ( $account['last_error'] ?? '' ) );
        ?>
                <div class="nbz-account-login" data-nbz-account-login<?php echo $authenticated ? ' hidden' : ''; ?>>
                    <p class="ss-field__hint" data-nbz-account-reauth hidden>اتصال ارسال پیام برقرار است. برای شارژ کیف پول، ورود با کد تأیید را تازه کنید.</p>
                    <form data-nbz-account-mobile-form novalidate>
                        <div class="ss-field">
                            <label class="ss-field__label" for="nbz-account-mobile">شماره موبایل</label>
                            <input id="nbz-account-mobile" class="ss-input" type="tel" inputmode="numeric" autocomplete="tel" dir="ltr" maxlength="20" placeholder="09121111111" data-nbz-account-mobile>
                            <p class="ss-field__hint" data-nbz-account-mobile-cooldown hidden></p>
                        </div>
                        <p class="ss-status" data-nbz-account-mobile-status aria-live="polite"></p>
                        <button type="submit" class="button button-primary" data-nbz-account-request>
                            <span data-nbz-account-request-label>ارسال کد تأیید</span>
                            <span class="nbz-inline-spinner" aria-hidden="true"></span>
                        </button>
                    </form>
                    <form class="nbz-account-otp" data-nbz-account-otp hidden novalidate>
                        <div class="nbz-account-otp__heading">
                            <h3>کد تأیید</h3>
                            <div class="nbz-account-otp__mobile">
                                <p class="ss-field__hint" id="nbz-account-code-hint">کد ارسال‌شده به <b dir="ltr" data-nbz-account-otp-mobile></b> را وارد کنید.</p>
                                <button type="button" class="nbz-account-edit-mobile" data-nbz-account-edit-mobile aria-label="ویرایش شماره موبایل" title="ویرایش شماره موبایل"><?php echo wp_kses( \Nabz\Support\Icons::get( 'edit' ), \Nabz\Support\Icons::allowed_html() ); ?></button>
                            </div>
                        </div>
                        <div class="ss-field">
                            <input id="nbz-account-code" class="ss-input nbz-account-code-input" type="text" inputmode="numeric" minlength="6" maxlength="6" autocomplete="one-time-code" aria-label="کد تأیید ۶ رقمی" aria-describedby="nbz-account-code-hint" dir="ltr" data-nbz-account-code data-nbz-otp-input>
                        </div>
                        <div class="nbz-account-otp__resend">
                            <button type="button" class="button-link" data-nbz-account-resend disabled>ارسال مجدد کد<span class="nbz-inline-spinner" aria-hidden="true"></span></button>
                            <span data-nbz-account-resend-countdown aria-live="off"></span>
                        </div>
                        <p class="ss-status" data-nbz-account-otp-status aria-live="polite"></p>
                        <button type="submit" class="button button-primary" data-nbz-account-verify>
                            تأیید و ورود
                            <span class="nbz-inline-spinner" aria-hidden="true"></span>
                        </button>
                    </form>
                </div>
                <div class="nbz-account-summary" data-nbz-account-summary<?php echo $authenticated ? '' : ' hidden'; ?>>
                    <p class="ss-status<?php echo $error_message !== '' ? ' is-error' : ''; ?>" data-nbz-account-summary-status aria-live="polite"><?php echo esc_html( $error_message ); ?></p>
                </div>
                <div class="nbz-modal nbz-account-logout-modal" data-nbz-account-logout-modal hidden>
                    <div class="nbz-modal__backdrop" data-nbz-account-logout-close></div>
                    <div class="nbz-modal__box nbz-account-logout-modal__box" role="dialog" aria-modal="true" aria-labelledby="nbz-account-logout-title" aria-describedby="nbz-account-logout-description" tabindex="-1" data-nbz-account-logout-dialog>
                        <div class="nbz-modal__head">
                            <h2 class="nbz-modal__title" id="nbz-account-logout-title">خروج از حساب</h2>
                            <button type="button" class="nbz-modal__close" data-nbz-account-logout-close aria-label="بستن"><?php echo wp_kses( \Nabz\Support\Icons::get( 'x-circle' ), \Nabz\Support\Icons::allowed_html() ); ?></button>
                        </div>
                        <div class="nbz-modal__body">
                            <p id="nbz-account-logout-description">آیا مطمئن هستید می‌خواهید از حساب خارج شوید؟</p>
                            <p class="ss-status" data-nbz-account-logout-status role="status" aria-live="polite"></p>
                            <div class="nbz-account-logout-modal__actions">
                                <button type="button" class="button" data-nbz-account-logout-cancel>انصراف</button>
                                <button type="button" class="button button-primary" data-nbz-account-logout-confirm>خروج از حساب<span class="nbz-inline-spinner" aria-hidden="true"></span></button>
                            </div>
                        </div>
                    </div>
                </div>
        <?php
    }

    private function render_premium_subscription(): void {
        $state = PremiumEntitlement::state();
        $has_subscription = PremiumEntitlement::active();
        $expires_at = (int) ( $state['expires_at'] ?? 0 );
        ?>
        <section class="ss-card" id="nabz-premium-subscription" aria-labelledby="nabz-premium-subscription-title">
            <header class="ss-card__header">
                <div>
                    <h2 class="ss-card__title" id="nabz-premium-subscription-title">اشتراک پریمیوم</h2>
                    <?php if ( $expires_at > 0 ) : ?>
                        <p class="ss-card__desc">پایان اشتراک <?php echo esc_html( wp_date( get_option( 'date_format' ), $expires_at ) ); ?></p>
                    <?php endif; ?>
                </div>
                <span class="ss-badge <?php echo $has_subscription ? 'ss-badge--success' : 'ss-badge--dark'; ?>"><?php echo esc_html( PremiumEntitlement::label() ); ?></span>
            </header>
            <div class="ss-card__body">
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="nabz_sync_now">
                    <?php wp_nonce_field( 'nabz_sync_now' ); ?>
                    <?php if ( $has_subscription && ! Features::addon_loaded() ) : ?>
                        <a class="button button-primary" href="<?php echo esc_url( add_query_arg( [
                            'platform' => 'woocommerce', 'site_id' => (int) $state['site_id'],
                        ], 'https://nabz.business/account' ) . '#platforms' ); ?>">دریافت افزونهٔ پریمیوم</a>
                    <?php elseif ( ! $has_subscription ) : ?>
                        <a class="button button-primary" href="<?php echo esc_url( Features::upgrade_url() ); ?>">مدیریت اشتراک در حساب نبض</a>
                    <?php endif; ?>
                    <?php if ( Options::account_connected() ) : ?>
                        <button type="submit" class="button button-secondary">بررسی وضعیت اشتراک</button>
                    <?php endif; ?>
                </form>
            </div>
        </section>
        <?php
    }

    /** Manual "sync now": re-announce to the backend on demand. */
    public function sync_now(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( -1 );
        }
        check_admin_referer( 'nabz_sync_now' );

        // Refresh the account wallet and its API connection after OTP login.
        if ( BusinessAccount::is_authenticated() ) {
            ( new BusinessAccount( $this->container ) )->refresh_context();
        } else {
            // Bypass the per-minute heartbeat throttle for an explicit user action.
            Options::set( 'last_heartbeat_attempt', 0 );
            $this->client->announce();
        }

        wp_safe_redirect( add_query_arg( [ 'page' => 'nabz', 'synced' => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }
}
