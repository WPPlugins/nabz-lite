<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use Nabz\Admin\PremiumPreview;
use Nabz\Api\Client;
use Nabz\Container;
use Nabz\Product\Features;
use Nabz\Settings\Options;
use Nabz\Sms\MessageGroups;
use Nabz\Support\HelpLink;
use Nabz\Support\Icons;

/** Transactional-message settings shipped by the free WordPress.org plugin. */
final class FreeMessagesPage {
    private Container $container;

    public function __construct( Container $container ) {
        $this->container = $container;
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $enabled       = (array) Options::get( 'enabled_messages', [] );
        $enabled_admin = (array) Options::get( 'enabled_admin_messages', [] );
        $free_types    = array_fill_keys( MessageGroups::free_types(), true );
        $groups        = MessageGroups::groups();
        foreach ( $groups as $key => $group ) {
            $groups[ $key ]['types'] = array_values( array_filter(
                $group['types'],
                static function ( string $type ) use ( $free_types ): bool {
                    return isset( $free_types[ $type ] );
                }
            ) );
        }
        $groups = array_filter( $groups, static function ( array $group ): bool {
            return ! empty( $group['types'] );
        } );

        $previews = [];
        if ( (string) Options::get( 'installation_token', '' ) !== '' ) {
            $response = $this->container->get( Client::class )->message_previews();
            if ( ! empty( $response['ok'] ) && is_array( $response['body']['previews'] ?? null ) ) {
                $previews = $response['body']['previews'];
            }
        }
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <div class="nabz-wrap">
                <div class="ss-header">
                    <div>
                        <h1 class="ss-header__title">
                            <?php echo wp_kses( Icons::get( 'format-chat' ), Icons::allowed_html() ); ?>
                            مدیریت پیام‌ها
                            <?php echo wp_kses( HelpLink::get( 'message-types', 'مدیریت پیام‌ها' ), HelpLink::allowed_html() ); ?>
                        </h1>
                        <p class="ss-header__subtitle">پیام‌های تراکنشی سفارش و پرداخت را مدیریت کنید. هزینهٔ ارسال از کیف پول سرویس نبض کسر می‌شود.</p>
                    </div>
                    <span class="ss-header__badge"><?php echo esc_html( number_format_i18n( count( $free_types ) ) ); ?> نوع پیام رایگان</span>
                </div>

                <?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                    <div class="notice notice-success is-dismissible"><p>تغییرات با موفقیت ذخیره شد.</p></div>
                <?php endif; ?>

                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <?php wp_nonce_field( 'nabz_save_messages' ); ?>
                    <input type="hidden" name="action" value="nabz_save_messages">

                    <?php $this->render_recipients_card(); ?>

                    <div class="ss-card">
                        <div class="ss-card__header"><div>
                            <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'email-alt2' ), Icons::allowed_html() ); ?> رویدادهای تراکنشی</h2>
                            <p class="ss-card__desc">برای هر رویداد مشخص کنید مشتری و در صورت وجود مدیر فروشگاه پیام دریافت کنند یا نه.</p>
                        </div></div>
                        <div class="ss-card__body ss-tabs-wrap">
                            <div class="ss-tabs" role="tablist">
                                <?php $first = true; foreach ( $groups as $key => $group ) : ?>
                                    <button type="button" class="ss-tab<?php echo $first ? ' is-active' : ''; ?>" data-tab-target="<?php echo esc_attr( $key ); ?>" role="tab" aria-selected="<?php echo $first ? 'true' : 'false'; ?>">
                                        <?php echo wp_kses( Icons::get( (string) $group['icon'] ), Icons::allowed_html() ); ?>
                                        <?php echo esc_html( (string) $group['label'] ); ?>
                                        <span class="ss-tab__count"><?php echo esc_html( number_format_i18n( count( $group['types'] ) ) ); ?></span>
                                    </button>
                                <?php $first = false; endforeach; ?>
                            </div>
                            <?php $first = true; foreach ( $groups as $key => $group ) : ?>
                                <div class="ss-tab-panel<?php echo $first ? ' is-active' : ''; ?>" data-tab-panel="<?php echo esc_attr( $key ); ?>" role="tabpanel">
                                    <div class="ss-msg-grid">
                                        <?php foreach ( $group['types'] as $type ) : ?>
                                            <?php $this->render_event_item( $type, ! empty( $enabled[ $type ] ), ! empty( $enabled_admin[ $type ] ), $previews ); ?>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php $first = false; endforeach; ?>
                        </div>
                        <div class="ss-card__footer"><button type="submit" class="button button-primary"><?php echo wp_kses( Icons::get( 'saved' ), Icons::allowed_html() ); ?> ذخیره تغییرات</button></div>
                    </div>
                </form>

                <?php $this->render_cashback_sms_preview(); ?>
                <?php PremiumPreview::render_section( Features::MESSENGERS ); ?>
                <?php PremiumPreview::render_section( Features::SMART_CAMPAIGNS ); ?>
                <?php $this->render_preview_data( $previews ); ?>
            </div>
        </div>
        <?php
    }

    public function save(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'دسترسی کافی ندارید.', 'خطای دسترسی', [ 'response' => 403 ] );
        }
        check_admin_referer( 'nabz_save_messages' );

        $posted_enabled = isset( $_POST['enabled'] ) && is_array( $_POST['enabled'] )
            ? (array) map_deep( wp_unslash( $_POST['enabled'] ), 'sanitize_text_field' )
            : [];
        $posted_admin = isset( $_POST['enabled_admin'] ) && is_array( $_POST['enabled_admin'] )
            ? (array) map_deep( wp_unslash( $_POST['enabled_admin'] ), 'sanitize_text_field' )
            : [];
        $enabled       = (array) Options::get( 'enabled_messages', [] );
        $enabled_admin = (array) Options::get( 'enabled_admin_messages', [] );
        foreach ( MessageGroups::free_types() as $type ) {
            $enabled[ $type ] = ! empty( $posted_enabled[ $type ] );
            if ( MessageGroups::has_admin( $type ) ) {
                $enabled_admin[ $type ] = ! empty( $posted_admin[ $type ] );
            }
        }

        $recipients = [];
        if ( isset( $_POST['admin_recipients'] ) && is_array( $_POST['admin_recipients'] ) ) {
            $posted_recipients = (array) map_deep( wp_unslash( $_POST['admin_recipients'] ), 'sanitize_text_field' );
            foreach ( $posted_recipients as $row ) {
                if ( ! is_array( $row ) ) {
                    continue;
                }
                $phone = sanitize_text_field( (string) ( $row['phone'] ?? '' ) );
                if ( $phone === '' ) {
                    continue;
                }
                $recipients[] = [
                    'name'  => sanitize_text_field( (string) ( $row['name'] ?? '' ) ),
                    'phone' => $phone,
                ];
            }
        }

        Options::update( [
            'enabled_messages'         => $enabled,
            'enabled_admin_messages'   => $enabled_admin,
            'notify_customers_enabled' => ! empty( $_POST['notify_customers_enabled'] ),
            'notify_admin_enabled'     => ! empty( $_POST['notify_admin_enabled'] ),
            'admin_recipients'         => $recipients,
        ] );
        if ( (string) Options::get( 'installation_token', '' ) !== '' ) {
            Options::set( 'last_heartbeat_attempt', 0 );
            $this->container->get( Client::class )->announce();
        }
        wp_safe_redirect( add_query_arg( [ 'page' => 'nabz-messages', 'updated' => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }

    private function render_recipients_card(): void {
        $notify_customers = (bool) Options::get( 'notify_customers_enabled', true );
        $notify_admin     = (bool) Options::get( 'notify_admin_enabled', false );
        $recipients       = Options::admin_recipients();
        ?>
        <div class="ss-card nbz-acc is-open">
            <div class="ss-card__header nbz-acc__header" role="button" tabindex="0" aria-expanded="true"><div>
                <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'admin-users' ), Icons::allowed_html() ); ?> گیرندگان پیامک</h2>
                <p class="ss-card__desc">ارسال پیام‌های فعال برای مشتریان و مدیران فروشگاه را کنترل کنید.</p>
            </div></div>
            <div class="ss-card__body nbz-acc__body">
                <div class="ss-msg-item"><div class="ss-msg-item__head"><div><h3 class="ss-msg-item__title">ارسال برای مشتریان</h3></div><label class="ss-switch"><input type="checkbox" name="notify_customers_enabled" value="1" <?php checked( $notify_customers ); ?>><span class="ss-switch__label"><?php echo $notify_customers ? 'فعال' : 'غیرفعال'; ?></span></label></div></div>
                <div class="ss-msg-item"><div class="ss-msg-item__head"><div><h3 class="ss-msg-item__title">ارسال برای مدیران</h3><p class="ss-field__hint">اعلان‌های مدیریتی به شماره‌های زیر ارسال می‌شوند.</p></div><label class="ss-switch"><input type="checkbox" name="notify_admin_enabled" value="1" <?php checked( $notify_admin ); ?>><span class="ss-switch__label"><?php echo $notify_admin ? 'فعال' : 'غیرفعال'; ?></span></label></div>
                    <div class="nbz-admins" data-admin-list>
                        <?php foreach ( array_values( $recipients ) as $index => $recipient ) : ?>
                            <div class="nbz-admin-row" data-admin-row><input type="text" name="admin_recipients[<?php echo (int) $index; ?>][name]" value="<?php echo esc_attr( $recipient['name'] ); ?>" placeholder="نام مدیر"><input type="text" dir="ltr" name="admin_recipients[<?php echo (int) $index; ?>][phone]" value="<?php echo esc_attr( $recipient['phone'] ); ?>" placeholder="09xxxxxxxxx"><button type="button" class="button" data-admin-remove>حذف</button></div>
                        <?php endforeach; ?>
                    </div>
                    <template data-admin-tpl><div class="nbz-admin-row" data-admin-row><input type="text" name="admin_recipients[__i__][name]" placeholder="نام مدیر"><input type="text" dir="ltr" name="admin_recipients[__i__][phone]" placeholder="09xxxxxxxxx"><button type="button" class="button" data-admin-remove>حذف</button></div></template>
                    <div class="nbz-admin-add" data-admin-next="<?php echo (int) count( $recipients ); ?>"><input type="text" id="nbz-admin-new-name" placeholder="نام مدیر"><input type="text" dir="ltr" id="nbz-admin-new-phone" placeholder="09xxxxxxxxx"><button type="button" class="button" data-admin-add>افزودن مدیر</button></div>
                </div>
            </div>
        </div>
        <?php
    }

    /** @param array<string,array<string,mixed>> $previews */
    private function render_event_item( string $type, bool $customer_on, bool $admin_on, array $previews ): void {
        $has_admin = MessageGroups::has_admin( $type );
        ?>
        <div class="ss-msg-item ss-msg-item--event">
            <div class="ss-msg-item__head"><div class="ss-msg-item__identity"><h3 class="ss-msg-item__title"><?php echo esc_html( MessageGroups::label( $type ) ); ?></h3>
                <?php if ( isset( $previews[ $type ] ) ) : ?><button type="button" class="nbz-message-preview-button" data-nbz-message-preview="<?php echo esc_attr( $type ); ?>" title="مشاهده نمونه پیام"><?php echo wp_kses( Icons::get( 'eye' ), Icons::allowed_html() ); ?></button><?php endif; ?>
            </div><label class="ss-switch"><input type="checkbox" name="enabled[<?php echo esc_attr( $type ); ?>]" value="1" <?php checked( $customer_on ); ?>><span class="ss-switch__label"><?php echo $customer_on ? 'مشتری: فعال' : 'مشتری: غیرفعال'; ?></span></label></div>
            <?php if ( $has_admin ) : ?><div class="nbz-admin-variant"><label class="ss-switch ss-switch--sm">اعلان مدیر <input type="checkbox" name="enabled_admin[<?php echo esc_attr( $type ); ?>]" value="1" <?php checked( $admin_on ); ?>></label></div><?php endif; ?>
            <?php if ( $type === 'order_shipped' ) : ?><div class="nbz-admin-variant"><label><input type="checkbox" name="order_tracking_auto_send" value="1" <?php checked( (bool) Options::get( 'order_tracking_auto_send', true ) ); ?>> ارسال خودکار پس از ثبت کد رهگیری</label></div><?php endif; ?>
        </div>
        <?php
    }

    /**
     * A static Lite-safe preview of Premium cashback notifications.
     *
     * This screen is rendered only when the Premium add-on is absent. It does
     * not fetch provider templates, register switches or submit any paid data.
     */
    private function render_cashback_sms_preview(): void {
        $upgrade = Features::upgrade_url( 'cashback_sms' );
        $examples = [
            'cashback_earned'   => '۵٪، معادل ۱۲۰٬۰۰۰ تومان به کیف پولت اضافه شد؛ تا ۱۴۰۵/۰۷/۳۰ فرصت داری استفاده کنی.',
            'cashback_redeemed' => '۸۰٬۰۰۰ تومان از اعتبارت برای این سفارش استفاده شد؛ موجودی جدیدت ۴۰٬۰۰۰ تومان است.',
            'cashback_expiring' => '۱۲۰٬۰۰۰ تومان از اعتبارت به‌زودی منقضی می‌شود؛ همین حالا برای خرید بعدی استفاده کن.',
        ];
        ?>
        <section class="nbz-premium-preview-section nbz-cashback-sms-preview">
            <div class="nbz-premium-gate nbz-premium-gate--section" role="note">
                <span class="nbz-premium-gate__mark" aria-hidden="true">PRO</span>
                <div class="nbz-premium-gate__copy">
                    <strong>اعلان پیامکی کش‌بک با نبض پریمیوم</strong>
                    <span>خودِ کش‌بک و کیف پول در نسخهٔ رایگان فعال است. با نسخهٔ Pro بعد از خرید دقیقاً به مشتری بگویید چند درصد و چه مبلغی به کیف پولش اضافه شده و تا چه تاریخی فرصت استفاده دارد.</span>
                    <small>نمونهٔ نمایشی: «۵٪، معادل ۱۲۰٬۰۰۰ تومان به کیف پولت اضافه شد؛ تا ۱۴۰۵/۰۷/۳۰ فرصت داری استفاده کنی.» متن واقعی و الگوی تأییدشده فقط از سرویس نبض دریافت می‌شود.</small>
                </div>
                <a class="button button-primary nbz-premium-gate__cta" href="<?php echo esc_url( $upgrade ); ?>" target="_blank" rel="noopener noreferrer">دریافت نبض پریمیوم</a>
            </div>

            <div class="nbz-premium-preview__surface" inert aria-hidden="true">
                <div class="ss-card">
                    <div class="ss-card__header"><div>
                        <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'gift' ), Icons::allowed_html() ); ?> پیام‌های کش‌بک و کیف پول</h2>
                        <p class="ss-card__desc">سه اتوماسیون پیامکی برای کسب اعتبار، مصرف اعتبار و نزدیک‌شدن تاریخ انقضا</p>
                    </div><span class="nabz-pro-menu-badge">نمونه نمایشی</span></div>
                    <div class="ss-card__body">
                        <div class="ss-msg-grid">
                            <?php foreach ( $examples as $type => $example ) : ?>
                                <div class="ss-msg-item ss-msg-item--event">
                                    <div class="ss-msg-item__head">
                                        <div class="ss-msg-item__identity"><h3 class="ss-msg-item__title"><?php echo esc_html( MessageGroups::label( $type ) ); ?></h3></div>
                                        <label class="ss-switch"><input type="checkbox" checked disabled><span class="ss-switch__label">خودکار</span></label>
                                    </div>
                                    <p class="ss-field__hint"><?php echo esc_html( $example ); ?></p>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        </section>
        <?php
    }

    /** @param array<string,array<string,mixed>> $previews */
    private function render_preview_data( array $previews ): void {
        $json = wp_json_encode(
            [
                'previews' => $previews,
                'siteName' => Options::site_display_name(),
            ],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
        wp_add_inline_script(
            'nabz-admin',
            'window.NabzMessagePreviews = ' . ( is_string( $json ) ? $json : '{}' ) . ';',
            'before'
        );
    }
}
