<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;


use Nabz\Api\Client;
use Nabz\Container;
use Nabz\Settings\Options;

/**
 * Backward-compatible service-connection handlers used by the status page.
 * The backend still calls the submitted credential a license key; the free UI
 * presents it as a one-time account connection key so a paid plugin license is not
 * implied.
 */
class RegisterPage {
    private Client $client;

    public function __construct( Container $c ) {
        $this->client = $c->get( Client::class );
    }

    /** Minimal admin surface: one top-level page and license handlers. */
    public function register(): void {
        add_action( 'admin_menu', function () {
            add_menu_page(
                'نبض',
                'نبض',
                'manage_options',
                'nabz',
                [ $this, 'render' ],
                NABZ_URL . 'assets/img/logo-mark.svg',
                56
            );
        } );
        add_action( 'admin_enqueue_scripts', function ( $hook ) {
            $menu_css = NABZ_PATH . 'assets/css/admin-menu.css';
            $menu_ver = is_readable( $menu_css ) ? (string) filemtime( $menu_css ) : NABZ_VERSION;
            wp_enqueue_style( 'nabz-admin-menu', NABZ_URL . 'assets/css/admin-menu.css', [], $menu_ver );

            if ( is_string( $hook ) && strpos( $hook, 'nabz' ) !== false ) {
                wp_enqueue_style( 'nabz-admin', NABZ_URL . 'assets/css/admin.css', [], NABZ_VERSION );
            }
        } );

        // Handlers must be registered here too: admin_menu does not run on admin-post.php.
        add_action( 'admin_post_nabz_reg_activate_license', [ $this, 'activate_license' ] );
        add_action( 'admin_post_nabz_reg_resync',          [ $this, 'resync' ] );
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $settings = Options::all();
        $has_key  = trim( (string) ( $settings['installation_token'] ?? '' ) ) !== '';
        // Read-only notice values returned by nonce-protected admin-post handlers.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $err      = isset( $_GET['err'] ) ? sanitize_text_field( wp_unslash( $_GET['err'] ) ) : '';
        $msg      = isset( $_GET['msg'] ) ? sanitize_text_field( wp_unslash( $_GET['msg'] ) ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <div class="nabz-wrap nabz-wrap--license-entry">

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'shield-alt' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        نبض — اتصال سرویس ارسال
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'activate-license', 'اتصال سرویس ارسال' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h1>
                    <p class="ss-header__subtitle">امکانات محلی نبض رایگان‌اند؛ برای ارسال پیام، کلید اتصال حساب نبض را برای همین دامنه وارد کنید.</p>
                </div>
                <span class="ss-header__badge">نسخه <?php echo esc_html( NABZ_VERSION ); ?></span>
            </div>

            <?php if ( $err !== '' ) : ?>
                <div class="notice notice-error"><p><?php echo esc_html( $err ); ?></p></div>
            <?php endif; ?>

            <?php if ( $msg !== '' ) : ?>
                <div class="notice notice-warning"><p><?php echo esc_html( $msg ); ?></p></div>
            <?php endif; ?>

            <?php $this->render_license_form( $settings, $has_key ); ?>

            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->
        <?php
    }

    private function render_license_form( array $settings, bool $has_key ): void {
        $error = (string) ( $settings['last_sync_error'] ?? '' );
        ?>
        <div class="ss-card">
            <div class="ss-card__header">
                <div>
                    <h2 class="ss-card__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( $has_key ? 'warning' : 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        <?php echo esc_html( $has_key ? 'سرویس ارسال این سایت فعال نیست' : 'ورود کلید اتصال' ); ?>
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'activate-license', 'ورود و بررسی کلید اتصال' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h2>
                    <p class="ss-card__desc">
                        <?php if ( $has_key ) : ?>
                            برای بررسی مجدد وضعیت، همگام‌سازی را بزنید یا یک کلید اتصال دیگر وارد کنید.
                        <?php else : ?>
                            ساخت حساب و ثبت اطلاعات شما فقط در سایت نبض انجام می‌شود؛ اینجا تنها کلید اتصال لازم است.
                        <?php endif; ?>
                    </p>
                </div>
            </div>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'nabz_reg_activate_license' ); ?>
                <input type="hidden" name="action" value="nabz_reg_activate_license">
                <div class="ss-card__body">
                    <div class="ss-field">
                        <label class="ss-field__label" for="reg_license_key">کلید اتصال حساب نبض</label>
                        <input id="reg_license_key" class="nbz-license-key-input" name="license_key" type="text" dir="ltr" required
                               autocomplete="off" autocapitalize="off" spellcheck="false"
                               placeholder="کلید اتصال را اینجا وارد کنید">
                        <?php if ( $has_key ) : ?>
                            <p class="ss-field__hint">کلید فعلی برای امنیت نمایش داده نمی‌شود. با وارد کردن کلید جدید، اتصال قبلی جایگزین خواهد شد.</p>
                        <?php endif; ?>
                    </div>

                    <div class="ss-kv" style="margin-top:18px">
                        <div class="ss-kv__row">
                            <span class="ss-kv__key">دامنه متصل‌شونده</span>
                            <span class="ss-kv__val"><span class="ss-code" dir="ltr"><?php echo esc_html( Client::current_domain() ); ?></span></span>
                        </div>
                        <?php if ( $has_key && $error !== '' ) : ?>
                            <div class="ss-kv__row">
                                <span class="ss-kv__key">آخرین پیام سرور</span>
                                <span class="ss-kv__val"><span class="ss-code"><?php echo esc_html( $error ); ?></span></span>
                            </div>
                        <?php endif; ?>
                    </div>

                    <p class="ss-field__hint" style="margin:18px 0 0">
                        حساب نبض ندارید؟
                        <a href="https://nabz.business/account" target="_blank" rel="noopener noreferrer">ورود یا ساخت حساب در nabz.business</a>
                    </p>
                </div>
                <div class="ss-card__footer">
                    <button type="submit" class="button button-primary">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'yes' ), \Nabz\Support\Icons::allowed_html() ); ?> اتصال سرویس ارسال
                    </button>
                </div>
            </form>

            <?php if ( $has_key ) : ?>
                <div class="ss-card__footer" style="border-top:0;padding-top:0">
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0">
                        <?php wp_nonce_field( 'nabz_reg_resync' ); ?>
                        <input type="hidden" name="action" value="nabz_reg_resync">
                        <button type="submit" class="button">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'controls-play' ), \Nabz\Support\Icons::allowed_html() ); ?> بررسی مجدد وضعیت کلید فعلی
                        </button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    public function activate_license(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( -1 );
        }
        check_admin_referer( 'nabz_reg_activate_license' );

        $key = isset( $_POST['license_key'] ) && is_string( $_POST['license_key'] )
            ? trim( sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) )
            : '';

        if ( $key === '' ) {
            $this->back( [ 'err' => 'کلید اتصال را وارد کنید.' ] );
        }

        $response = $this->client->bind_installation( $key, Client::current_domain() );
        if ( empty( $response['ok'] ) || ! is_array( $response['body'] ?? null ) ) {
            $this->back( [ 'err' => $this->license_error( $response ) ] );
        }

        // bind_installation() has already replaced the raw key with an
        // installation-scoped token and cached the authoritative state.
        Options::update( [
            'license_key'            => '',
            'last_verify_attempt'    => 0,
            'last_heartbeat_attempt' => 0,
            'last_sync_error'        => '',
        ] );
        $this->client->announce();

        if ( Options::license_active() ) {
            $this->back( [ 'welcome' => 1 ] );
        }

        $this->back( [ 'msg' => 'کلید اتصال تأیید شد، اما سرویس ارسال این دامنه هنوز فعال نیست.' ] );
    }

    public function resync(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( -1 );
        }
        check_admin_referer( 'nabz_reg_resync' );
        Options::update( [
            'last_verify_attempt'    => 0,
            'last_heartbeat_attempt' => 0,
        ] );
        $this->client->announce();
        $this->back( Options::license_active() ? [ 'welcome' => 1 ] : [] );
    }

    /** @param array<string,mixed> $response */
    private function license_error( array $response ): string {
        $status = (int) ( $response['status'] ?? 0 );
        $error  = trim( (string) ( $response['error'] ?? '' ) );
        if ( $status >= 400 && $status < 500 && $error !== '' ) {
            return $error;
        }
        if ( in_array( $status, [ 400, 401, 403, 404, 409, 422 ], true ) ) {
            return 'کلید اتصال معتبر نیست، برای دامنه فعلی صادر نشده یا به نصب دیگری متصل است.';
        }
        if ( $status === 0 ) {
            return 'اتصال به سرور نبض برقرار نشد؛ چند لحظه دیگر دوباره تلاش کنید.';
        }
        return 'اعتبارسنجی لایسنس انجام نشد؛ لطفاً دوباره تلاش کنید.';
    }

    private function back( array $args ): void {
        $args['page'] = 'nabz';
        wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
        exit;
    }
}
