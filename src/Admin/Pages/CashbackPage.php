<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use Nabz\Admin\PremiumPreview;
use Nabz\Admin\Views\CashbackWidgetPreview;
use Nabz\Container;
use Nabz\Product\Features;
use Nabz\Settings\Options;
use Nabz\Support\Dates;
use Nabz\Support\Icons;

/** Lite cashback settings and automatic wallet notifications. */
final class CashbackPage {
    private Container $container;

    public function __construct( Container $container ) {
        $this->container = $container;
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $percent = (float) $this->setting( 'cashback_percent', [], 5 );
        $days    = max( 0, (int) $this->setting( 'cashback_expiry_days', [], 30 ) );
        $enabled = (bool) $this->setting( 'cashback_enabled', [], false );
        $auto    = (bool) $this->setting( 'cashback_auto_apply', [], false );
        $tab     = isset( $_GET['tab'] ) ? sanitize_key( (string) wp_unslash( $_GET['tab'] ) ) : 'rules'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $tab, [ 'rules', 'widgets', 'sms' ], true ) ) {
            $tab = 'rules';
        }
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <div class="nabz-wrap nbz-cashback-admin" data-nbz-cashback-admin data-active-tab="<?php echo esc_attr( $tab ); ?>">
                <div class="ss-header">
                    <div>
                        <h1 class="ss-header__title">
                            <?php echo wp_kses( Icons::get( 'percent' ), Icons::allowed_html() ); ?>
                            کش‌بک و کیف پول مشتری
                        </h1>
                        <?php if ( $enabled ) : ?><p class="ss-header__subtitle">بخشی از خرید را به‌صورت اعتبار برگردانید تا مشتری برای سفارش بعدی دوباره به فروشگاه شما برگردد.</p><?php endif; ?>
                    </div>
                </div>

                <?php if ( ! $enabled ) : ?>
                    <div class="ss-stat ss-stat--activation">
                        <div>
                            <p class="ss-stat__label">وضعیت کش‌بک</p>
                            <div class="ss-stat__value">غیرفعال</div>
                        </div>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <?php wp_nonce_field( 'nabz_save_cashback' ); ?>
                            <input type="hidden" name="action" value="nabz_save_cashback">
                            <input type="hidden" name="activate_cashback" value="1">
                            <button type="submit" class="button button-primary">فعال‌سازی کش‌بک</button>
                        </form>
                    </div>
                <?php else : ?>
                <?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                    <div class="notice notice-success is-dismissible"><p>تنظیمات کش‌بک با موفقیت ذخیره شد.</p></div>
                <?php endif; ?>
                <?php if ( isset( $_GET['dependency_required'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                    <div class="notice notice-warning is-dismissible"><p>ابتدا قابلیت کش‌بک را فعال کنید.</p></div>
                <?php endif; ?>

                <div class="ss-stats nbz-cashback-admin__stats">
                    <div class="ss-stat ss-stat--success">
                        <p class="ss-stat__label">وضعیت کش‌بک</p>
                        <div class="ss-stat__value">فعال</div>
                    </div>
                    <div class="ss-stat">
                        <p class="ss-stat__label">نرخ بازگشت اعتبار</p>
                        <div class="ss-stat__value"><span data-nbz-cashback-stat-percent><?php echo esc_html( $this->format_percent( $percent ) ); ?></span>٪</div>
                    </div>
                    <div class="ss-stat<?php echo $days > 0 ? ' ss-stat--warning' : ''; ?>">
                        <p class="ss-stat__label">مهلت استفاده</p>
                        <div class="ss-stat__value" data-nbz-cashback-stat-expiry><?php echo $days > 0 ? esc_html( number_format_i18n( $days ) . ' روز' ) : 'بدون انقضا'; ?></div>
                    </div>
                    <div class="ss-stat">
                        <p class="ss-stat__label">استفاده از موجودی</p>
                        <div class="ss-stat__value"><?php echo esc_html( $auto ? 'خودکار' : 'با انتخاب مشتری' ); ?></div>
                    </div>
                </div>

                <div class="ss-card">
                    <div class="ss-card__body ss-tabs-wrap">
                        <div class="ss-tabs" role="tablist" aria-label="بخش‌های تنظیمات کش‌بک">
                            <?php $this->tab_button( 'rules', 'percent', 'قواعد کش‌بک', $tab ); ?>
                            <?php $this->tab_button( 'widgets', 'layout', 'ویجت‌های فروشگاه', $tab ); ?>
                            <?php $this->tab_button( 'sms', 'smartphone', 'پیامک‌های کش‌بک', $tab, true ); ?>
                        </div>

                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-nbz-cashback-settings-form>
                            <?php wp_nonce_field( 'nabz_save_cashback' ); ?>
                            <input type="hidden" name="action" value="nabz_save_cashback">

                            <div class="ss-tab-panel<?php echo $tab === 'rules' ? ' is-active' : ''; ?>" data-tab-panel="rules" role="tabpanel" aria-label="قواعد کش‌بک">
                                <?php $this->render_rules( $enabled, $percent, $days, $auto ); ?>
                            </div>

                            <div class="ss-tab-panel<?php echo $tab === 'widgets' ? ' is-active' : ''; ?>" data-tab-panel="widgets" role="tabpanel" aria-label="ویجت‌های فروشگاه">
                                <?php $this->render_widgets( $enabled ); ?>
                            </div>
                        </form>

                        <div class="ss-tab-panel<?php echo $tab === 'sms' ? ' is-active' : ''; ?>" data-tab-panel="sms" role="tabpanel" aria-label="پیامک‌های کش‌بک">
                            <?php $this->render_sms( $enabled ); ?>
                        </div>
                    </div>
                </div>
                <?php ( new CashbackWidgetPreview() )->render(); ?>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    private function render_rules( bool $enabled, float $percent, int $days, bool $auto ): void {
        ?>
        <div class="nbz-cashback-admin__columns">
            <div>
                <div class="ss-card nbz-cashback-admin__inner-card">
                    <div class="ss-card__header"><div>
                        <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'gift' ), Icons::allowed_html() ); ?> قانون کسب اعتبار</h2>
                        <p class="ss-card__desc">اعتبار فقط پس از تکمیل و پرداخت سفارش ثبت می‌شود و برای خرید بعدی قابل استفاده است.</p>
                    </div></div>
                    <div class="ss-card__body">
                        <?php $this->switch_field( 'cashback_enabled', $enabled, 'فعال‌سازی کش‌بک', 'هسته، کیف پول و تمام نمایش‌های کش‌بک فروشگاه را روشن می‌کند.' ); ?>

                        <fieldset class="nbz-cashback-admin__dependent<?php echo $enabled ? '' : ' is-disabled is-locked'; ?>" data-nbz-cashback-dependent<?php disabled( ! $enabled ); ?> aria-disabled="<?php echo $enabled ? 'false' : 'true'; ?>">
                            <legend class="screen-reader-text">تنظیمات وابسته به کش‌بک</legend>
                            <?php $this->dependency_lock( $enabled ); ?>
                            <div class="nbz-cashback-admin__dependent-content"<?php echo $enabled ? '' : ' inert'; ?>>
                            <input type="hidden" name="cashback_dependencies_enabled" value="1">
                            <div class="ss-grid-2">
                                <label class="ss-field" for="nbz-cashback-percent">
                                    <span class="ss-field__label">درصد کش‌بک هر خرید</span>
                                    <span class="nbz-cashback-admin__input-suffix">
                                        <input id="nbz-cashback-percent" name="cashback_percent" type="number" min="0.01" max="100" step="0.01" value="<?php echo esc_attr( (string) $percent ); ?>" inputmode="decimal" data-nbz-cashback-percent<?php disabled( ! $enabled ); ?>>
                                        <span>٪</span>
                                    </span>
                                    <span class="ss-field__hint">بین ۰٫۰۱ تا ۱۰۰ درصد. مبلغ بر پایهٔ اقلام واجد شرایط محاسبه می‌شود.</span>
                                </label>
                                <label class="ss-field" for="nbz-cashback-expiry">
                                    <span class="ss-field__label">تاریخ انقضای هر اعتبار</span>
                                    <span class="nbz-cashback-admin__input-suffix">
                                        <input id="nbz-cashback-expiry" name="cashback_expiry_days" type="number" min="0" max="3650" step="1" value="<?php echo esc_attr( (string) $days ); ?>" inputmode="numeric" data-nbz-cashback-days<?php disabled( ! $enabled ); ?>>
                                        <span>روز</span>
                                    </span>
                                    <span class="ss-field__hint">عدد ۰ یعنی اعتبار هرگز منقضی نشود؛ در غیر این صورت تاریخ دقیق هنگام ثبت اعتبار ثابت می‌شود.</span>
                                </label>
                            </div>

                            <?php $this->switch_field( 'cashback_auto_apply', $auto, 'اعمال خودکار موجودی', 'در صورت وجود موجودی، آن را به‌صورت پیش‌فرض در سبد فعال می‌کند؛ مشتری همیشه می‌تواند اعتبار را حذف کند.', ! $enabled ); ?>
                            </div>
                        </fieldset>
                    </div>
                    <div class="ss-card__footer">
                        <button type="submit" class="button button-primary" name="return_tab" value="rules"><?php echo wp_kses( Icons::get( 'save' ), Icons::allowed_html() ); ?> ذخیره قواعد</button>
                    </div>
                </div>
            </div>

            <aside class="nbz-cashback-admin__calculator" aria-label="نمونه محاسبه کش‌بک">
                <span class="nbz-cashback-admin__eyebrow">نمونه محاسبه</span>
                <strong>خرید ۱٬۲۵۰٬۰۰۰ تومانی</strong>
                <div class="nbz-cashback-admin__calc-value" data-nbz-cashback-calculation>۶۲٬۵۰۰ تومان</div>
                <p>بعد از تکمیل سفارش به کیف پول مشتری اضافه می‌شود؛ این مبلغ تخفیف همین سفارش نیست.</p>
                <div class="nbz-cashback-admin__timeline" aria-hidden="true"><i></i><i></i><i></i></div>
                <ol>
                    <li>پرداخت موفق سفارش</li>
                    <li>افزوده‌شدن اعتبار</li>
                    <li>استفاده در سفارش بعدی</li>
                </ol>
            </aside>
        </div>
        <?php
    }

    private function render_widgets( bool $enabled ): void {
        $product = (bool) $this->setting( 'cashback_product_widget', [ 'cashback_product_badge_enabled' ], true );
        $loop    = (bool) $this->setting( 'cashback_loop_badge', [ 'cashback_product_badge_enabled' ], true );
        $cart    = (bool) $this->setting( 'cashback_cart_widget', [ 'cashback_cart_widget_enabled' ], true );
        $checkout = (bool) $this->setting( 'cashback_checkout_widget', [ 'cashback_cart_widget_enabled' ], true );
        $account = (bool) $this->setting( 'cashback_account_widget', [ 'cashback_account_enabled' ], true );
        $modal   = (bool) $this->setting( 'cashback_modal_enabled', [], true );
        $once    = (bool) $this->setting( 'cashback_modal_once_per_session', [], true );
        $delay   = max( 0, min( 120, (int) $this->setting( 'cashback_modal_delay_seconds', [], 3 ) ) );
        ?>
        <fieldset class="nbz-cashback-admin__dependent<?php echo $enabled ? '' : ' is-disabled is-locked'; ?>" data-nbz-cashback-dependent<?php disabled( ! $enabled ); ?> aria-disabled="<?php echo $enabled ? 'false' : 'true'; ?>">
            <legend class="screen-reader-text">تنظیمات وابسته به کش‌بک</legend>
            <?php $this->dependency_lock( $enabled ); ?>
            <div class="nbz-cashback-admin__dependent-content"<?php echo $enabled ? '' : ' inert'; ?>>
            <div class="nbz-cashback-admin__widget-grid">
                <?php $this->switch_card( 'cashback_product_widget', $product, 'صفحه محصول', 'نمایش نرخ و مبلغ تقریبی کش‌بک کنار اطلاعات محصول.', 'tag', ! $enabled ); ?>
                <?php $this->switch_card( 'cashback_loop_badge', $loop, 'مدال فهرست محصولات', 'نمایش نشان جمع‌وجور کش‌بک روی کارت محصول در فروشگاه.', 'gift', ! $enabled ); ?>
                <?php $this->switch_card( 'cashback_cart_widget', $cart, 'کارت کیف پول در سبد', 'موجودی، اعتبار اعمال‌شده و برآورد خرید تازه را نشان می‌دهد.', 'cart', ! $enabled ); ?>
                <?php $this->switch_card( 'cashback_checkout_widget', $checkout, 'خلاصه در پرداخت', 'کش‌بک احتمالی و وضعیت استفاده از کیف پول را قبل از ثبت سفارش روشن می‌کند.', 'check-circle', ! $enabled ); ?>
                <?php $this->switch_card( 'cashback_account_widget', $account, 'کیف پول حساب کاربری', 'موجودی، نزدیک‌ترین انقضا و تاریخچه گردش اعتبار را اضافه می‌کند.', 'users', ! $enabled ); ?>
                <?php $this->switch_card( 'cashback_modal_enabled', $modal, 'مدال معرفی کش‌بک', 'یک پیام قابل‌بستن و دسترس‌پذیر برای معرفی مزیت کش‌بک.', 'layout', ! $enabled ); ?>
            </div>
            </div>
        </fieldset>

        <fieldset class="nbz-cashback-admin__dependent<?php echo $enabled ? '' : ' is-disabled is-locked'; ?>" data-nbz-cashback-dependent<?php disabled( ! $enabled ); ?> aria-disabled="<?php echo $enabled ? 'false' : 'true'; ?>">
            <legend class="screen-reader-text">متن و رفتار ویجت‌های کش‌بک</legend>
            <?php $this->dependency_lock( $enabled ); ?>
            <div class="nbz-cashback-admin__dependent-content"<?php echo $enabled ? '' : ' inert'; ?>>
            <div class="ss-card nbz-cashback-admin__inner-card">
            <div class="ss-card__header"><div>
                <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'edit' ), Icons::allowed_html() ); ?> متن و رفتار ویجت‌ها</h2>
                <p class="ss-card__desc">متن‌ها فقط متن ساده‌اند. متغیرهای مجاز: <code>{percent}</code>، <code>{days}</code>، <code>{amount}</code> و <code>{balance}</code>.</p>
            </div></div>
            <div class="ss-card__body">
                <div class="ss-grid-2">
                    <?php $this->text_field( 'cashback_product_text', 'متن پیشنهاد صفحه محصول', (string) $this->setting( 'cashback_product_text', [ 'cashback_badge_text' ], 'با این خرید {percent}٪ کش‌بک بگیرید' ), false, 'مثال: با خرید این محصول {amount} کش‌بک بگیرید.', ! $enabled ); ?>
                    <?php $this->text_field( 'cashback_cart_text', 'متن کارت سبد خرید', (string) $this->setting( 'cashback_cart_text', [], 'از این خرید {amount} کش‌بک می‌گیرید.' ), false, 'شفاف بگویید اعتبار پس از تکمیل سفارش و برای خرید بعدی است.', ! $enabled ); ?>
                    <?php $this->text_field( 'cashback_account_title', 'عنوان کیف پول', (string) $this->setting( 'cashback_account_title', [], 'اعتبار کش‌بک من' ), false, '', ! $enabled ); ?>
                    <?php $this->text_field( 'cashback_modal_title', 'عنوان مدال', (string) $this->setting( 'cashback_modal_title', [], 'از هر خرید کش‌بک بگیرید' ), false, '', ! $enabled ); ?>
                </div>
                <?php $this->text_field( 'cashback_modal_text', 'متن مدال', (string) $this->setting( 'cashback_modal_text', [], 'با تکمیل این خرید، {percent}٪ به کیف پول شما برمی‌گردد و برای سفارش بعدی قابل استفاده است.' ), true, '', ! $enabled ); ?>
                <div class="ss-grid-2">
                    <?php $this->text_field( 'cashback_modal_button_text', 'متن دکمه مدال', (string) $this->setting( 'cashback_modal_button_text', [], 'مشاهده سبد خرید' ), false, '', ! $enabled ); ?>
                    <label class="ss-field" for="nbz-cashback-modal-delay">
                        <span class="ss-field__label">تأخیر نمایش مدال</span>
                        <span class="nbz-cashback-admin__input-suffix"><input id="nbz-cashback-modal-delay" name="cashback_modal_delay_seconds" type="number" min="0" max="120" value="<?php echo esc_attr( (string) $delay ); ?>"<?php disabled( ! $enabled ); ?>><span>ثانیه</span></span>
                        <span class="ss-field__hint">بین ۰ تا ۱۲۰ ثانیه.</span>
                    </label>
                </div>
                <?php $this->switch_field( 'cashback_modal_once_per_session', $once, 'فقط یک‌بار در هر نشست', 'پس از اولین نمایش، تا بسته‌شدن مرورگر دوباره مزاحم مشتری نمی‌شود.', ! $enabled ); ?>
            </div>
                <div class="ss-card__footer"><button type="submit" class="button button-primary" name="return_tab" value="widgets"><?php echo wp_kses( Icons::get( 'save' ), Icons::allowed_html() ); ?> ذخیره ویجت‌ها</button></div>
            </div>
            </div>
        </fieldset>
        <?php
    }

    private function render_sms( bool $cashback_enabled ): void {
        if ( ! \Nabz\Auth\BusinessAccount::is_authenticated() && ! \Nabz\Sms\GatewaySettings::ready() ) {
            \Nabz\Admin\AccountGate::render( true );
            return;
        }
        $feature = Features::CASHBACK_SMS;
        $enabled_messages = (array) Options::get( 'enabled_messages', [] );
        $events  = [
            'cashback_earned' => [ 'اعتبار اضافه شد', '۵٪ معادل ۶۲٬۵۰۰ تومان به کیف پولت اضافه شد؛ تا ۳۰ روز فرصت داری ازش استفاده کنی.' ],
            'cashback_redeemed' => [ 'اعتبار استفاده شد', '۲۴۰٬۰۰۰ تومان از کیف پول کش‌بک روی سفارشت استفاده شد. موجودی جدید: ۳۵٬۰۰۰ تومان.' ],
            'cashback_expiring' => [ 'یادآوری انقضا', '۸۵٬۰۰۰ تومان از اعتبارت تا ۳ روز دیگر منقضی می‌شود؛ برای خرید بعدی از آن استفاده کن.' ],
        ];
        ?>
        <div class="nbz-cashback-admin__free-note">
            <div><?php echo wp_kses( Icons::get( 'gift' ), Icons::allowed_html() ); ?></div>
            <p><strong>اطلاع‌رسانی تغییرات کیف پول کش‌بک</strong><br>در لایت می‌توانید به مشتری بگویید چه مبلغی به کیف پولش اضافه شده، چه مقدار خرج کرده یا چه اعتباری رو به انقضا است.</p>
        </div>

        <?php PremiumPreview::open_section( $feature ); ?>
        <fieldset class="nbz-cashback-admin__dependent<?php echo $cashback_enabled ? '' : ' is-disabled is-locked'; ?>" data-nbz-cashback-dependent<?php disabled( ! $cashback_enabled ); ?> aria-disabled="<?php echo $cashback_enabled ? 'false' : 'true'; ?>">
            <legend class="screen-reader-text">تنظیمات وابسته به کش‌بک</legend>
            <?php $this->dependency_lock( $cashback_enabled ); ?>
            <div class="nbz-cashback-admin__dependent-content"<?php echo $cashback_enabled ? '' : ' inert'; ?>>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="nbz-cashback-admin__sms-form">
            <?php wp_nonce_field( 'nabz_save_cashback_sms' ); ?>
            <input type="hidden" name="action" value="nabz_save_cashback_sms">
            <div class="nbz-cashback-admin__sms-grid">
                <?php foreach ( $events as $key => $event ) : ?>
                    <article class="nbz-cashback-admin__sms-card">
                        <header><div><span>پیامک خودکار</span><h3><?php echo esc_html( $event[0] ); ?></h3></div><label class="ss-switch"><input type="checkbox" name="cashback_sms[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( ! empty( $enabled_messages[ $key ] ) ); ?><?php disabled( ! $cashback_enabled ); ?>><span class="ss-switch__label" data-nbz-cashback-switch-label><?php echo ! empty( $enabled_messages[ $key ] ) ? 'فعال' : 'غیرفعال'; ?></span></label></header>
                        <?php JourneysPage::render_event_source( $key ); ?>
                        <div class="nbz-cashback-admin__phone"><span>نبض فروشگاه</span><p><?php echo esc_html( $event[1] ); ?></p><time>همین حالا</time></div>
                    </article>
                <?php endforeach; ?>
            </div>
            <div class="nbz-cashback-admin__sms-footer"><p>پیامک‌های کش‌بک در لایت فعال‌اند؛ برای ارسال، حساب نبض را وصل و اعتبار ارسال را شارژ کنید.</p><button type="submit" class="button button-primary"<?php disabled( ! $cashback_enabled ); ?>><?php echo wp_kses( Icons::get( 'save' ), Icons::allowed_html() ); ?> ذخیره پیامک‌ها</button></div>
            </form>
            </div>
        </fieldset>
        <?php PremiumPreview::close_section( $feature ); ?>
        <?php
    }

    public function save(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'دسترسی کافی ندارید.', 'خطای دسترسی', [ 'response' => 403 ] );
        }
        check_admin_referer( 'nabz_save_cashback' );

        if ( $this->posted_boolean( 'activate_cashback' ) ) {
            Options::set( 'cashback_enabled', true );
            $this->redirect_saved( 'rules' );
        }

        $cashback_enabled = $this->posted_boolean( 'cashback_enabled' );
        // The hidden marker is emitted by the current admin form. A disabled
        // fieldset does not submit that marker (or any child control), though,
        // so a no-JS master-toggle POST contains only `cashback_enabled`.
        // Treat that shape as a dependency-preserving update. Keep accepting
        // older integrations that omit the marker but do submit dependent
        // fields, while an explicit false marker always locks them.
        $dependent_post_keys = [
            'cashback_percent',
            'cashback_expiry_days',
            'cashback_modal_delay_seconds',
            'cashback_auto_apply',
            'cashback_product_widget',
            'cashback_loop_badge',
            'cashback_cart_widget',
            'cashback_checkout_widget',
            'cashback_account_widget',
            'cashback_modal_enabled',
            'cashback_modal_once_per_session',
            'cashback_product_text',
            'cashback_cart_text',
            'cashback_account_title',
            'cashback_modal_title',
            'cashback_modal_text',
            'cashback_modal_button_text',
        ];
        $has_dependent_post = false;
        foreach ( $dependent_post_keys as $dependent_post_key ) {
            if ( array_key_exists( $dependent_post_key, $_POST ) ) {
                $has_dependent_post = true;
                break;
            }
        }
        $dependencies_enabled = $cashback_enabled
            && ( array_key_exists( 'cashback_dependencies_enabled', $_POST )
                ? $this->posted_boolean( 'cashback_dependencies_enabled' )
                : $has_dependent_post );
        $numeric_normalization_enabled = $cashback_enabled
            && ( ! array_key_exists( 'cashback_dependencies_enabled', $_POST ) || $this->posted_boolean( 'cashback_dependencies_enabled' ) );

        // Read these values without casting/clamping first. When the master is
        // off, saving the page must not rewrite a previously stored setting
        // (including a legacy zero/out-of-range value); the runtime accessors
        // remain responsible for fail-safe clamping when the feature is used.
        $stored_percent = $this->setting( 'cashback_percent', [], 5 );
        $stored_days    = $this->setting( 'cashback_expiry_days', [], 30 );
        $stored_delay   = $this->setting( 'cashback_modal_delay_seconds', [], 3 );
        $stored = [
            'cashback_auto_apply'             => (bool) $this->setting( 'cashback_auto_apply', [], false ),
            'cashback_product_widget'         => (bool) $this->setting( 'cashback_product_widget', [ 'cashback_product_badge_enabled' ], true ),
            'cashback_loop_badge'             => (bool) $this->setting( 'cashback_loop_badge', [ 'cashback_product_badge_enabled' ], true ),
            'cashback_cart_widget'            => (bool) $this->setting( 'cashback_cart_widget', [ 'cashback_cart_widget_enabled' ], true ),
            'cashback_checkout_widget'        => (bool) $this->setting( 'cashback_checkout_widget', [ 'cashback_cart_widget_enabled' ], true ),
            'cashback_account_widget'         => (bool) $this->setting( 'cashback_account_widget', [ 'cashback_account_enabled' ], true ),
            'cashback_modal_enabled'          => (bool) $this->setting( 'cashback_modal_enabled', [], true ),
            'cashback_modal_once_per_session' => (bool) $this->setting( 'cashback_modal_once_per_session', [], true ),
        ];

        $percent = $dependencies_enabled && isset( $_POST['cashback_percent'] )
            ? $this->decimal( sanitize_text_field( wp_unslash( (string) $_POST['cashback_percent'] ) ) )
            : $stored_percent;
        // Once the master switch is on, normalize legacy numeric values even
        // for a partial/no-JS POST that carries no dependent controls. An
        // explicit false dependency marker remains a hard lock, so that path
        // preserves the previous numeric value just like a disabled master.
        if ( $numeric_normalization_enabled ) {
            $percent = max( 0.01, min( 100.0, (float) $percent ) );
        }
        $days    = $dependencies_enabled && isset( $_POST['cashback_expiry_days'] )
            ? (int) $this->latin_digits( sanitize_text_field( wp_unslash( (string) $_POST['cashback_expiry_days'] ) ) )
            : $stored_days;
        if ( $numeric_normalization_enabled ) {
            $days = max( 0, min( 3650, (int) $days ) );
        }
        $delay   = $dependencies_enabled && isset( $_POST['cashback_modal_delay_seconds'] )
            ? (int) $this->latin_digits( sanitize_text_field( wp_unslash( (string) $_POST['cashback_modal_delay_seconds'] ) ) )
            : $stored_delay;
        if ( $numeric_normalization_enabled ) {
            $delay = max( 0, min( 120, (int) $delay ) );
        }

        $stored_product_text = (string) $this->setting( 'cashback_product_text', [ 'cashback_badge_text' ], 'با این خرید {percent}٪ کش‌بک بگیرید' );
        $stored_cart_text    = (string) $this->setting( 'cashback_cart_text', [], 'بعد از تکمیل سفارش، {amount} برای خرید بعدی می‌گیرید.' );
        $stored_account_title = (string) $this->setting( 'cashback_account_title', [], 'اعتبار کش‌بک من' );
        $stored_modal_title   = (string) $this->setting( 'cashback_modal_title', [], 'از هر خرید کش‌بک بگیرید' );
        $stored_modal_text    = (string) $this->setting( 'cashback_modal_text', [], 'با تکمیل این خرید، {percent}٪ به کیف پول شما برمی‌گردد.' );
        $stored_modal_button  = (string) $this->setting( 'cashback_modal_button_text', [], 'مشاهده سبد خرید' );
        $product_text = $this->fallback_text(
            $dependencies_enabled && isset( $_POST['cashback_product_text'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['cashback_product_text'] ) ) : $stored_product_text,
            $stored_product_text
        );
        $cart_text = $this->fallback_text(
            $dependencies_enabled && isset( $_POST['cashback_cart_text'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['cashback_cart_text'] ) ) : $stored_cart_text,
            $stored_cart_text
        );
        $account_title = $this->fallback_text(
            $dependencies_enabled && isset( $_POST['cashback_account_title'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['cashback_account_title'] ) ) : $stored_account_title,
            $stored_account_title
        );
        $modal_title = $this->fallback_text(
            $dependencies_enabled && isset( $_POST['cashback_modal_title'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['cashback_modal_title'] ) ) : $stored_modal_title,
            $stored_modal_title
        );
        $modal_text = $this->fallback_text(
            $dependencies_enabled && isset( $_POST['cashback_modal_text'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['cashback_modal_text'] ) ) : $stored_modal_text,
            $stored_modal_text
        );
        $modal_button = $this->fallback_text(
            $dependencies_enabled && isset( $_POST['cashback_modal_button_text'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['cashback_modal_button_text'] ) ) : $stored_modal_button,
            $stored_modal_button
        );

        $update = [
            'cashback_enabled'                  => $cashback_enabled,
            'cashback_percent'                  => $percent,
            'cashback_expiry_days'              => $days,
            'cashback_auto_apply'               => $dependencies_enabled ? $this->posted_boolean( 'cashback_auto_apply' ) : $stored['cashback_auto_apply'],
            'cashback_product_widget'           => $dependencies_enabled ? $this->posted_boolean( 'cashback_product_widget' ) : $stored['cashback_product_widget'],
            'cashback_loop_badge'               => $dependencies_enabled ? $this->posted_boolean( 'cashback_loop_badge' ) : $stored['cashback_loop_badge'],
            'cashback_cart_widget'              => $dependencies_enabled ? $this->posted_boolean( 'cashback_cart_widget' ) : $stored['cashback_cart_widget'],
            'cashback_checkout_widget'          => $dependencies_enabled ? $this->posted_boolean( 'cashback_checkout_widget' ) : $stored['cashback_checkout_widget'],
            'cashback_account_widget'           => $dependencies_enabled ? $this->posted_boolean( 'cashback_account_widget' ) : $stored['cashback_account_widget'],
            'cashback_modal_enabled'            => $dependencies_enabled ? $this->posted_boolean( 'cashback_modal_enabled' ) : $stored['cashback_modal_enabled'],
            'cashback_modal_once_per_session'   => $dependencies_enabled ? $this->posted_boolean( 'cashback_modal_once_per_session' ) : $stored['cashback_modal_once_per_session'],
            'cashback_modal_delay_seconds'      => $delay,
            'cashback_product_text'             => $product_text,
            'cashback_cart_text'                => $cart_text,
            'cashback_account_title'            => $account_title,
            'cashback_modal_title'              => $modal_title,
            'cashback_modal_text'               => $modal_text,
            'cashback_modal_button_text'        => $modal_button,
            // Keep the first public beta option names readable for upgrades.
            'cashback_product_badge_enabled'    => $dependencies_enabled ? ( $this->posted_boolean( 'cashback_product_widget' ) || $this->posted_boolean( 'cashback_loop_badge' ) ) : ( $stored['cashback_product_widget'] || $stored['cashback_loop_badge'] ),
            'cashback_cart_widget_enabled'      => $dependencies_enabled ? $this->posted_boolean( 'cashback_cart_widget' ) : $stored['cashback_cart_widget'],
            'cashback_account_enabled'          => $dependencies_enabled ? $this->posted_boolean( 'cashback_account_widget' ) : $stored['cashback_account_widget'],
            'cashback_badge_text'               => $product_text,
        ];
        Options::update( $update );

        $tab = isset( $_POST['return_tab'] ) ? sanitize_key( wp_unslash( (string) $_POST['return_tab'] ) ) : 'rules';
        if ( ! in_array( $tab, [ 'rules', 'widgets' ], true ) ) {
            $tab = 'rules';
        }
        $this->redirect_saved( $tab );
    }

    private function redirect_saved( string $tab ): void {
        wp_safe_redirect( add_query_arg( [ 'page' => 'nabz-cashback', 'tab' => $tab, 'updated' => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }

    /** Wallet message toggles shared by both editions. */
    public function save_sms(): void {
        PremiumPreview::deny_post( Features::CASHBACK_SMS, 'nabz-cashback' );
        check_admin_referer( 'nabz_save_cashback_sms' );
        if ( ! (bool) $this->setting( 'cashback_enabled', [], false ) ) {
            wp_safe_redirect( add_query_arg( [ 'page' => 'nabz-cashback', 'tab' => 'sms', 'dependency_required' => 1 ], admin_url( 'admin.php' ) ) );
            exit;
        }
        $posted = isset( $_POST['cashback_sms'] ) && is_array( $_POST['cashback_sms'] )
            ? (array) map_deep( wp_unslash( $_POST['cashback_sms'] ), 'sanitize_text_field' )
            : [];
        $enabled = (array) Options::get( 'enabled_messages', [] );
        foreach ( [ 'cashback_earned', 'cashback_redeemed', 'cashback_expiring' ] as $type ) {
            $enabled[ $type ] = ! empty( $posted[ $type ] );
        }
        Options::update( [ 'enabled_messages' => $enabled ] );
        wp_safe_redirect( add_query_arg( [ 'page' => 'nabz-cashback', 'tab' => 'sms', 'updated' => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }

    private function tab_button( string $key, string $icon, string $label, string $active, bool $pro = false ): void {
        ?>
        <button type="button" class="ss-tab<?php echo $key === $active ? ' is-active' : ''; ?>" data-tab-target="<?php echo esc_attr( $key ); ?>" role="tab" aria-selected="<?php echo $key === $active ? 'true' : 'false'; ?>">
            <?php echo wp_kses( Icons::get( $icon ), Icons::allowed_html() ); ?>
            <?php echo esc_html( $label ); ?><?php if ( $pro ) : ?><span class="nbz-cashback-admin__pro">PRO</span><?php endif; ?>
        </button>
        <?php
    }

    private function dependency_lock( bool $enabled ): void {
        ?>
        <div class="ss-card__lock" data-nbz-cashback-dependency-note aria-hidden="<?php echo $enabled ? 'true' : 'false'; ?>"<?php echo $enabled ? ' hidden' : ''; ?>>
            <?php echo wp_kses( Icons::get( 'lock' ), Icons::allowed_html() ); ?>
            <span>ابتدا قابلیت کش‌بک را فعال کنید.</span>
        </div>
        <?php
    }

    private function switch_field( string $name, bool $checked, string $title, string $description, bool $disabled = false ): void {
        ?>
        <div class="nbz-cashback-admin__switch-row">
            <div>
                <strong><?php echo esc_html( $title ); ?></strong>
                <p><?php echo esc_html( $description ); ?></p>
            </div>
            <label class="ss-switch"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" aria-label="<?php echo esc_attr( $title ); ?>" <?php checked( $checked ); ?><?php disabled( $disabled ); ?>><span class="ss-switch__label" data-nbz-cashback-switch-label><?php echo $checked ? 'فعال' : 'غیرفعال'; ?></span></label>
        </div>
        <?php
    }

    private function switch_card( string $name, bool $checked, string $title, string $description, string $icon, bool $disabled = false ): void {
        ?>
        <article class="nbz-cashback-admin__widget-card<?php echo $disabled ? ' is-disabled' : ''; ?>" aria-disabled="<?php echo $disabled ? 'true' : 'false'; ?>">
            <div class="nbz-cashback-admin__widget-icon"><?php echo wp_kses( Icons::get( $icon ), Icons::allowed_html() ); ?></div>
            <div>
                <h3><?php echo esc_html( $title ); ?></h3>
                <p><?php echo esc_html( $description ); ?></p>
            </div>
            <div class="nbz-cashback-admin__widget-actions">
                <label class="ss-switch"><input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" aria-label="<?php echo esc_attr( $title ); ?>" <?php checked( $checked ); ?><?php disabled( $disabled ); ?>><span class="ss-switch__label" data-nbz-cashback-switch-label><?php echo $checked ? 'فعال' : 'غیرفعال'; ?></span></label>
                <button type="button" class="ss-pick__preview ss-pick__preview--inline" data-nbz-cashback-open-preview="<?php echo esc_attr( $name ); ?>" data-preview-title="<?php echo esc_attr( $title ); ?>" aria-label="<?php echo esc_attr( 'پیش‌نمایش ' . $title ); ?>" title="پیش‌نمایش" aria-haspopup="dialog" aria-controls="nbz-cashback-widget-preview">
                    <?php echo wp_kses( Icons::get( 'eye', 'ss-icon-eye' ), Icons::allowed_html() ); ?>
                </button>
            </div>
        </article>
        <?php
    }

    private function text_field( string $name, string $label, string $value, bool $textarea, string $hint, bool $disabled = false ): void {
        $preview = [
            'cashback_product_text'      => 'product',
            'cashback_cart_text'         => 'cart',
            'cashback_account_title'     => 'account-title',
            'cashback_modal_title'       => 'modal-title',
            'cashback_modal_text'        => 'modal-text',
            'cashback_modal_button_text' => 'modal-button',
        ];
        ?>
        <label class="ss-field" for="nbz-<?php echo esc_attr( str_replace( '_', '-', $name ) ); ?>">
            <span class="ss-field__label"><?php echo esc_html( $label ); ?></span>
            <?php if ( $textarea ) : ?>
                <textarea id="nbz-<?php echo esc_attr( str_replace( '_', '-', $name ) ); ?>" name="<?php echo esc_attr( $name ); ?>" rows="3"<?php echo isset( $preview[ $name ] ) ? ' data-nbz-cashback-copy="' . esc_attr( $preview[ $name ] ) . '"' : ''; ?><?php disabled( $disabled ); ?>><?php echo esc_textarea( $value ); ?></textarea>
            <?php else : ?>
                <input id="nbz-<?php echo esc_attr( str_replace( '_', '-', $name ) ); ?>" name="<?php echo esc_attr( $name ); ?>" type="text" value="<?php echo esc_attr( $value ); ?>"<?php echo isset( $preview[ $name ] ) ? ' data-nbz-cashback-copy="' . esc_attr( $preview[ $name ] ) . '"' : ''; ?><?php disabled( $disabled ); ?>>
            <?php endif; ?>
            <?php if ( $hint !== '' ) : ?><span class="ss-field__hint"><?php echo esc_html( $hint ); ?></span><?php endif; ?>
        </label>
        <?php
    }

    /** Read an explicitly stored setting before aliases/defaults. */
    private function setting( string $key, array $aliases, $default ) {
        $stored = get_option( 'nabz_settings', [] );
        if ( is_array( $stored ) ) {
            if ( array_key_exists( $key, $stored ) ) {
                return $this->normalize_setting_value( $stored[ $key ], $default );
            }
            foreach ( $aliases as $alias ) {
                if ( array_key_exists( $alias, $stored ) ) {
                    return $this->normalize_setting_value( $stored[ $alias ], $default );
                }
            }
        }
        return Options::get( $key, $default );
    }

    /** Keep legacy checkbox values aligned with the runtime accessor. */
    private function normalize_setting_value( $value, $default ) {
        if ( ! is_bool( $default ) ) {
            return $value;
        }
        return Options::normalize_boolean( $value, $default );
    }

    /** Parse checkbox POST values without treating arbitrary text as true. */
    private function posted_boolean( string $key ): bool {
        if ( ! array_key_exists( $key, $_POST ) ) {
            return false;
        }
        $value = wp_unslash( $_POST[ $key ] );
        if ( is_array( $value ) || is_object( $value ) ) {
            return false;
        }
        $value = strtolower( trim( sanitize_text_field( (string) $value ) ) );
        return in_array( $value, [ '1', 'true', 'yes', 'on' ], true );
    }

    private function fallback_text( string $value, string $default ): string {
        return $value !== '' ? $value : $default;
    }

    private function decimal( string $value ): float {
        $value = str_replace( [ '٫', '،', ',' ], '.', $this->latin_digits( $value ) );
        if ( function_exists( 'wc_format_decimal' ) ) {
            return (float) wc_format_decimal( $value );
        }
        return (float) preg_replace( '/[^0-9.\-]/', '', $value );
    }

    private function format_percent( float $percent ): string {
        $value = rtrim( rtrim( number_format( $percent, 2, '.', '' ), '0' ), '.' );
        return Dates::fa_digits( str_replace( '.', '٫', $value ) );
    }

    private function latin_digits( string $value ): string {
        return strtr( $value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ] );
    }
}
