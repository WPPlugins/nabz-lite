<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;
use Nabz\Sms\GatewaySettings;

/** Shared SMS channel and free provider settings; paid transport actions stay gated. */
final class SmsChannelView {
    public static function render( array $state = [] ): void {
        $provider = GatewaySettings::provider();
        $provider_label = $provider === 'nabz' ? 'سرویس نبض' : GatewaySettings::providers()[ $provider ];
        $sms_available = $state['sms_available'] ?? ( GatewaySettings::external() ? GatewaySettings::ready() : Options::delivery_connected() );
        $sms_enabled = $state['sms_enabled'] ?? true;
        $backend_available = ! empty( $state['backend_available'] );
        $sms_can_disable = ! empty( $state['sms_can_disable'] );
        $default_messenger = (string) ( $state['default_messenger'] ?? '' );
        $show_settings = isset( $_GET['gateway_saved'] ) || ! empty( $_GET['gateway_error'] );
        ?>
        <article class="nbz-msgr-account nbz-msgr-account--sms" id="nabz-sms-channel" aria-label="پیامک (SMS)">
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
                <div class="nabz-sms-provider"><span>پنل فعال</span><b><?php echo esc_html( $provider_label ); ?></b></div>
            </div>
            <?php if ( ! empty( $state['can_manage_transport'] ) && ( ! $sms_enabled || ! empty( $state['accounts'] ) ) ) : ?>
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
            <details class="nabz-sms-settings"<?php echo $show_settings ? ' open' : ''; ?>>
                <summary>تنظیمات پنل پیامک</summary>
                <?php \Nabz\Admin\SmsGatewayForm::render(); ?>
            </details>
        </article>
        <?php
    }
}
