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
        $has_pending_link = ! empty( $pending['link_id'] );
        $quota_full = $max_accounts > 0 && $used_accounts >= $max_accounts;
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <div class="nabz-wrap" data-nbz-messenger-page>

            <div class="ss-header">
                <div>
                    <?php echo $preview ? '<h2 class="ss-header__title">' : '<h1 class="ss-header__title">'; ?>
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'chat' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        <?php echo $preview ? 'حساب‌های پیام‌رسان' : 'پیام‌رسان‌ها'; ?>
                    <?php echo $preview ? '</h2>' : '</h1>'; ?>
                </div>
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
                    <p>سرویس پیام‌رسان‌ها موقتاً در دسترس نیست.</p>
                </div>
            <?php elseif ( ! $preview && empty( $catalogue['enabled'] ) ) : ?>
                <div class="notice notice-warning">
                    <p>پیام‌رسان‌ها برای حساب شما فعال نیستند. برای فعال‌سازی با پشتیبانی نبض تماس بگیرید.</p>
                </div>
            <?php endif; ?>

            <details class="nbz-msgr-link" data-nbz-msgr-link<?php echo $has_pending_link ? ' open' : ''; ?>>
                <summary class="button button-primary">
                    <?php echo $has_pending_link ? 'تأیید اتصال' : 'افزودن پیام‌رسان'; ?>
                </summary>
                <div class="ss-card nbz-msgr-link__panel">
                    <div class="ss-card__body">
                        <?php if ( $quota_full && ! $has_pending_link ) : ?>
                            <p class="description">ظرفیت حساب پر است. برای افزودن پیام‌رسان، یکی از اتصال‌ها را قطع کنید.</p>
                        <?php elseif ( ! $has_pending_link && ! $platforms ) : ?>
                            <p class="description">در حال حاضر پیام‌رسانی برای اتصال در دسترس نیست.</p>
                        <?php elseif ( ! $has_pending_link ) : ?>
                            <form class="nbz-msgr-ajax-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <?php wp_nonce_field( 'nabz_messenger_link_start' ); ?>
                                <input type="hidden" name="action" value="nabz_messenger_link_start">
                                <input type="hidden" name="method" id="nabz_messenger_method" value="">
                                <div class="nbz-msgr-grid" role="radiogroup" aria-label="انتخاب پیام‌رسان">
                                    <?php foreach ( $platforms as $i => $platform ) :
                                        $code = (string) ( $platform['code'] ?? '' );
                                        ?>
                                        <label class="nbz-msgr-tile">
                                            <input type="radio" name="platform" value="<?php echo esc_attr( $code ); ?>"
                                                   data-link-method="<?php echo esc_attr( (string) ( $platform['link_method'] ?? 'otp' ) ); ?>"
                                                   data-supports-bot="<?php echo ! empty( $platform['supports_bot_token'] ) ? '1' : '0'; ?>"
                                                   <?php checked( 0, (int) $i ); ?> required>
                                            <?php echo \Nabz\Support\MessengerBrands::mark( $code, 24 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                            <span class="nbz-msgr-tile__name"><?php echo esc_html( (string) ( $platform['label'] ?? $code ) ); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>

                                <table class="form-table nbz-msgr-fields">
                                    <tr class="nbz-msgr-link-mode-row"<?php echo $preview ? '' : ' hidden'; ?>>
                                        <th><label for="nabz_link_mode">روش اتصال</label></th>
                                        <td>
                                            <select id="nabz_link_mode" name="link_mode">
                                                <option value="otp">حساب شخصی</option>
                                                <option value="bot">توکن ربات (Bot API)</option>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="nabz_phone">شمارهٔ موبایل</label></th>
                                        <td>
                                            <input id="nabz_phone" name="phone" type="tel" inputmode="numeric" required
                                                   autocomplete="tel" dir="ltr"
                                                   maxlength="13" placeholder="09xxxxxxxxx">
                                            <?php foreach ( $platforms as $i => $platform ) :
                                                $code = (string) ( $platform['code'] ?? '' );
                                                $brand = \Nabz\Support\MessengerBrands::get( $code );
                                                ?>
                                                <p class="description" data-nbz-msgr-info="<?php echo esc_attr( $code ); ?>"<?php echo $i === 0 ? '' : ' hidden'; ?>>
                                                    <?php echo esc_html( $brand['tip'] ); ?>
                                                </p>
                                            <?php endforeach; ?>
                                        </td>
                                    </tr>
                                    <tr class="nbz-msgr-bot-row"<?php echo $preview ? '' : ' hidden'; ?>>
                                        <th><label for="nabz_bot_token">توکن ربات</label></th>
                                        <td>
                                            <input id="nabz_bot_token" name="bot_token" type="password" autocomplete="off"
                                                   maxlength="512">
                                            <p class="description">توکن را از ربات‌ساز همان پیام‌رسان بگیرید.</p>
                                        </td>
                                    </tr>
                                </table>
                                <p><button type="submit" class="button button-primary"
                                           <?php disabled( ! $backend_available || empty( $catalogue['enabled'] ) || empty( $catalogue['platforms'] ) ); ?>>
                                    ادامه
                                </button></p>
                            </form>
                        <?php endif; ?>
                        <?php if ( $preview || $has_pending_link ) : ?>
                            <form class="nbz-msgr-verify-form nbz-msgr-ajax-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <?php wp_nonce_field( 'nabz_messenger_link_verify' ); ?>
                                <input type="hidden" name="action" value="nabz_messenger_link_verify">
                                <?php
                                $nabz_hint      = (string) ( $pending['prompt_hint'] ?? '' );
                                $nabz_label     = (string) ( $pending['prompt_label'] ?? '' );
                                $nabz_pair      = (string) ( $pending['pair_code'] ?? '' );
                                $nabz_qr        = (string) ( $pending['qr_link'] ?? '' );
                                $nabz_mode      = (string) ( $pending['mode'] ?? 'otp' );
                                $nabz_is_pw     = $nabz_mode === 'password';
                                // Pair-code and QR challenges are completed in the messenger.
                                $nabz_wants_otp = $nabz_mode === 'otp' || ( $nabz_pair === '' && $nabz_qr === '' );
                                $nabz_label     = $nabz_label !== '' ? $nabz_label : ( $nabz_is_pw ? 'رمز حساب پیام‌رسان' : 'کد تأیید' );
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
                                </div>
                                <?php if ( $nabz_hint !== '' ) : ?>
                                    <p><?php echo esc_html( $nabz_hint ); ?></p>
                                <?php endif; ?>
                                <?php if ( $nabz_pair !== '' ) : ?>
                                    <div class="nbz-msgr-pair">
                                        <span>این کد را در گوشی خودتان وارد کنید</span>
                                        <strong class="nbz-msgr-pair__code"><?php echo esc_html( $nabz_pair ); ?></strong>
                                        <span class="nbz-msgr-pair__where">واتساپ ← Linked Devices ← Link with phone number</span>
                                    </div>
                                <?php endif; ?>
                                <?php if ( $nabz_qr !== '' ) : ?>
                                    <p><a href="<?php echo esc_url( $nabz_qr ); ?>" target="_blank" rel="noopener">باز کردن لینک تأیید</a></p>
                                <?php endif; ?>
                                <table class="form-table nbz-msgr-fields">
                                    <?php if ( $nabz_wants_otp ) : ?>
                                        <tr>
                                            <th><label for="nabz_otp"><?php echo esc_html( $nabz_label ); ?></label></th>
                                            <td>
                                                <?php if ( $nabz_is_pw ) : ?>
                                                    <input id="nabz_otp" name="otp" type="password" autocomplete="current-password" required>
                                                <?php else : ?>
                                                    <input id="nabz_otp" name="otp" type="text" inputmode="numeric"
                                                           maxlength="16" autocomplete="one-time-code" required>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endif; ?>
                                    <?php if ( ! empty( $pending['needs_2fa'] ) && ! $nabz_is_pw ) : ?>
                                        <tr>
                                            <th><label for="nabz_password">رمز دو مرحله‌ای</label></th>
                                            <td>
                                                <input id="nabz_password" name="password" type="password" autocomplete="off">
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
            </details>

            <?php if ( ! $preview ) : ?>
                <section class="ss-card">
                    <div class="ss-card__header">
                        <h2 class="ss-card__title">کانال‌های ارسال</h2>
                    </div>
                    <div class="ss-card__body">
                        <div class="nbz-msgr-account-grid">
                            <?php SmsChannelView::render( [
                                'sms_available' => $sms_available,
                                'sms_enabled' => $sms_enabled,
                            ] ); ?>
                            <?php foreach ( $accounts as $account ) :
                                $raw_status = (string) ( $account['status'] ?? '' );
                                [ $status_text, $status_class ] = self::status_label( $raw_status );
                                $who       = (string) ( $account['display_name'] ?? '' );
                                $platform  = (string) ( $account['platform'] ?? '' );
                                $sent      = (int) ( $account['sent_today'] ?? 0 );
                                $daily_cap = (int) ( $account['per_day'] ?? 0 );
                                ?>
                                <article class="nbz-msgr-account">
                                    <div class="nbz-msgr-account__head">
                                        <?php echo \Nabz\Support\MessengerBrands::mark( $platform, 30 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                        <div class="nbz-msgr-account__identity">
                                            <div>
                                                <strong><?php echo esc_html( (string) ( $account['platform_label'] ?? $platform ) ); ?></strong>
                                            </div>
                                            <span class="nbz-msgr-account__phone" dir="ltr"><?php echo ! empty( $account['is_bot'] ) ? 'ربات' : esc_html( (string) ( $account['phone'] ?? '' ) ); ?></span>
                                            <?php if ( $who !== '' ) : ?><small><?php echo esc_html( $who ); ?></small><?php endif; ?>
                                        </div>
                                        <div class="nbz-msgr-account__status">
                                            <span class="ss-badge <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $status_text ); ?></span>
                                            <?php if ( ! empty( $account['is_default'] ) ) : ?>
                                                <span class="ss-badge ss-badge--info">اصلی</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    <details class="nbz-msgr-disclosure nbz-msgr-account__details">
                                        <summary>مدیریت اتصال</summary>
                                        <div class="nbz-msgr-account__usage">
                                            <span>ارسال امروز</span>
                                            <b>
                                                <?php echo esc_html( number_format_i18n( $sent ) ); ?>
                                                <?php if ( $daily_cap > 0 ) : ?> از <?php echo esc_html( number_format_i18n( $daily_cap ) ); ?><?php endif; ?>
                                            </b>
                                        </div>
                                        <div class="nbz-msgr-account__actions">
                                            <?php if ( $raw_status === 'active' && empty( $sms_enabled ) && empty( $account['is_default'] ) ) : ?>
                                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                                    <?php wp_nonce_field( 'nabz_messenger_default' ); ?>
                                                    <input type="hidden" name="action" value="nabz_messenger_default">
                                                    <input type="hidden" name="account_id" value="<?php echo esc_attr( (string) ( $account['id'] ?? 0 ) ); ?>">
                                                    <button type="submit" class="button button-primary">اصلی‌کردن</button>
                                                </form>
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
                                    </details>
                                </article>
                            <?php endforeach; ?>
                        </div>
                        <?php if ( ! empty( $account_state['available'] ) && ! $accounts ) : ?>
                            <p class="description nbz-msgr-empty">هنوز پیام‌رسانی متصل نیست.</p>
                        <?php endif; ?>
                    </div>
                </section>
            <?php endif; ?>

            <?php if ( ! $preview ) : ?>
                <details class="nbz-msgr-disclosure nbz-msgr-stats">
                    <summary>آمار و هزینه</summary>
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
                    <?php if ( $platforms && ! $platforms_are_fallback ) : ?>
                        <ul class="nbz-msgr-limits">
                            <?php foreach ( $platforms as $platform ) : ?>
                                <li>
                                    <b><?php echo esc_html( (string) ( $platform['label'] ?? $platform['code'] ?? '' ) ); ?></b>
                                    <?php echo esc_html( number_format_i18n( (int) ( $platform['per_minute'] ?? 0 ) ) ); ?>
                                    پیام در دقیقه،
                                    <?php echo esc_html( number_format_i18n( (int) ( $platform['per_day'] ?? 0 ) ) ); ?>
                                    پیام در روز برای هر حساب
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <p class="description nbz-msgr-limits__note">گیرنده باید در همان پیام‌رسان حساب داشته باشد. اگر حسابی ندارد، هزینه به کیف پول برمی‌گردد.</p>
                    <?php endif; ?>
                </details>
            <?php endif; ?>

            </div>
        </div>
        <?php
    }
}
