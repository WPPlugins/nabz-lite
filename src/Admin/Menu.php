<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

use Nabz\Admin\Pages\AnalyticsPage;
use Nabz\Admin\Pages\CustomersPage;
use Nabz\Admin\Pages\JourneysPage;
use Nabz\Admin\Pages\CampaignsPage;
use Nabz\Admin\Pages\CashbackPage;
use Nabz\Admin\Pages\FreeMessagesPage;
use Nabz\Admin\Pages\LicensePage;
use Nabz\Admin\Pages\LogsPage;
use Nabz\Admin\Pages\MessagesPage;
use Nabz\Admin\Pages\MessengersPage;
use Nabz\Admin\Pages\SalesPage;
use Nabz\Admin\Pages\SmsFlowsPage;
use Nabz\Admin\Pages\SmsLoginPage;
use Nabz\Admin\Pages\WinbackPage;
use Nabz\Admin\Pages\TimingPage;
use Nabz\Container;
use Nabz\Product\Features;
use Nabz\Support\LogFormatter;

class Menu {
    private Container $c;

    public function __construct( Container $c ) {
        $this->c = $c;
    }

    /**
     * Cache-busting asset version: the file's mtime when readable, else the
     * plugin version. Lets CSS/JS edits show up immediately without bumping
     * NABZ_VERSION, and still busts caches on deploy.
     */
    private static function asset_ver( string $rel ): string {
        $path = NABZ_PATH . $rel;
        return is_readable( $path ) ? (string) filemtime( $path ) : NABZ_VERSION;
    }

    /**
     * Premium release archives contain their own assets, while the development
     * add-on directory is mounted straight from source and intentionally does
     * not duplicate them. Fall back to the canonical base asset in that case.
     */
    private static function premium_asset_url( string $rel ): string {
        if ( defined( 'NABZ_PREMIUM_PATH' ) && defined( 'NABZ_PREMIUM_URL' ) && is_readable( NABZ_PREMIUM_PATH . $rel ) ) {
            return NABZ_PREMIUM_URL . $rel;
        }
        return NABZ_URL . $rel;
    }

    private static function premium_asset_ver( string $rel ): string {
        if ( defined( 'NABZ_PREMIUM_PATH' ) && is_readable( NABZ_PREMIUM_PATH . $rel ) ) {
            return (string) filemtime( NABZ_PREMIUM_PATH . $rel );
        }
        return self::asset_ver( $rel );
    }

