<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;
use Nabz\Sms\GatewaySettings;

/** Read-only status for the shared SMS channel. */
final class SmsChannelView {
    public static function render( array $state = [] ): void {
        $provider = GatewaySettings::provider();
        $provider_label = $provider === 'nabz' ? 'سرویس نبض' : GatewaySettings::providers()[ $provider ];
        $sms_available = $state['sms_available'] ?? ( GatewaySettings::external() ? GatewaySettings::ready() : Options::delivery_connected() );
        $sms_enabled = $state['sms_enabled'] ?? true;
        ?>
        <article class="nbz-msgr-account nbz-msgr-account--sms" id="nabz-sms-channel" aria-label="پیامک (SMS)">
            <div class="nbz-msgr-account__head">
                <span class="nbz-msgr-mark-shell nbz-msgr-mark-shell--sms" aria-hidden="true">SMS</span>
                <div class="nbz-msgr-account__identity">
                    <strong>پیامک</strong>
                    <small><?php echo esc_html( $provider_label ); ?></small>
                </div>
                <span class="nbz-msgr-account__status ss-badge <?php echo esc_attr( $sms_available && $sms_enabled ? 'ss-badge--success' : 'ss-badge--dark' ); ?>">
                    <?php echo esc_html( $sms_available ? ( $sms_enabled ? 'اصلی · فعال' : 'ارسال متوقف است' ) : 'وضعیت نامشخص' ); ?>
                </span>
            </div>
        </article>
        <?php
    }
}
