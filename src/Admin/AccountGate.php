<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

use Nabz\Auth\BusinessAccount;
use Nabz\Support\Icons;

/** Account access for screens and actions that use the Nabz messaging service. */
final class AccountGate {
    private const ACTIONS = [
        'admin_post_nabz_save_messages',
        'admin_post_nabz_save_cashback_sms',
        'admin_post_nabz_messenger_link_start',
        'admin_post_nabz_messenger_link_verify',
        'admin_post_nabz_messenger_link_cancel',
        'wp_ajax_nabz_messenger_link_start',
        'wp_ajax_nabz_messenger_link_verify',
        'wp_ajax_nabz_messenger_link_cancel',
        'admin_post_nabz_messenger_unlink',
        'admin_post_nabz_messenger_test',
        'admin_post_nabz_messenger_default',
        'admin_post_nabz_messenger_save_transport',
        'wp_ajax_nabz_messenger_save_transport',
        'admin_post_nabz_messenger_save_routes',
        'admin_post_nabz_save_timing',
        'admin_post_nabz_save_login',
        'wp_ajax_nabz_custom_meta_values',
        'admin_post_nabz_save_winback',
        'admin_post_nabz_save_business_category',
        'admin_post_nabz_send_campaign',
        'wp_ajax_nabz_campaign_audience_preview',
        'admin_post_nabz_delete_campaign_template',
    ];

    private function __construct() {}

    public static function register(): void {
        foreach ( self::ACTIONS as $hook ) {
            if ( has_action( $hook ) ) {
                add_action( $hook, [ self::class, 'require_login' ], 5 );
            }
        }
    }

    public static function login_url(): string {
        return admin_url( 'admin.php?page=nabz' );
    }

    /** Check account access before rendering forms or making API requests. */
    public static function page( string $title, string $icon, callable $renderer, bool $allow_external_sms = true, ?callable $header_action = null ): callable {
        return static function () use ( $title, $icon, $renderer, $allow_external_sms, $header_action ): void {
            if ( ! current_user_can( 'manage_options' ) ) {
                return;
            }
            if ( BusinessAccount::is_authenticated() || ( $allow_external_sms && \Nabz\Sms\GatewaySettings::ready() ) ) {
                $renderer();
                return;
            }
            ?>
            <div class="wrap">
                <hr class="wp-header-end">
                <div class="nabz-wrap">
                    <div class="ss-header">
                        <h1 class="ss-header__title"><?php echo Icons::get( $icon ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> <?php echo esc_html( $title ); ?></h1>
                        <?php if ( $header_action !== null ) { $header_action(); } ?>
                    </div>
                    <?php self::render(); ?>
                </div>
            </div>
            <?php
        };
    }

    public static function render( bool $section = false ): void {
        ?>
        <section class="ss-card nbz-account-gate<?php echo $section ? ' nbz-account-gate--section' : ''; ?>" aria-label="ورود به حساب نبض">
            <span class="nbz-account-gate__icon"><?php echo Icons::get( 'lock' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
            <h2>لطفاً ابتدا وارد شوید</h2>
            <p><?php echo \Nabz\Sms\GatewaySettings::available()
                ? 'برای استفاده از پیامک، در صفحهٔ پیام‌رسان‌ها پنل خود را تنظیم کنید. برای اتصال پیام‌رسان یا استفاده از سرویس نبض، وارد حساب نبض شوید.'
                : 'برای ارسال پیامک و کد ورود، وارد حساب نبض شوید و اعتبار آن را شارژ کنید. اتصال پنل پیامکی شخصی فقط در نبض پریمیوم فعال است.'; ?></p>
            <a class="button button-primary" href="<?php echo esc_url( self::login_url() ); ?>">ورود به حساب نبض</a>
        </section>
        <?php
    }

    /** Prevent stale tabs and direct form submissions from bypassing the gate. */
    public static function require_login(): void {
        $can_manage = current_user_can( 'manage_options' );
        $local_sms = strpos( current_filter(), 'nabz_messenger_' ) === false && \Nabz\Sms\GatewaySettings::ready();
        if ( $can_manage && ( BusinessAccount::is_authenticated() || $local_sms ) ) {
            return;
        }
        $message = $can_manage ? 'لطفاً ابتدا وارد شوید' : 'دسترسی کافی ندارید.';
        if ( wp_doing_ajax() ) {
            wp_send_json_error( [
                'code'      => $can_manage ? 'nabz_account_required' : 'nabz_forbidden',
                'message'   => $message,
                'msg'       => $message,
                'login_url' => self::login_url(),
            ], $can_manage ? 401 : 403 );
        }
        if ( ! $can_manage ) {
            wp_die( esc_html( $message ), 'خطای دسترسی', [ 'response' => 403 ] );
        }
        wp_safe_redirect( add_query_arg( 'nabz_error', $message, self::login_url() ) );
        exit;
    }
}
