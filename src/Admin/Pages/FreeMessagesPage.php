<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use Nabz\Admin\AdminRecipients;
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
        $groups        = MessageGroups::event_groups();

        $previews = [];
        if ( Options::delivery_connected() ) {
            $response = $this->container->get( Client::class )->message_previews();
            if ( ! empty( $response['ok'] ) && is_array( $response['body']['previews'] ?? null ) ) {
                $previews = $response['body']['previews'];
            }
        }
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <div class="nabz-wrap nbz-lite-messages">
                <div class="ss-header">
                    <div>
                        <h1 class="ss-header__title">
                            <?php echo wp_kses( Icons::get( 'format-chat' ), Icons::allowed_html() ); ?>
                            مدیریت پیام‌ها
                            <?php echo wp_kses( HelpLink::get( 'message-types', 'مدیریت پیام‌ها' ), HelpLink::allowed_html() ); ?>
                        </h1>
                        <p class="ss-header__subtitle">همهٔ رویدادهای پیام را ببینید و پیام‌های رایگان را مدیریت کنید. رویدادهای قفل‌شده با نبض پریمیوم فعال می‌شوند. هزینهٔ ارسال از پنل پیامکی انتخاب‌شده کسر می‌شود.</p>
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
                            <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'email-alt2' ), Icons::allowed_html() ); ?> رویدادهای پیام</h2>
                            <p class="ss-card__desc">برای رویدادهای رایگان، دریافت پیام مشتری و مدیر را تنظیم کنید. کنترل‌های دارای قفل فقط در نبض پریمیوم قابل تغییرند.</p>
                        </div></div>
                        <div class="ss-card__body ss-tabs-wrap">
                            <div class="ss-tabs" role="tablist" aria-label="دسته‌های رویداد پیام">
                                <?php $first = true; foreach ( $groups as $key => $group ) : ?>
                                    <button type="button" id="nbz-message-tab-<?php echo esc_attr( $key ); ?>" class="ss-tab<?php echo $first ? ' is-active' : ''; ?>" data-tab-target="<?php echo esc_attr( $key ); ?>" role="tab" aria-controls="nbz-message-panel-<?php echo esc_attr( $key ); ?>" aria-selected="<?php echo $first ? 'true' : 'false'; ?>" tabindex="<?php echo $first ? '0' : '-1'; ?>">
                                        <?php echo wp_kses( Icons::get( (string) $group['icon'] ), Icons::allowed_html() ); ?>
                                        <?php echo esc_html( (string) $group['label'] ); ?>
                                        <span class="ss-tab__count"><?php echo esc_html( number_format_i18n( count( $group['types'] ) ) ); ?></span>
                                    </button>
                                <?php $first = false; endforeach; ?>
                            </div>
                            <?php $first = true; foreach ( $groups as $key => $group ) : ?>
                                <div id="nbz-message-panel-<?php echo esc_attr( $key ); ?>" class="ss-tab-panel<?php echo $first ? ' is-active' : ''; ?>" data-tab-panel="<?php echo esc_attr( $key ); ?>" role="tabpanel" aria-labelledby="nbz-message-tab-<?php echo esc_attr( $key ); ?>">
                                    <?php if ( $key === 'cashback' ) : ?><p class="ss-field__hint">کش‌بک، کیف پول و پیامک‌های خودکار این بخش در لایت فعال‌اند؛ هزینهٔ ارسال از اعتبار پنل انتخاب‌شده کسر می‌شود.</p><?php endif; ?>
                                    <div class="ss-msg-grid">
                                        <?php foreach ( $group['types'] as $type ) : ?>
                                            <?php $this->render_event_item( $type, ! empty( $enabled[ $type ] ), ! empty( $enabled_admin[ $type ] ), $previews, ! isset( $free_types[ $type ] ) ); ?>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php $first = false; endforeach; ?>
                        </div>
                        <div class="ss-card__footer nbz-message-actions">
                            <button type="submit" class="button button-primary"><?php echo wp_kses( Icons::get( 'saved' ), Icons::allowed_html() ); ?> ذخیره تغییرات</button>
                            <a href="<?php echo esc_url( Features::upgrade_url() ); ?>" target="_blank" rel="noopener noreferrer">فعال‌سازی رویدادهای قفل‌شده با نبض پریمیوم</a>
                        </div>
                    </div>
                </form>

                <section id="nbz-campaign" class="ss-card"><div class="ss-card__body">
                    <h2>کمپین‌ساز نبض</h2>
                    <a class="button" href="<?php echo esc_url( CampaignsPage::url() ); ?>">ساخت و مدیریت کمپین</a>
                </div></section>
                <?php PremiumPreview::render_section( Features::MESSENGERS ); ?>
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
        unset( $enabled_admin['abandoned_cart'], $enabled_admin['cart_recovery_followup'] );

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

        Options::update( array_merge( [
            'enabled_messages'         => $enabled,
            'enabled_admin_messages'   => $enabled_admin,
            'notify_customers_enabled' => ! empty( $_POST['notify_customers_enabled'] ),
            'notify_admin_enabled'     => ! empty( $_POST['notify_admin_enabled'] ),
            'admin_recipients'         => $recipients,
            'order_tracking_auto_send' => ! empty( $_POST['order_tracking_auto_send'] ),
        ], \Nabz\Settings\CartRecovery::posted_settings( $_POST, $enabled ) ) );
        if ( ! \Nabz\Sms\GatewaySettings::external() && Options::delivery_connected() ) {
            Options::set( 'last_heartbeat_attempt', 0 );
            $this->container->get( Client::class )->announce();
        }
        wp_safe_redirect( add_query_arg( [ 'page' => 'nabz-messages', 'updated' => 1 ], admin_url( 'admin.php' ) ) );
        exit;
    }

    private function render_recipients_card(): void {
        $notify_customers = (bool) Options::get( 'notify_customers_enabled', true );
        $notify_admin     = (bool) Options::get( 'notify_admin_enabled', false );
        ?>
        <div class="ss-card nbz-acc is-open">
            <div class="ss-card__header nbz-acc__header" role="button" tabindex="0" aria-expanded="true"><div>
                <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'admin-users' ), Icons::allowed_html() ); ?> گیرندگان پیامک</h2>
                <p class="ss-card__desc">ارسال پیام‌های فعال برای مشتریان و مدیران فروشگاه را کنترل کنید.</p>
            </div></div>
            <div class="ss-card__body nbz-acc__body">
                <div class="ss-msg-item"><div class="ss-msg-item__head"><div><h3 class="ss-msg-item__title">ارسال برای مشتریان</h3></div><label class="ss-switch"><input type="checkbox" name="notify_customers_enabled" value="1" <?php checked( $notify_customers ); ?>><span class="ss-switch__label"><?php echo $notify_customers ? 'فعال' : 'غیرفعال'; ?></span></label></div></div>
                <div class="ss-msg-item"><div class="ss-msg-item__head"><div><h3 class="ss-msg-item__title">ارسال برای مدیران</h3><p class="ss-field__hint">اعلان‌های مدیریتی به شماره‌های زیر ارسال می‌شوند.</p></div><label class="ss-switch"><input type="checkbox" name="notify_admin_enabled" value="1" <?php checked( $notify_admin ); ?>><span class="ss-switch__label"><?php echo $notify_admin ? 'فعال' : 'غیرفعال'; ?></span></label></div>
                    <?php AdminRecipients::render(); ?>
                </div>
            </div>
        </div>
        <?php
    }

    /** @param array<string,array<string,mixed>> $previews */
    private function render_event_item( string $type, bool $customer_on, bool $admin_on, array $previews, bool $locked ): void {
        if ( $type === 'abandoned_cart' ) {
            ( new \Nabz\Admin\Views\CartRecoveryView() )->render( true );
            return;
        }
        $has_admin = MessageGroups::has_admin( $type );
        $label     = MessageGroups::label( $type );
        $examples  = [
            'cashback_earned'   => '۵٪، معادل ۱۲۰٬۰۰۰ تومان به کیف پولت اضافه شد؛ تا ۱۴۰۵/۰۷/۳۰ فرصت داری استفاده کنی.',
            'cashback_redeemed' => '۸۰٬۰۰۰ تومان از اعتبارت برای این سفارش استفاده شد؛ موجودی جدیدت ۴۰٬۰۰۰ تومان است.',
            'cashback_expiring' => '۱۲۰٬۰۰۰ تومان از اعتبارت به‌زودی منقضی می‌شود؛ همین حالا برای خرید بعدی استفاده کن.',
        ];
        ?>
        <div class="ss-msg-item ss-msg-item--event<?php echo $has_admin ? ' ss-msg-item--has-admin' : ''; ?><?php echo $locked ? ' ss-msg-item--locked' : ''; ?>" data-message-type="<?php echo esc_attr( $type ); ?>">
            <div class="ss-msg-item__head">
                <div class="ss-msg-item__identity">
                    <h3 class="ss-msg-item__title"><?php echo esc_html( $label ); ?></h3>
                    <?php if ( $locked ) : ?>
                        <span class="nbz-message-premium-badge"><?php echo wp_kses( Icons::get( 'lock' ), Icons::allowed_html() ); ?> پریمیوم</span>
                    <?php elseif ( isset( $previews[ $type ] ) ) : ?>
                        <button type="button" class="nbz-message-preview-button" data-nbz-message-preview="<?php echo esc_attr( $type ); ?>" aria-label="<?php echo esc_attr( 'مشاهده نمونه پیام ' . $label ); ?>" title="مشاهده نمونه پیام"><?php echo wp_kses( Icons::get( 'eye' ), Icons::allowed_html() ); ?></button>
                    <?php endif; ?>
                </div>
                <label class="ss-switch">
                    <?php if ( $locked ) : ?>
                        <input type="checkbox" disabled aria-label="<?php echo esc_attr( $label . ' برای مشتری — نیازمند نبض پریمیوم' ); ?>">
                    <?php else : ?>
                        <input type="checkbox" name="enabled[<?php echo esc_attr( $type ); ?>]" value="1" aria-label="<?php echo esc_attr( $label . ' برای مشتری' ); ?>" data-switch-label-on="مشتری: فعال" data-switch-label-off="مشتری: غیرفعال" <?php checked( $customer_on ); ?>>
                    <?php endif; ?>
                    <span class="ss-switch__label"><?php echo $locked ? 'قفل در لایت' : ( $customer_on ? 'مشتری: فعال' : 'مشتری: غیرفعال' ); ?></span>
                </label>
            </div>
            <?php if ( $has_admin ) : ?>
                <div class="nbz-admin-variant"><label class="ss-switch ss-switch--sm">
                    اعلان مدیر
                    <?php if ( $locked ) : ?>
                        <input type="checkbox" disabled aria-label="<?php echo esc_attr( $label . ' برای مدیر — نیازمند نبض پریمیوم' ); ?>">
                        <span class="ss-switch__label">قفل در لایت</span>
                    <?php else : ?>
                        <input type="checkbox" name="enabled_admin[<?php echo esc_attr( $type ); ?>]" value="1" aria-label="<?php echo esc_attr( $label . ' برای مدیر' ); ?>" <?php checked( $admin_on ); ?>>
                    <?php endif; ?>
                </label></div>
            <?php endif; ?>
            <?php if ( $locked && isset( $examples[ $type ] ) ) : ?>
                <p class="ss-field__hint">نمونهٔ نمایشی: <?php echo esc_html( $examples[ $type ] ); ?></p>
            <?php endif; ?>
            <?php if ( $type === 'order_shipped' ) : ?>
                <div class="nbz-admin-variant"><label class="ss-switch ss-switch--sm">
                    ارسال خودکار با ثبت کد رهگیری
                    <input type="checkbox" name="order_tracking_auto_send" value="1" <?php checked( (bool) Options::get( 'order_tracking_auto_send', true ) ); ?>>
                    <span class="ss-switch__label"><?php echo Options::get( 'order_tracking_auto_send', true ) ? 'فعال' : 'غیرفعال'; ?></span>
                </label><p class="ss-field__hint">روش ارسال و کد رهگیری را در باکس «ارسال مرسوله با نبض» در صفحهٔ سفارش ثبت کنید.</p></div>
            <?php endif; ?>
        </div>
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
