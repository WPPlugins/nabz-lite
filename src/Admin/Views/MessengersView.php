<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;


/** Shared presentation only; actions and paid data providers stay in the add-on. */
class MessengersView {
    private static function status_label( string $status ): array {
        $map = [
            'active'       => [ 'فعال', 'ss-badge--success' ],
            'needs_reauth' => [ 'نیاز به اتصال دوباره', 'ss-badge--warning' ],
            'disabled'     => [ 'غیرفعال', 'ss-badge--dark' ],
            'pending'      => [ 'در انتظار', 'ss-badge--dark' ],
            'revoked'      => [ 'قطع‌شده', 'ss-badge--dark' ],
        ];
        return $map[ $status ] ?? [ $status, 'ss-badge--dark' ];
    }

    public function render( array $data ): void {
        $preview = (bool) ( $data['preview'] ?? false );
        extract( $data, EXTR_SKIP );
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <div class="nabz-wrap" data-nbz-messenger-page>

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'chat' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        پیام‌رسان‌ها
                    </h1>
                    <p class="ss-header__subtitle">
                        حساب واقعی پیام‌رسان را وصل و آزمایش کنید، سپس برای هر نوع پیام
                        مشخص کنید از پیامک یا پیام‌رسان ارسال شود.
                    </p>
                </div>
                <?php if ( $price_toman > 0 ) : ?>
                    <span class="ss-header__badge">
                        هر پیام <?php echo esc_html( number_format_i18n( $price_toman ) ); ?> تومان
                    </span>
                <?php endif; ?>
            </div>

            <div class="nbz-msgr-ajax-status" data-nbz-msgr-status role="status" aria-live="polite" hidden>
                <p></p>
            </div>

            <?php if ( ! empty( $_GET['nabz_notice'] ) ) : ?>
                <div class="notice notice-success"><p><?php
                    echo esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['nabz_notice'] ) ) ) );
                ?></p></div>
            <?php endif; ?>
            <?php if ( ! empty( $_GET['nabz_error'] ) ) : ?>
                <div class="notice notice-error"><p><?php
                    echo esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['nabz_error'] ) ) ) );
                ?></p></div>
            <?php endif; ?>

            <?php if ( ! $preview && empty( $catalogue['available'] ) ) : ?>
                <div class="notice notice-error">
                    <p>ارتباط با سرویس پیام‌رسان نبض برقرار نشد. افزودن شماره و تغییر مسیر تا بازیابی اتصال غیرفعال است.</p>
                </div>
            <?php elseif ( ! $preview && empty( $catalogue['enabled'] ) ) : ?>
                <div class="notice notice-warning">
                    <p>ارسال از طریق پیام‌رسان‌ها روی حساب شما فعال نیست. برای فعال‌سازی با پشتیبانی نبض تماس بگیرید.</p>
                </div>
            <?php endif; ?>

            <div class="nbz-msgr-summary" aria-label="خلاصهٔ پیام‌رسان‌ها">
                <div><span>شماره‌های متصل</span><strong><?php echo ! empty( $account_state['available'] ) ? esc_html( number_format_i18n( count( $accounts ) ) ) : '—'; ?></strong></div>
                <div><span>ارسال امروز</span><strong><?php echo ! empty( $account_state['available'] ) ? esc_html( number_format_i18n( $sent_today ) ) : '—'; ?></strong></div>
                <div>
                    <span>سهمیهٔ شماره</span>
                    <strong>
                        <?php echo ! empty( $catalogue['available'] ) ? esc_html( number_format_i18n( $used_accounts ) ) : '—'; ?>
                        <?php if ( ! empty( $catalogue['available'] ) && $max_accounts > 0 ) : ?> از <?php echo esc_html( number_format_i18n( $max_accounts ) ); ?><?php endif; ?>
                    </strong>
                </div>
                <div>
                    <span>هزینهٔ هر پیام</span>
                    <strong><?php echo $price_toman > 0 ? esc_html( number_format_i18n( $price_toman ) . ' تومان' ) : '—'; ?></strong>
                </div>
            </div>

            <!-- ── linked lines ────────────────────────────────────────── -->
            <div class="ss-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title">کانال‌های وصل‌شده</h2>
                        <p class="ss-card__desc">
                            پیامک و هر شمارهٔ پیام‌رسان متصل، از همین‌جا مدیریت و به‌عنوان مسیر اصلی انتخاب می‌شوند.
                        </p>
                    </div>
                </div>
                <div class="ss-card__body">
                    <?php if ( $preview ) : ?>
                        <p class="description">وضعیت کانال‌ها و شماره‌های متصل در پیش‌نمایش دریافت نمی‌شود؛ اتصال واقعی پس از فعال‌سازی پریمیوم قابل بررسی است.</p>
                    <?php endif; ?>
                    <?php if ( $preview || $sms_entitled || $accounts ) : ?>
                        <div class="nbz-msgr-account-grid">
                            <?php if ( $preview || $sms_entitled ) : ?>
                                <article class="nbz-msgr-account nbz-msgr-account--sms">
                                    <div class="nbz-msgr-account__head">
                                        <span class="nbz-msgr-mark-shell nbz-msgr-mark-shell--sms" aria-hidden="true">SMS</span>
                                        <div class="nbz-msgr-account__identity">
                                            <div><strong>پیامک (SMS)</strong></div>
                                            <span class="nbz-msgr-account__phone">کانال تراکنشی و کمپین‌های فروشگاه</span>
                                        </div>
                                        <span class="nbz-msgr-account__status ss-badge <?php echo esc_attr( $sms_available && $sms_enabled ? 'ss-badge--success' : 'ss-badge--dark' ); ?>">
                                            <?php echo esc_html( $sms_available ? ( $sms_enabled ? 'اصلی · فعال' : 'غیرفعال' ) : 'وضعیت نامشخص' ); ?>
                                        </span>
                                    </div>
                                    <div class="nbz-msgr-account__usage">
                                        <div><span>وضعیت ارسال</span><b><?php echo esc_html( $sms_available ? ( $sms_enabled ? 'آمادهٔ ارسال' : 'ارسال متوقف است' ) : 'در انتظار دریافت وضعیت' ); ?></b></div>
                                        <div class="nbz-msgr-account__track nbz-msgr-account__track--empty" aria-hidden="true"><i style="width:0%"></i></div>
                                    </div>
                                    <?php if ( ! $sms_enabled || ! empty( $accounts ) ) : ?>
                                    <div class="nbz-msgr-account__actions">
                                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                            <?php wp_nonce_field( 'nabz_messenger_transport' ); ?>
                                            <input type="hidden" name="action" value="nabz_messenger_save_transport">
                                            <input type="hidden" name="default_messenger_channel" value="<?php echo esc_attr( $default_messenger ); ?>">
                                            <input type="hidden" name="sms_channel_enabled" value="<?php echo $sms_enabled ? '0' : '1'; ?>">
                                            <button type="submit" class="button" <?php disabled( ! $backend_available || ( $sms_enabled && ! $sms_can_disable ) ); ?>>
                                                <?php echo esc_html( $sms_enabled ? 'غیرفعال‌کردن پیامک' : 'فعال‌کردن و اصلی‌کردن' ); ?>
                                            </button>
                                        </form>
                                    </div>
                                    <?php endif; ?>
                                </article>
                            <?php endif; ?>
                            <?php foreach ( $accounts as $account ) :
                                $raw_status = (string) ( $account['status'] ?? '' );
                                [ $status_text, $status_class ] = self::status_label( $raw_status );
                                $who       = (string) ( $account['display_name'] ?? '' );
                                $platform  = (string) ( $account['platform'] ?? '' );
                                $sent      = (int) ( $account['sent_today'] ?? 0 );
                                $daily_cap = (int) ( $account['per_day'] ?? 0 );
                                $progress  = $daily_cap > 0 ? min( 100, (int) round( $sent * 100 / $daily_cap ) ) : 0;
                                ?>
                                <article class="nbz-msgr-account">
                                    <div class="nbz-msgr-account__head">
                                        <?php echo \Nabz\Support\MessengerBrands::mark( $platform, 30 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                        <div class="nbz-msgr-account__identity">
                                            <div>
                                                <strong><?php echo esc_html( (string) ( $account['platform_label'] ?? $platform ) ); ?></strong>
                                            </div>
                                            <span class="nbz-msgr-account__phone" dir="ltr"><?php echo ! empty( $account['is_bot'] ) ? 'ربات (Bot API)' : esc_html( (string) ( $account['phone'] ?? '' ) ); ?></span>
                                            <?php if ( $who !== '' ) : ?><small><?php echo esc_html( $who ); ?></small><?php endif; ?>
                                        </div>
                                        <span class="nbz-msgr-account__status ss-badge <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $status_text ); ?></span>
                                    </div>
                                    <div class="nbz-msgr-account__usage">
                                        <div><span>ارسال امروز</span><b><?php echo esc_html( number_format_i18n( $sent ) ); ?> از <?php echo esc_html( number_format_i18n( $daily_cap ) ); ?></b></div>
                                        <div class="nbz-msgr-account__track" role="progressbar" aria-label="ارسال امروز"
                                             aria-valuemin="0" aria-valuemax="<?php echo esc_attr( (string) $daily_cap ); ?>"
                                             aria-valuenow="<?php echo esc_attr( (string) $sent ); ?>">
                                            <i style="width:<?php echo esc_attr( (string) $progress ); ?>%"></i>
                                        </div>
                                    </div>
                                    <div class="nbz-msgr-account__actions">
                                        <?php if ( $raw_status === 'active' && empty( $sms_enabled ) && empty( $account['is_default'] ) ) : ?>
                                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                                <?php wp_nonce_field( 'nabz_messenger_default' ); ?>
                                                <input type="hidden" name="action" value="nabz_messenger_default">
                                                <input type="hidden" name="account_id" value="<?php echo esc_attr( (string) ( $account['id'] ?? 0 ) ); ?>">
                                                <button type="submit" class="button button-primary">اصلی‌کردن</button>
                                            </form>
                                        <?php elseif ( ! empty( $account['is_default'] ) ) : ?>
                                            <span class="ss-badge ss-badge--info">اصلی</span>
                                        <?php endif; ?>
                                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                            <?php wp_nonce_field( 'nabz_messenger_test' ); ?>
                                            <input type="hidden" name="action" value="nabz_messenger_test">
                                            <input type="hidden" name="account_id" value="<?php echo esc_attr( (string) ( $account['id'] ?? 0 ) ); ?>">
                                            <button type="submit" class="button">آزمایش اتصال</button>
                                        </form>
                                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
                                              data-nbz-confirm="اتصال این شماره قطع شود؟" data-nbz-confirm-title="قطع اتصال شماره" data-nbz-confirm-button="قطع اتصال" data-nbz-confirm-danger="true">
                                            <?php wp_nonce_field( 'nabz_messenger_unlink' ); ?>
                                            <input type="hidden" name="action" value="nabz_messenger_unlink">
                                            <input type="hidden" name="account_id" value="<?php echo esc_attr( (string) ( $account['id'] ?? 0 ) ); ?>">
                                            <button type="submit" class="button nbz-msgr-account__unlink">قطع اتصال</button>
                                        </form>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <?php if ( ! empty( $account_state['available'] ) && ! $accounts && ! $sms_entitled ) : ?>
                        <div class="nbz-msgr-empty">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'chat' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            <div><b>هنوز شماره‌ای وصل نکرده‌اید</b><span>از بخش پایین، اولین خط پیام‌رسان را اضافه کنید.</span></div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ── the add-a-number wizard ─────────────────────────────── -->
            <div class="ss-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title">افزودن شماره</h2>
                        <p class="ss-card__desc">
                            پیام‌رسان و روش اتصال را انتخاب کنید. برای حساب‌های Bot API فقط توکن ربات لازم است؛ برای حساب شخصی، کد تأیید به شماره‌تان می‌آید.
                            شماره‌ای که اینجا وصل می‌کنید برای کل حساب نبض ثبت می‌شود و در همهٔ پلتفرم‌های همین حساب قابل استفاده است؛ کلید آن هرگز در وردپرس ذخیره نمی‌شود.
                            <?php
                            $nabz_max  = (int) ( $catalogue['max_accounts'] ?? 0 );
                            $nabz_used = (int) ( $catalogue['used_accounts'] ?? 0 );
                            if ( $nabz_max > 0 ) :
                                ?>
                                <br>
                                <b>
                                    <?php echo esc_html( number_format_i18n( $nabz_used ) ); ?>
                                    از
                                    <?php echo esc_html( number_format_i18n( $nabz_max ) ); ?>
                                    شمارهٔ مجاز استفاده شده است.
                                </b>
                            <?php endif; ?>
                        </p>
                    </div>
                </div>
                <div class="ss-card__body">
                <?php
                $nabz_full = ( (int) ( $catalogue['max_accounts'] ?? 0 ) > 0 )
                    && ( (int) ( $catalogue['used_accounts'] ?? 0 ) >= (int) $catalogue['max_accounts'] );
                ?>
                <?php if ( $nabz_full && empty( $pending['link_id'] ) ) : ?>
                    <div class="notice notice-warning inline"><p>
                        به سقف تعداد شماره‌های حساب رسیده‌اید. برای افزودن شمارهٔ تازه،
                        یکی از شماره‌های بالا را قطع کنید.
                    </p></div>
                <?php elseif ( empty( $pending['link_id'] ) ) : ?>
                    <form class="nbz-msgr-ajax-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'nabz_messenger_link_start' ); ?>
                        <input type="hidden" name="action" value="nabz_messenger_link_start">
                        <input type="hidden" name="method" id="nabz_messenger_method" value="">
                        <div class="nbz-msgr-wizard-lead">
                            <span>مرحلهٔ ۱ از ۲</span>
                            <p>پیام‌رسان را انتخاب کنید؛ راهنمای اتصال و سپس فیلد شماره نمایش داده می‌شود.</p>
                        </div>
                        <?php if ( $platforms_are_fallback ) : ?>
                            <p class="nbz-msgr-catalogue-note">فهرست پیام‌رسان‌ها موقتاً از سرور دریافت نشد؛ گزینه‌ها برای نمایش راهنما هستند و بعد از برقراری ارتباط قابل اتصال می‌شوند.</p>
                        <?php endif; ?>
                        <div class="nbz-msgr-grid" role="radiogroup" aria-label="انتخاب پیام‌رسان">
                        <?php foreach ( $platforms as $i => $platform ) :
                            $code  = (string) ( $platform['code'] ?? '' );
                            $brand = \Nabz\Support\MessengerBrands::get( $code );
                            ?>
                            <label class="nbz-msgr-tile" title="<?php echo esc_attr( $brand['tip'] ); ?>"
                                   aria-describedby="nbz-msgr-tip-<?php echo esc_attr( $code ); ?>">
                                <input type="radio" name="platform" value="<?php echo esc_attr( $code ); ?>"
                                       data-link-method="<?php echo esc_attr( (string) ( $platform['link_method'] ?? 'otp' ) ); ?>"
                                       data-supports-bot="<?php echo ! empty( $platform['supports_bot_token'] ) ? '1' : '0'; ?>"
                                       <?php checked( 0, (int) $i ); ?> required>
                                <?php
                                // Marks are static shapes owned by the plugin, not
                                // anything the backend supplies.
                                echo \Nabz\Support\MessengerBrands::mark( $code ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                                ?>
                                <span class="nbz-msgr-tile__name">
                                    <?php echo esc_html( (string) ( $platform['label'] ?? $code ) ); ?>
                                </span>
                                <span class="nbz-msgr-tile__meta">
                                    <?php if ( $preview ) : ?>
                                        سقف ارسال: —
                                    <?php else : ?>
                                    روزانه تا <?php echo esc_html( number_format_i18n( (int) ( $platform['per_day'] ?? 0 ) ) ); ?> پیام
                                    <?php endif; ?>
                                </span>
                                <span class="nbz-msgr-tile__action">راهنمای اتصال</span>
                                <span class="nbz-msgr-tile__tooltip" id="nbz-msgr-tip-<?php echo esc_attr( $code ); ?>" role="tooltip">
                                    <?php echo esc_html( $brand['tip'] ); ?>
                                </span>
                            </label>
                        <?php endforeach; ?>
                        </div>

                        <?php foreach ( $platforms as $platform ) :
                            $code  = (string) ( $platform['code'] ?? '' );
                            $brand = \Nabz\Support\MessengerBrands::get( $code );
                            ?>
                            <div class="nbz-msgr-info" data-nbz-msgr-info="<?php echo esc_attr( $code ); ?>"<?php echo $preview ? '' : ' hidden'; ?>>
                                <div class="nbz-msgr-info__head">
                                    <?php echo \Nabz\Support\MessengerBrands::mark( $code, 26 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                    <b><?php echo esc_html( (string) ( $platform['label'] ?? $code ) ); ?></b>
                                </div>
                                <?php if ( ! empty( $brand['summary'] ) ) : ?>
                                    <p class="nbz-msgr-info__lead"><?php echo esc_html( $brand['summary'] ); ?></p>
                                <?php endif; ?>
                                <p class="nbz-msgr-info__row">
                                    <b>چطور وصل می‌شود؟</b> <?php echo esc_html( $brand['how'] ); ?>
                                </p>
                                <p class="nbz-msgr-info__row">
                                    <b>مشتری چه چیزی لازم دارد؟</b>
                                    مشتری باید همین شماره را روی
                                    <?php echo esc_html( (string) ( $platform['label'] ?? $code ) ); ?>
                                    داشته باشد. اگر نداشته باشد پیام نمی‌رسد و هزینه‌اش کامل به کیف پول برمی‌گردد.
                                </p>
                                <p class="nbz-msgr-info__row">
                                    <b>سقف ارسال:</b>
                                    <?php if ( $preview ) : ?>
                                        در پیش‌نمایش در دسترس نیست؛ محدودیت واقعی از حساب متصل دریافت می‌شود.
                                    <?php else : ?>
                                    <?php echo esc_html( number_format_i18n( (int) ( $platform['per_minute'] ?? 0 ) ) ); ?>
                                    پیام در دقیقه و
                                    <?php echo esc_html( number_format_i18n( (int) ( $platform['per_day'] ?? 0 ) ) ); ?>
                                    پیام در روز، برای همین یک شماره.
                                    <?php endif; ?>
                                </p>
                                <?php if ( ! empty( $brand['proven'] ) ) : ?>
                                    <p class="nbz-msgr-note nbz-msgr-note--ok"><?php echo esc_html( $brand['proven'] ); ?></p>
                                <?php endif; ?>
                                <?php if ( ! empty( $brand['caution'] ) ) : ?>
                                    <p class="nbz-msgr-note nbz-msgr-note--warn"><?php echo esc_html( $brand['caution'] ); ?></p>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>

                        <table class="form-table">
                            <tr class="nbz-msgr-link-mode-row"<?php echo $preview ? '' : ' hidden'; ?>>
                                <th><label for="nabz_link_mode">روش اتصال</label></th>
                                <td>
                                    <select id="nabz_link_mode" name="link_mode">
                                        <option value="otp">شماره و کد تأیید</option>
                                        <option value="bot">توکن ربات (Bot API)</option>
                                    </select>
                                    <p class="description">روش پیشنهادی یونیوم برای بله و تلگرام، توکن ربات است؛ روش شماره برای حساب شخصی همچنان در دسترس است.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="nabz_phone">شمارهٔ موبایل</label></th>
                                <td>
                                    <input id="nabz_phone" name="phone" type="tel" inputmode="numeric"
                                           autocomplete="tel" dir="ltr"
                                           maxlength="13" placeholder="09xxxxxxxxx">
                                    <p class="description">همان شماره‌ای که حساب شما روی آن پیام‌رسان با آن ساخته شده است.</p>
                                </td>
                            </tr>
                            <tr class="nbz-msgr-bot-row"<?php echo $preview ? '' : ' hidden'; ?>>
                                <th><label for="nabz_bot_token">توکن ربات</label></th>
                                <td>
                                    <input id="nabz_bot_token" name="bot_token" type="password" autocomplete="off"
                                           maxlength="512" placeholder="توکن BotFather را وارد کنید">
                                    <p class="description">توکن فقط از طریق اتصال امن به یونیوم ارسال می‌شود و در وردپرس ذخیره نمی‌شود.</p>
                                </td>
                            </tr>
                        </table>
                        <p><button type="submit" class="button button-primary"
                                   <?php disabled( ! $backend_available || empty( $catalogue['enabled'] ) || empty( $catalogue['platforms'] ) ); ?>>
                            اتصال پیام‌رسان
                        </button></p>
                    </form>
                <?php endif; ?>
                <?php if ( $preview || ! empty( $pending['link_id'] ) ) : ?>
                    <form class="nbz-msgr-verify-form nbz-msgr-ajax-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'nabz_messenger_link_verify' ); ?>
                        <input type="hidden" name="action" value="nabz_messenger_link_verify">
                        <?php
                        $nabz_hint      = (string) ( $pending['prompt_hint'] ?? '' );
                        $nabz_label     = (string) ( $pending['prompt_label'] ?? '' );
                        $nabz_pair      = (string) ( $pending['pair_code'] ?? '' );
                        $nabz_qr        = (string) ( $pending['qr_link'] ?? '' );
                        $nabz_mode      = (string) ( $pending['mode'] ?? 'otp' );
                        // A pure pair-code or QR challenge is answered inside the
                        // messenger app; there is nothing to type back here.
                        $nabz_wants_otp = $nabz_mode === 'otp' || ( $nabz_pair === '' && $nabz_qr === '' );
                        ?>
                        <div class="nbz-msgr-step__head">
                            <?php if ( $preview ) : ?>
                                <b>تأیید اتصال</b>
                            <?php else : ?>
                            <?php echo \Nabz\Support\MessengerBrands::mark( (string) ( $pending['platform'] ?? '' ), 30 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            <div>
                                <b><?php echo esc_html( \Nabz\Support\MessengerBrands::label( (string) ( $pending['platform'] ?? '' ) ) ); ?></b>
                                <span dir="ltr"><?php echo esc_html( (string) ( $pending['phone'] ?? '' ) ); ?></span>
                            </div>
                            <?php endif; ?>
                            <span class="ss-badge ss-badge--info">مرحلهٔ ۲ از ۲</span>
                        </div>
                        <p>
                            <?php if ( $nabz_hint !== '' ) : ?>
                                <?php echo esc_html( $nabz_hint ); ?>
                            <?php else : ?>
                                کدی که به شمارهٔ
                                <strong><?php echo esc_html( (string) $pending['phone'] ); ?></strong>
                                فرستاده شد را وارد کنید.
                            <?php endif; ?>
                        </p>
                        <?php if ( $nabz_pair !== '' ) : ?>
                        <div class="nbz-msgr-pair">
                            <span>این کد را در گوشی خودتان وارد کنید</span>
                            <strong class="nbz-msgr-pair__code"><?php echo esc_html( $nabz_pair ); ?></strong>
                            <span class="nbz-msgr-pair__where">واتساپ ← Linked Devices ← Link with phone number</span>
                        </div>
                        <?php endif; ?>
                        <?php if ( $nabz_qr !== '' ) : ?>
                        <p>
                            <a href="<?php echo esc_url( $nabz_qr ); ?>" target="_blank" rel="noopener">
                                باز کردن لینک تأیید
                            </a>
                        </p>
                        <?php endif; ?>
                        <table class="form-table">
                            <?php if ( $nabz_wants_otp ) : ?>
                            <?php $nabz_is_pw = $nabz_mode === 'password'; ?>
                            <tr>
                                <th><label for="nabz_otp"><?php echo esc_html( $nabz_label !== '' ? $nabz_label : 'کد تأیید' ); ?></label></th>
                                <td>
                                    <?php if ( $nabz_is_pw ) : ?>
                                    <input id="nabz_otp" name="otp" type="password"
                                           autocomplete="current-password" required>
                                    <?php else : ?>
                                    <input id="nabz_otp" name="otp" type="text" inputmode="numeric"
                                           maxlength="16" autocomplete="one-time-code" required>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endif; ?>
                            <?php if ( ! empty( $pending['needs_2fa'] ) && $nabz_mode !== 'password' ) : ?>
                            <tr>
                                <th><label for="nabz_password">رمز دو مرحله‌ای</label></th>
                                <td>
                                    <input id="nabz_password" name="password" type="password" autocomplete="off">
                                    <p class="description"><?php echo $preview ? 'فرم رمز دو مرحله‌ای، در صورت نیاز هنگام اتصال واقعی نمایش داده می‌شود.' : 'این حساب رمز دو مرحله‌ای دارد.'; ?></p>
                                </td>
                            </tr>
                            <?php endif; ?>
                        </table>
                        <p><button type="submit" class="button button-primary" <?php disabled( ! $backend_available ); ?>>تأیید و اتصال</button></p>
                    </form>
                    <form class="nbz-msgr-cancel-form nbz-msgr-ajax-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'nabz_messenger_link_cancel' ); ?>
                        <input type="hidden" name="action" value="nabz_messenger_link_cancel">
                        <button type="submit" class="button">انصراف</button>
                    </form>
                <?php endif; ?>
                </div>
            </div>

            </div>
        </div>
        <?php
    }
}