    public function register(): void {
        add_action( 'admin_menu',          [ $this, 'register_pages' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
        ( new PetReporter() )->register();
        SmsGatewayForm::register();

        if ( defined( 'NABZ_DEV' ) && NABZ_DEV ) {
            add_action( 'admin_notices', static function () {
                echo '<div class="notice notice-warning" style="border-right-color:#f59e0b">'
                    . '<p><strong>⚠ نبض — حالت توسعه (DEV MODE) فعال است.</strong>'
                    . ' پیامک‌ها ارسال نمی‌شوند و محتوای آن‌ها در <a href="' . esc_url( admin_url( 'admin.php?page=nabz-logs' ) ) . '">لاگ‌ها</a> ثبت می‌شود.'
                    . ' کد OTP ثابت <code>1111</code> همیشه معتبر است.</p></div>';
            } );
        }

        // `admin_menu` is NOT fired on admin-post.php — it only fires when an admin
        // screen is being rendered. Register the form handlers here so they exist
        // during admin-post.php requests; otherwise the redirect after save never
        // runs and the browser is left sitting on /wp-admin/admin-post.php.
        $premium_active = Features::premium_active();
        $license   = new LicensePage( $this->c );
        $messages  = $premium_active ? new MessagesPage( $this->c ) : new FreeMessagesPage( $this->c );
        $timing    = new TimingPage( $this->c );
        $smslogin  = new SmsLoginPage( $this->c );
        $customers = new CustomersPage( $this->c );
        $cashback  = new CashbackPage( $this->c );
        $winback   = $premium_active ? new WinbackPage( $this->c ) : null;
        $messengers = $premium_active ? new MessengersPage( $this->c ) : null;

        add_action( 'admin_post_nabz_sync_now',      [ $license,  'sync_now' ] );
        add_action( 'admin_post_nabz_save_messages', [ $messages, 'save' ] );
        add_action( 'admin_post_' . JourneysPage::ACTION, [ new JourneysPage( $this->c ), 'save' ] );
        add_action( 'admin_post_nabz_save_cashback', [ $cashback, 'save' ] );
        add_action( 'admin_post_nabz_save_cashback_sms', [ $cashback, 'save_sms' ] );
        add_action( 'admin_post_nabz_save_timing', [ $timing, 'save' ] );
        add_action( 'admin_post_nabz_save_login', [ $smslogin, 'save' ] );
        add_action( 'wp_ajax_nabz_custom_meta_values', [ $smslogin, 'ajax_custom_meta_values' ] );
        $sms_flows = new SmsFlowsPage( $this->c );
        add_action( 'wp_ajax_' . SmsFlowsPage::TEXT_ACTION, [ $sms_flows, 'ajax_message_text' ] );
        if ( $premium_active && $messengers && $winback && $messages instanceof MessagesPage ) {
            add_action( 'admin_post_nabz_messenger_link_start',  [ $messengers, 'link_start' ] );
            add_action( 'admin_post_nabz_messenger_link_verify', [ $messengers, 'link_verify' ] );
            add_action( 'admin_post_nabz_messenger_link_cancel', [ $messengers, 'link_cancel' ] );
            add_action( 'wp_ajax_nabz_messenger_link_start',     [ $messengers, 'link_start' ] );
            add_action( 'wp_ajax_nabz_messenger_link_verify',    [ $messengers, 'link_verify' ] );
            add_action( 'wp_ajax_nabz_messenger_link_cancel',    [ $messengers, 'link_cancel' ] );
            add_action( 'admin_post_nabz_messenger_unlink',      [ $messengers, 'unlink' ] );
            add_action( 'admin_post_nabz_messenger_test',        [ $messengers, 'test_account' ] );
            add_action( 'admin_post_nabz_messenger_default',     [ $messengers, 'set_default' ] );
            add_action( 'admin_post_nabz_messenger_save_transport', [ $messengers, 'save_transport' ] );
            add_action( 'wp_ajax_nabz_messenger_save_transport',    [ $messengers, 'save_transport' ] );
            add_action( 'admin_post_nabz_messenger_save_routes', [ $messages, 'save_routes' ] );
            add_action( 'admin_post_nabz_save_winback', [ $winback, 'save' ] );
            add_action( 'admin_post_nabz_save_business_category', [ $messages, 'save_business_category' ] );
            add_action( 'admin_post_nabz_send_campaign', [ $messages, 'send_campaign' ] );
            add_action( 'wp_ajax_nabz_campaign_audience_preview', [ $messages, 'ajax_campaign_audience_preview' ] );
            add_action( 'wp_ajax_nabz_campaign_messenger_price', [ $messages, 'ajax_campaign_messenger_price' ] );
            add_action( 'admin_post_nabz_delete_campaign_template', [ $messages, 'delete_campaign_template' ] );
        }
        $campaigns = new CampaignsPage( $premium_active ? $messages : null );
        add_action( 'admin_post_nabz_manage_campaign_audience', [ $campaigns, 'handle' ] );
        add_action( 'admin_post_nabz_rfm_recompute', [ $customers, 'recompute' ] );
        AccountGate::register();
    }

    public function register_pages(): void {
        $cap = 'manage_options';
        // Redirect old bookmarks before WordPress rejects the unregistered page.
        if ( ( $GLOBALS['pagenow'] ?? '' ) === 'admin.php' && current_user_can( $cap ) ) {
            if ( ( $_GET['page'] ?? '' ) === 'nabz-timing' ) {
                wp_safe_redirect( admin_url( 'admin.php?page=nabz-messages' ) );
                exit;
            }
            if ( ( $_GET['page'] ?? '' ) === SmsFlowsPage::LEGACY_SLUG ) {
                SmsFlowsPage::redirect_legacy();
            }
        }

        $premium_active = Features::premium_active();
        $license   = new LicensePage( $this->c );
        $messages  = $premium_active ? new MessagesPage( $this->c ) : new FreeMessagesPage( $this->c );
        $logs      = new LogsPage( $this->c );
        $smslogin  = new SmsLoginPage( $this->c );
        $analytics = new AnalyticsPage( $this->c );
        $sales     = new SalesPage( $this->c );
        $customers = new CustomersPage( $this->c );
        $cashback  = new CashbackPage( $this->c );
        $winback   = $premium_active ? new WinbackPage( $this->c ) : null;
        $messengers = $premium_active ? new MessengersPage( $this->c ) : null;

        add_menu_page(
            'نبض',
            'نبض',
            $cap,
            'nabz',
            [ $license, 'render' ],
            NABZ_URL . 'assets/img/logo-mark.svg',
            56
        );
        add_submenu_page( 'nabz', 'اتصال و اعتبار', 'اتصال و اعتبار', $cap, 'nabz',          [ $license,   'render' ] );
        $campaigns = new CampaignsPage( $premium_active ? $messages : null );
        $campaign_hook = add_submenu_page( 'nabz', 'کمپین‌ساز نبض', 'کمپین‌ساز', $cap, CampaignsPage::SLUG, [ $campaigns, 'render' ] );
        if ( $campaign_hook ) {
            add_action( 'load-' . $campaign_hook, [ $campaigns, 'redirect_hidden_audiences' ] );
        }
        add_submenu_page( 'nabz', 'داشبورد فروش',     'داشبورد فروش',     $cap, 'nabz-sales',     [ $sales,     'render' ] );
        add_submenu_page( 'nabz', 'کش‌بک و کیف پول', 'کش‌بک و کیف پول', $cap, 'nabz-cashback', [ $cashback, 'render' ] );
        add_submenu_page(
            'nabz',
            'آنالیتیکس پیام‌ها',
            'آنالیتیکس پیام‌ها',
            $cap,
            'nabz-analytics',
            [ $analytics, 'render' ]
        );
        add_submenu_page( 'nabz', 'مشتریان (CRM)',     'مشتریان (CRM)',     $cap, 'nabz-customers', [ $customers, 'render' ] );
        add_submenu_page(
            'nabz',
            'بازگشت مشتری',
            PremiumPreview::menu_title( 'بازگشت مشتری', Features::WINBACK_AUTOMATION ),
            $cap,
            'nabz-winback',
            AccountGate::page( 'بازگشت مشتری', 'users', static function () use ( $winback ): void {
                PremiumPreview::render_page( Features::WINBACK_AUTOMATION, $winback ? [ $winback, 'render' ] : null );
            } )
        );
        if ( JourneysPage::is_current_view() ) {
            $messages_view = [ new JourneysPage( $this->c ), 'render' ];
        } elseif ( SmsFlowsPage::is_current_view() ) {
            $messages_view = [ new SmsFlowsPage( $this->c ), 'render' ];
        } else {
            $messages_view = AccountGate::page( 'مدیریت پیام‌ها', 'chat', [ $messages, 'render' ], true, [ JourneysPage::class, 'render_message_navigation' ] );
        }
        add_submenu_page( 'nabz', 'مدیریت پیام‌ها', 'مدیریت پیام‌ها', $cap, 'nabz-messages', $messages_view );
        add_submenu_page(
            'nabz',
            'پیام‌رسان‌ها',
            'پیام‌رسان‌ها',
            $cap,
            'nabz-messengers',
            static function () use ( $messengers ): void {
                if ( ! current_user_can( 'manage_options' ) ) {
                    return;
                }
                $authenticated = \Nabz\Auth\BusinessAccount::is_authenticated();
                if ( $authenticated && $messengers && Features::available( Features::MESSENGERS ) ) {
                    $messengers->render();
                    return;
                }
                // Show SMS status even when there is no premium messenger account.
                echo '<div class="wrap"><hr class="wp-header-end"><div class="nabz-wrap">';
                echo '<div class="ss-header"><h1 class="ss-header__title">پیام‌رسان‌ها</h1></div>';
                \Nabz\Admin\Views\SmsChannelView::render();
                if ( ! $authenticated ) {
                    AccountGate::render( true );
                }
                echo '</div></div>';
                if ( $authenticated ) {
                    PremiumPreview::render_page( Features::MESSENGERS, $messengers ? [ $messengers, 'render' ] : null );
                }
            }
        );
        add_submenu_page(
            'nabz',
            'ورود و پرداخت OTP',
            PremiumPreview::menu_title( 'ورود و پرداخت OTP', Features::SMS_LOGIN ),
            $cap,
            'nabz-login',
            static function () use ( $smslogin ): void {
                if ( ! Features::available( Features::SMS_LOGIN ) ) {
                    PremiumPreview::render_page( Features::SMS_LOGIN );
                    return;
                }
                $render = AccountGate::page( 'ورود و پرداخت OTP', 'smartphone', [ $smslogin, 'render' ] );
                $render();
            }
        );
        add_submenu_page( 'nabz', 'گزارش‌ها و لاگ',     'گزارش‌ها و لاگ',     $cap, 'nabz-logs',     [ $logs,      'render' ] );
    }

    public function enqueue( $hook ): void {
        wp_enqueue_style( 'nabz-admin-menu', NABZ_URL . 'assets/css/admin-menu.css', [], self::asset_ver( 'assets/css/admin-menu.css' ) );
        wp_enqueue_style( 'nabz-premium-preview', NABZ_URL . 'assets/css/premium-preview.css', [ 'nabz-admin-menu' ], self::asset_ver( 'assets/css/premium-preview.css' ) );

        $hook          = is_string( $hook ) ? $hook : '';
        $is_nabz       = strpos( $hook, 'nabz' ) !== false;
        $is_dashboard  = $hook === 'index.php';

        if ( ( $is_nabz || $is_dashboard ) && current_user_can( 'manage_options' ) ) {
            $pet = new PetReporter();
            wp_enqueue_style( 'nabz-admin-pet', NABZ_URL . 'assets/css/admin-pet.css', [], self::asset_ver( 'assets/css/admin-pet.css' ) );
            wp_enqueue_script( 'nabz-admin-pet', NABZ_URL . 'assets/js/admin-pet.js', [], self::asset_ver( 'assets/js/admin-pet.js' ), true );
            wp_localize_script( 'nabz-admin-pet', 'NabzPet', [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => PetReporter::nonce(),
                'userId'  => get_current_user_id(),
                'payload' => $pet->payload(),
            ] );
        }

        if ( ! $is_nabz ) {
            return;
        }
        $premium_active    = Features::premium_active();
        if ( strpos( $hook, 'nabz-login' ) !== false ) {
            // The login-branding screen uses WordPress' native media modal for
            // its logo/background fields; users never need to paste image URLs.
            wp_enqueue_media();
        }
        wp_enqueue_script( 'nabz-premium-preview', NABZ_URL . 'assets/js/premium-preview.js', [], self::asset_ver( 'assets/js/premium-preview.js' ), true );
        wp_enqueue_style( 'nabz-admin', NABZ_URL . 'assets/css/admin.css', [], self::asset_ver( 'assets/css/admin.css' ) );
        if ( strpos( $hook, 'nabz-messages' ) !== false || strpos( $hook, 'nabz-cashback' ) !== false ) {
            wp_enqueue_style( 'nabz-message-journeys', NABZ_URL . 'assets/css/message-journeys.css', [ 'nabz-admin' ], self::asset_ver( 'assets/css/message-journeys.css' ) );
        }
        if ( strpos( $hook, 'nabz-messages' ) !== false && ( SmsFlowsPage::is_current_view() || JourneysPage::is_current_view() ) ) {
            wp_enqueue_style( 'nabz-sms-flows', NABZ_URL . 'assets/css/sms-flows.css', [ 'nabz-admin' ], self::asset_ver( 'assets/css/sms-flows.css' ) );
        }
        if ( strpos( $hook, 'nabz-messages' ) !== false && JourneysPage::is_current_view() ) {
            wp_enqueue_script( 'nabz-message-journeys', NABZ_URL . 'assets/js/message-journeys.js', [], self::asset_ver( 'assets/js/message-journeys.js' ), true );
        }
        wp_enqueue_style( 'nabz-confirm-modal', NABZ_URL . 'assets/css/confirm-modal.css', [], self::asset_ver( 'assets/css/confirm-modal.css' ) );
        wp_enqueue_script( 'nabz-confirm-modal', NABZ_URL . 'assets/js/confirm-modal.js', [], self::asset_ver( 'assets/js/confirm-modal.js' ), true );
        wp_enqueue_style( 'nabz-toast', NABZ_URL . 'assets/css/toast.css', [], self::asset_ver( 'assets/css/toast.css' ) );
        wp_enqueue_script( 'nabz-toast', NABZ_URL . 'assets/js/toast.js', [], self::asset_ver( 'assets/js/toast.js' ), true );
        wp_enqueue_script( 'nabz-admin-toast', NABZ_URL . 'assets/js/admin-toast.js', [ 'nabz-toast' ], self::asset_ver( 'assets/js/admin-toast.js' ), true );
        $request_error = $_GET['nabz_error'] ?? '';
        $request_error = is_string( $request_error ) ? trim( sanitize_text_field( rawurldecode( wp_unslash( $request_error ) ) ) ) : '';
        wp_localize_script( 'nabz-admin-toast', 'NabzAdminToast', [
            'errorMessage' => $request_error !== '' ? LogFormatter::error( $request_error ) : '',
        ] );
        $admin_script_url = $premium_active
            ? self::premium_asset_url( 'assets/js/admin.js' )
            : NABZ_URL . 'assets/js/admin-lite.js';
        $admin_script_ver = $premium_active
            ? self::premium_asset_ver( 'assets/js/admin.js' )
            : self::asset_ver( 'assets/js/admin-lite.js' );
        wp_enqueue_script( 'nabz-admin', $admin_script_url, [ 'nabz-admin-toast', 'nabz-confirm-modal' ], $admin_script_ver, true );
        wp_enqueue_script( 'nabz-admin-settings', NABZ_URL . 'assets/js/admin-settings.js', [ 'nabz-admin' ], self::asset_ver( 'assets/js/admin-settings.js' ), true );
        if ( strpos( $hook, 'nabz-login' ) !== false ) {
            wp_enqueue_script( 'nabz-login-settings-preview', NABZ_URL . 'assets/js/login-settings-preview.js', [ 'nabz-admin' ], self::asset_ver( 'assets/js/login-settings-preview.js' ), true );
            wp_enqueue_style( 'nabz-login-preview', NABZ_URL . 'assets/css/login.css', [ 'nabz-admin' ], self::asset_ver( 'assets/css/login.css' ) );
        }
        if ( strpos( $hook, CampaignsPage::SLUG ) !== false && ( $_GET['view'] ?? '' ) === 'audiences' ) {
            wp_enqueue_script( 'nabz-campaign-qrcode', NABZ_URL . 'assets/js/vendor/qrcode-generator.js', [], '1.4.4', true );
            wp_enqueue_script( 'nabz-campaign-signup-qr', NABZ_URL . 'assets/js/campaign-signup-qr.js', [ 'nabz-campaign-qrcode' ], self::asset_ver( 'assets/js/campaign-signup-qr.js' ), true );
        }
        if ( strpos( $hook, CampaignsPage::SLUG ) !== false && ( $_GET['view'] ?? '' ) !== 'audiences' ) {
            wp_enqueue_style( 'nabz-campaign-guide', NABZ_URL . 'assets/css/campaign-guide.css', [ 'nabz-admin' ], self::asset_ver( 'assets/css/campaign-guide.css' ) );
        }
        if ( strpos( $hook, 'nabz-messages' ) !== false ) {
            wp_enqueue_script( 'nabz-admin-recipients', NABZ_URL . 'assets/js/admin-recipients.js', [ 'nabz-admin' ], self::asset_ver( 'assets/js/admin-recipients.js' ), true );
        }
        if ( strpos( $hook, 'toplevel_page_nabz' ) !== false ) {
            wp_enqueue_style( 'nabz-otp-input', NABZ_URL . 'assets/css/otp-input.css', [], self::asset_ver( 'assets/css/otp-input.css' ) );
            wp_enqueue_script( 'nabz-otp-input', NABZ_URL . 'assets/js/otp-input.js', [], self::asset_ver( 'assets/js/otp-input.js' ), true );
            wp_enqueue_script(
                'nabz-account-auth',
                NABZ_URL . 'assets/js/account-auth.js',
                [ 'nabz-otp-input', 'nabz-toast' ],
                self::asset_ver( 'assets/js/account-auth.js' ),
                true
            );
            wp_localize_script( 'nabz-account-auth', 'NabzAccount', [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => \Nabz\Auth\BusinessAccount::nonce(),
            ] );
            wp_enqueue_script(
                'nabz-wallet-topup',
                NABZ_URL . 'assets/js/wallet-topup.js',
                [ 'nabz-account-auth' ],
                self::asset_ver( 'assets/js/wallet-topup.js' ),
                true
            );
        }
        if ( strpos( $hook, 'nabz-customers' ) !== false ) {
            wp_enqueue_script(
                'nabz-customers',
                NABZ_URL . 'assets/js/customers.js',
                [ 'nabz-admin' ],
                self::asset_ver( 'assets/js/customers.js' ),
                true
            );
        }
        if ( strpos( $hook, 'nabz-cashback' ) !== false ) {
            wp_enqueue_style(
                'nabz-cashback',
                NABZ_URL . 'assets/css/cashback.css',
                [ 'nabz-admin' ],
                self::asset_ver( 'assets/css/cashback.css' )
            );
            wp_enqueue_script(
                'nabz-cashback',
                NABZ_URL . 'assets/js/cashback.js',
                [ 'nabz-admin' ],
                self::asset_ver( 'assets/js/cashback.js' ),
                true
            );
        }
        // Route controls share the messenger visual language on the messages
        // screen; the picker script itself still belongs only to messengers.
        if ( ( strpos( $hook, 'nabz-messengers' ) !== false || strpos( $hook, 'nabz-messages' ) !== false ) ) {
            wp_enqueue_style(
                'nabz-messengers',
                self::premium_asset_url( 'assets/css/messengers.css' ),
                [ 'nabz-admin' ],
                self::premium_asset_ver( 'assets/css/messengers.css' )
            );
        }
        // The messenger screen owns its picker and AJAX link wizard. Forms keep
        // their admin-post targets as a no-JavaScript fallback.
        if ( $premium_active && strpos( $hook, 'nabz-messengers' ) !== false ) {
            wp_enqueue_script(
                'nabz-messenger-picker',
                self::premium_asset_url( 'assets/js/messenger-picker.js' ),
                [ 'nabz-admin-toast', 'nabz-confirm-modal' ],
                self::premium_asset_ver( 'assets/js/messenger-picker.js' ),
                true
            );
            wp_localize_script( 'nabz-messenger-picker', 'NabzMessenger', [
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'pageUrl' => admin_url( 'admin.php?page=nabz-messengers' ),
            ] );
        }
        $custom_meta_url = class_exists( SmsLoginPage::class )
            ? admin_url( 'admin-ajax.php?action=nabz_custom_meta_values&_wpnonce=' . SmsLoginPage::meta_values_nonce() )
            : '';
        wp_localize_script( 'nabz-admin', 'NabzAdmin', [
            'tickUrl'       => admin_url( 'admin-ajax.php?action=nabz_tick&token=' . esc_attr( get_option( 'nabz_settings' )['tick_token'] ?? '' ) ),
            'previewUrl'    => admin_url( 'admin-ajax.php?action=nabz_login_preview&_wpnonce=' . wp_create_nonce( 'nabz_login_preview' ) ),
            'customMetaUrl' => $custom_meta_url,
            'campaignPreviewUrl' => $premium_active ? admin_url( 'admin-ajax.php?action=nabz_campaign_audience_preview' ) : '',
            'campaignMessengerPriceUrl' => $premium_active ? admin_url( 'admin-ajax.php?action=nabz_campaign_messenger_price' ) : '',
            'campaignNonce' => $premium_active ? wp_create_nonce( 'nabz_send_campaign' ) : '',
        ] );
    }
}
