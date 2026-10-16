<?php
namespace Nabz;

defined( 'ABSPATH' ) || exit;

use Nabz\Admin\Menu;
use Nabz\Analytics\RedirectController;
use Nabz\Analytics\Schema as AnalyticsSchema;
use Nabz\Api\CircuitBreaker;
use Nabz\Api\Client;
use Nabz\Cashback\Cart as CashbackCart;
use Nabz\Cashback\Expiry as CashbackExpiry;
use Nabz\Cashback\Frontend as CashbackFrontend;
use Nabz\Cashback\Ledger as CashbackLedger;
use Nabz\Cashback\Lifecycle as CashbackLifecycle;
use Nabz\Cashback\Schema as CashbackSchema;
use Nabz\Cashback\Service as CashbackService;
use Nabz\Crm\RfmCalculator;
use Nabz\Crm\Schema as CrmSchema;
use Nabz\Crm\UserProfile;
use Nabz\Events\CustomerEvents;
use Nabz\Events\OrderEvents;
use Nabz\Auth\BusinessAccount;
use Nabz\Auth\SmsLogin;
use Nabz\Auth\CheckoutOtp;
use Nabz\Events\CartEvents;
use Nabz\Events\CartLinkController;
use Nabz\Events\CashbackNotifications;
use Nabz\Orders\ShipmentNotification;
use Nabz\Admin\OrderTrackingMetaBox;
use Nabz\Jobs\Dispatcher;
use Nabz\Jobs\JobManager;
use Nabz\Jobs\Schema;
use Nabz\Jobs\Worker;
use Nabz\Settings\Options;
use Nabz\Sms\Sender;
use Nabz\Support\Migrator;

class Plugin {
    private static ?Plugin $instance = null;
    private Container $container;
    private bool $booted = false;
    private ?string $daily_refresh_lock_token = null;

    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->container = new Container();
        $this->register_services( $this->container );
    }

    public function container(): Container {
        return $this->container;
    }

    public static function on_activate(): void {
        // The custom schedule must be registered before wp_schedule_event().
        // Activation runs before the normal boot hook, so registering this only
        // inside boot can silently leave low-traffic sites without a tick.
        add_filter( 'cron_schedules', [ self::class, 'cron_schedules' ] );
        Privacy::register();
        // Rename legacy SMART SMS tables/options before installing schemas,
        // otherwise Schema::install() would create empty tables and block the rename.
        Migrator::run();
        Options::purge_legacy_sms_settings();
        Schema::install();
        AnalyticsSchema::install();
        CrmSchema::install();
        CashbackSchema::install();
        if ( ! wp_next_scheduled( 'nabz_tick' ) ) {
            wp_schedule_event( time() + 60, 'nabz_minute', 'nabz_tick' );
        }
        // Customer/RFM refreshes are scheduled as one-shot jobs by the init
        // watchdog below. A recurring event here made low-traffic stores depend
        // on an unreliable WP-Cron cadence and could overlap a manual rebuild.
        // Lite owns short links, customer login and cart recovery.
        add_rewrite_rule( '^ss/([a-zA-Z0-9]{4,12})/?$', 'index.php?nabz_track=$matches[1]', 'top' );
        if ( method_exists( CashbackFrontend::class, 'add_account_endpoint' ) ) {
            CashbackFrontend::add_account_endpoint();
        }
        ( new SmsLogin( self::instance()->container() ) )->add_rewrite();
        ( new CartLinkController() )->add_rewrite();
        do_action( 'nabz_lite_activation_rewrites' );
        flush_rewrite_rules( false );
        delete_option( 'nabz_flush_rewrite_rules' );

        // Trigger the step-by-step onboarding tour on next admin load.
        update_option( 'nabz_onboarding_pending', '1' );
    }

    /** Register Nabz's one-minute queue tick for activation and normal boot. */
    public static function cron_schedules( array $schedules ): array {
        $schedules['nabz_minute'] = [
            'interval' => 60,
            'display'  => __( 'Every minute (Nabz)', 'nabz-lite' ),
        ];
        return $schedules;
    }

    public static function on_deactivate(): void {
        wp_clear_scheduled_hook( 'nabz_tick' );
        wp_clear_scheduled_hook( 'nabz_daily_refresh' );
        wp_clear_scheduled_hook( 'nabz_rfm_recompute' );
        flush_rewrite_rules( false );
    }

    public function boot(): void {
        if ( $this->booted ) {
            return;
        }
        $this->booted = true;

        // Plugin updates do not necessarily run the activation hook. Migrate
        // persisted identifiers before any service reads settings or tables.
        Migrator::run();

        // Privacy exporters, erasers and retention hooks must be registered on
        // every normal request. Registering them only during activation makes
        // the callbacks disappear from WordPress's privacy tools afterwards.
        Privacy::register();

        add_action( 'nabz_rfm_currency_rebuild', [ self::class, 'repair_rfm_currency_units' ] );

        // One-shot migration for installs that miss the analytics table / short-link rewrite.
        $this->maybe_migrate();

        Options::remove_legacy_licensing();

        // Defer inventory reporting until WordPress finishes its initialization.
        add_action( 'init', function (): void {
            // Repair a missing delivery credential for an already signed-in account.
            // The same throttled path also runs from the scheduled worker tick.
            if ( is_admin() && ( ! Options::delivery_connected() || ! Options::get( 'backend_connected', false ) ) ) {
                $this->maybe_verify();
            }
            $this->maybe_daily_inventory_sync();
        } );

        add_filter( 'cron_schedules', [ self::class, 'cron_schedules' ] );
        // Self-heal installs upgraded before the custom schedule was registered,
        // or sites where WP-Cron was cleared. The central watchdog can then wake
        // the standard wp-cron endpoint even when the storefront has no traffic.
        if ( ! wp_next_scheduled( 'nabz_tick' ) ) {
            wp_schedule_event( time() + 60, 'nabz_minute', 'nabz_tick' );
        }

        // Cron tick → kick a non-blocking loopback to admin-ajax to actually run the worker.
        add_action( 'nabz_tick', [ $this, 'fire_tick_loopback' ] );

        // The loopback target.
        add_action( 'wp_ajax_nopriv_nabz_tick', [ $this, 'handle_tick' ] );
        add_action( 'wp_ajax_nabz_tick', [ $this, 'handle_tick' ] );

        // Daily inventory heartbeat.
        add_action( 'nabz_daily_refresh', [ $this, 'refresh_inventory' ] );
        add_action( 'nabz_rfm_recompute', [ self::class, 'run_rfm_recompute' ] );
        add_action( 'woocommerce_order_status_changed', [ self::class, 'schedule_rfm_after_order' ], 90, 3 );
        add_action( 'user_register', [ self::class, 'schedule_rfm_refresh' ], 90 );

        // Optional server-cron endpoint. It uses the same per-install secret as
        // the AJAX loopback and never accepts an anonymous unsigned tick.
        add_action( 'rest_api_init', function () {
            register_rest_route( 'nabz/v1', '/tick', [
                'methods'             => 'POST',
                'permission_callback' => function ( \WP_REST_Request $request ): bool {
                    $token = sanitize_text_field( (string) $request->get_param( 'token' ) );
                    return $token !== '' && hash_equals( $this->tick_token(), $token );
                },
                'callback'            => function ( \WP_REST_Request $request ) {
                    $_REQUEST['token'] = sanitize_text_field( (string) $request->get_param( 'token' ) );
                    $this->handle_tick();
                    return [ 'ok' => true ];
                },
            ] );
        } );

        // The free admin and local CRM are available even before connecting Nabz's
        // messaging service. Paid screens are rendered as locked previews by Menu.
        if ( is_admin() ) {
            ( new Menu( $this->container ) )->register();
            ( new \Nabz\Admin\Onboarding() )->register();
            ( new UserProfile() )->register();
        }

        // Central Nabz account authentication is available in Lite as well as
        // Premium. It is deliberately independent of the installation/license
        // identity, so changing one never silently logs out the other.
        ( new BusinessAccount( $this->container ) )->register();

        // Shared short links must continue resolving for previously sent messages,
        // even when Premium is removed or its subscription expires.
        ( new RedirectController() )->register();
        add_action( 'init', [ self::class, 'maybe_flush_rewrite_rules' ], 99 );

        // Free transactional messaging and the shared local event/data model.
        // Individual dispatchers already fail closed until the backend connection
        // is active; local CRM remains useful without that connection.
        ( new OrderEvents( $this->container ) )->register();
        ( new CustomerEvents( $this->container ) )->register();
        ( new SmsLogin( $this->container ) )->register();
        ( new CheckoutOtp( $this->container ) )->register();
        ( new CartLinkController() )->register();
        ( new CartEvents( $this->container ) )->register();
        ( new \Nabz\Events\AbandonedCartCoupon() )->register();
        ( new CashbackNotifications( $this->container ) )->register();
        $this->container->set( ShipmentNotification::class, static function ( Container $container ): ShipmentNotification {
            return new ShipmentNotification( $container );
        } );
        $shipments = $this->container->get( ShipmentNotification::class );
        $shipments->register();
        ( new \Nabz\Orders\DeliveryEstimate( $this->container ) )->register();
        add_action( 'nabz_order_shipped', static function ( $order ) use ( $shipments ): void {
            $shipments->queue( $order, 'status' );
        } );
        if ( is_admin() ) {
            ( new OrderTrackingMetaBox( $this->container ) )->register();
        }
        // Cashback earning, expiry, wallet redemption and all storefront
        // surfaces belong to Lite and never depend on a Nabz account/license.
        $cashback_service = $this->container->get( CashbackService::class );
        $cashback_cart    = $this->container->get( CashbackCart::class );
        $cashback_cart->register();
        ( new CashbackLifecycle( $cashback_service, $cashback_cart ) )->register();
        ( new CashbackExpiry( $cashback_service ) )->register();
        ( new CashbackFrontend( $cashback_service ) )->register();
        // RFM calculation is local and does not require a subscription.
        add_action( 'nabz_daily_refresh', [ $this, 'run_daily_refresh' ], 10 );

        // The refresh watchdog runs from init and only schedules a one-shot
        // WP-Cron event when the last completed daily pipeline is older than
        // 24 hours.
        // The heavy scan therefore never runs inside a storefront/admin request.
        add_action( 'init', [ $this, 'maybe_schedule_daily_refresh' ], 20 );

        // The paid add-on attaches its hooks here. The base plugin never boots paid
        // execution paths, even though it renders their read-only previews.
        do_action( 'nabz_premium_runtime', $this->container );
    }

    /** Flush on the first request after Premium deactivation, without its rules. */
    public static function maybe_flush_rewrite_rules(): void {
        if ( ! get_option( 'nabz_flush_rewrite_rules', false ) ) {
            return;
        }
        delete_option( 'nabz_flush_rewrite_rules' );
        flush_rewrite_rules( false );
    }

    private function register_services( Container $c ): void {
        $c->set( CircuitBreaker::class, fn () => new CircuitBreaker() );
        $c->set( Client::class,         fn ( $c ) => new Client( $c->get( CircuitBreaker::class ) ) );
        $c->set( JobManager::class,     fn () => new JobManager() );
        $c->set( Sender::class,         fn ( $c ) => new Sender( $c->get( Client::class ) ) );
        $c->set( Dispatcher::class,     fn ( $c ) => new Dispatcher( $c->get( JobManager::class ) ) );
        $c->set( CashbackLedger::class, fn () => new CashbackLedger() );
        $c->set( CashbackService::class, fn ( $c ) => new CashbackService( $c->get( CashbackLedger::class ) ) );
        $c->set( CashbackCart::class, fn ( $c ) => new CashbackCart( $c->get( CashbackService::class ) ) );
        $c->set( Worker::class,         fn ( $c ) => new Worker(
            $c->get( JobManager::class ),
            $c->get( Sender::class ),
            $c->get( CircuitBreaker::class )
        ) );
    }

    /** Fired by WP-Cron each minute. Sends a non-blocking loopback so the worker runs in its own request. */
    public function fire_tick_loopback(): void {
        $url = admin_url( 'admin-ajax.php?action=nabz_tick&token=' . $this->tick_token() );
        wp_remote_post( $url, [
            'timeout'   => 0.1,
            'blocking'  => false,
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- `https_local_ssl_verify` is a WordPress core filter, not a plugin-defined hook.
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
            'body'      => [],
        ] );
    }

    /** Loopback handler. Runs the worker with a soft time budget. */
    public function handle_tick(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A random per-install secret authenticates this non-browser cron endpoint.
        $token = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['token'] ) ) : '';
        if ( ! hash_equals( $this->tick_token(), $token ) && ! current_user_can( 'manage_options' ) ) {
            // also allow a signed REST hit; otherwise silently 200.
            status_header( 200 );
            echo 'denied';
            wp_die();
        }
        // Backend heartbeat — keeps the site marked "online" and refreshes cached
        // connection settings. Throttled to ~10 min so the per-minute tick stays cheap.
        $this->maybe_heartbeat();

        if ( ! Options::delivery_connected() ) {
            if ( wp_doing_ajax() ) {
                wp_send_json_success( [ 'ok' => true, 'delivery_connected' => false ] );
            }
            return;
        }

        /** @var Worker $worker */
        $worker = $this->container->get( Worker::class );
        $worker->run( 25 ); // up to 25 jobs per tick or until budget elapses

        // Periodic maintenance that must run in the same (loopback/heartbeat) request
        // as the worker — e.g. the abandoned-cart sweep. Runs more reliably here than
        // on the raw WP-Cron `nabz_tick` event, which low-traffic sites rarely fire.
        do_action( 'nabz_worker_tick' );

        if ( wp_doing_ajax() ) {
            wp_send_json_success( [ 'ok' => true ] );
        }
    }

    private function tick_token(): string {
        // Per-install, never exposed publicly.
        $tok = Options::get( 'tick_token', '' );
        if ( ! $tok ) {
            $tok = wp_generate_password( 32, false, false );
            Options::set( 'tick_token', $tok );
        }
        return (string) $tok;
    }

    private function maybe_migrate(): void {
        $current = (int) Options::get( 'db_version', 0 );
        if ( $current >= 18 ) return;

        if ( $current < 11 ) {
            if ( $current < 3 ) {
                // v3: brand rename SMART SMS -> Nabz. Runs first so options/tables are in place
                // before anything reads them. Idempotent if on_activate already migrated.
                Migrator::run();
            }

            // Schemas use dbDelta and are idempotent — running them creates any table
            // or column missing for this install's version:
            //   v3 → nabz_clicks, v4 → nabz_rfm,
            //   v5 → nabz_attribution (analytics) + nabz_automation_runs (crm) for P1,
            //   v6 → cart_items column on nabz_abandoned_carts (frictionless recovery),
            //   v9 → remove the retired checkout account-fields setting,
            //   v10 → requeue recent jobs blocked by the retired consent rule,
            //   v11 → persist the first-attempt marker used by immutable one-shot jobs,
            //   v14 → switch the daily customer refresh to an init watchdog,
            //   v15 → add indexes for customer frequency/date filters.
            Schema::install();
            AnalyticsSchema::install();
            CrmSchema::install();
            Options::purge_legacy_sms_settings();
            $jobs = new JobManager();
            $jobs->retire_legacy_sms_jobs();
            $jobs->backfill_first_attempted_at();
            if ( $current < 10 ) {
                $recovered = $jobs->retry_retired_consent_failures();
                if ( is_wp_error( $recovered ) ) {
                    return;
                }
            }
            Options::set( 'db_version', 11 );
            $current = 11;

            // A new rewrite endpoint shipped (/ss in v3, /nbz-cart in v6) → flush once.
            add_action( 'init', static function () {
                flush_rewrite_rules( false );
            }, 99 );
        }

        // v12: rebuild the derived RFM cache once so historical IRR and IRT
        // orders are stored in one unit. Use cron to keep plugin boot fast on
        // large stores; the version is advanced only after a successful run.
        if ( $current < 12 ) {
            if ( ! wp_next_scheduled( 'nabz_rfm_currency_rebuild' ) ) {
                wp_schedule_single_event( time() + 30, 'nabz_rfm_currency_rebuild' );
            }
            return;
        }

        // v13: use the full per-site backend allowance. Existing installations
        // stored the old value explicitly, so changing defaults alone is not enough.
        if ( $current < 13 ) {
            Options::set( 'tasks_per_minute', 60 );
            Options::set( 'db_version', 13 );
            $current = 13;
        }

        // v14: replace the recurring customer refresh event with the init
        // watchdog. Clear only once during migration; later init requests must
        // not clear the one-shot event they just scheduled.
        if ( $current < 14 ) {
            wp_clear_scheduled_hook( 'nabz_daily_refresh' );
            Options::set( 'last_customer_refresh', 0 );
            Options::set( 'last_daily_refresh', 0 );
            Options::set( 'db_version', 14 );
            $current = 14;
        }

        // v15: add indexes used by the customer date/frequency filters. Run
        // dbDelta once so existing installations receive the same schema as
        // fresh activations without touching any customer data.
        if ( $current < 15 ) {
            CrmSchema::install();
            Options::set( 'db_version', 15 );
            $current = 15;
        }

        // v16: add the free store-owned cashback ledger. This is additive and
        // never modifies WooCommerce orders or the external Nabz SMS wallet.
        if ( $current < 16 ) {
            CashbackSchema::install();
            // The My Account wallet is a new rewrite endpoint. Flush once on
            // init, after Frontend has registered `cashback`, so upgraded sites
            // do not require a manual permalink save.
            update_option( 'nabz_flush_rewrite_rules', '1', false );
            Options::set( 'db_version', 16 );
        }

        // v17: associate tracking links with one idempotent send. A pending
        // link has no sent_at until the backend accepts the actual message.
        if ( $current < 17 ) {
            AnalyticsSchema::install();
            Options::set( 'db_version', 17 );
        }

        // v18: Lite owns abandoned-cart storage and login/recovery rewrites.
        // dbDelta preserves any carts created by earlier Premium versions.
        Schema::install();
        update_option( 'nabz_flush_rewrite_rules', '1', false );
        Options::set( 'db_version', 18 );
    }

    public static function repair_rfm_currency_units(): void {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return;
        }
        $result = ( new RfmCalculator() )->recompute();
        if ( empty( $result['skipped'] ) && empty( $result['failed'] ) && (int) Options::get( 'db_version', 0 ) < 12 ) {
            Options::set( 'db_version', 12 );
        }
    }

    /**
     * Schedule the customer refresh at most once per 24 hours from init.
     *
     * This is deliberately a one-shot WP-Cron event rather than a recurring
     * event. The cheap staleness check runs on normal requests, while the full
     * WooCommerce order scan runs in a separate cron request and never blocks a
     * storefront or the customers admin page.
     */
    public function maybe_schedule_daily_refresh(): void {
        if ( ! function_exists( 'wc_get_orders' ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
            return;
        }
        // Let older one-shot migrations (notably the currency rebuild) finish
        // before the new customer scheduler starts another full scan.
        if ( (int) Options::get( 'db_version', 0 ) < 15 ) {
            return;
        }

        $last = (int) Options::get( 'last_daily_refresh', 0 );
        if ( $last > 0 && ( time() - $last ) < DAY_IN_SECONDS ) {
            return;
        }
        $scheduled = function_exists( 'wp_get_scheduled_event' )
            ? wp_get_scheduled_event( 'nabz_daily_refresh' )
            : null;
        if ( $scheduled && ! empty( $scheduled->schedule ) ) {
            // Remove a recurring event left by <=1.1.10 upgrades. New events
            // are intentionally one-shot and must remain scheduled.
            wp_clear_scheduled_hook( 'nabz_daily_refresh' );
            $scheduled = null;
        }
        if ( $scheduled || wp_next_scheduled( 'nabz_daily_refresh' ) ) {
            // Retry the non-blocking loopback on later traffic when a hosting
            // firewall dropped the first spawn attempt.
            $due_at = $scheduled && isset( $scheduled->timestamp )
                ? (int) $scheduled->timestamp
                : (int) wp_next_scheduled( 'nabz_daily_refresh' );
            if ( $due_at > 0 && $due_at <= time() && function_exists( 'spawn_cron' ) ) {
                spawn_cron( time() );
            }
            return;
        }

        // Run the job in a separate, non-blocking cron request immediately.
        // If loopback is unavailable, the due single event is still picked up
        // by the next normal WordPress cron opportunity.
        $now = time();
        wp_schedule_single_event( $now, 'nabz_daily_refresh' );
        if ( function_exists( 'spawn_cron' ) ) {
            spawn_cron( $now );
        }
    }

    /** Run the expensive daily pipeline behind a cross-request lock. */
    public function run_daily_refresh(): void {
        $last = (int) Options::get( 'last_daily_refresh', 0 );
        if ( $last > 0 && ( time() - $last ) < DAY_IN_SECONDS ) {
            // A previous one-shot event (or an overlapping cron runner) has
            // already completed today's maintenance pipeline.
            return;
        }
        if ( ! $this->acquire_daily_refresh_lock() ) {
            return;
        }

        try {
            $customer_last = (int) Options::get( 'last_customer_refresh', 0 );
            if ( $customer_last <= 0 || ( time() - $customer_last ) >= DAY_IN_SECONDS ) {
                $result = ( new RfmCalculator() )->recompute();
                if ( ! empty( $result['skipped'] ) || ! empty( $result['failed'] ) ) {
                    return;
                }
                Options::set( 'last_customer_refresh', time() );
            }
            Options::set( 'last_daily_refresh', time() );
        } finally {
            $this->release_daily_refresh_lock();
        }
    }

    /** Async handler used by the admin «recompute now» button. */
    public static function run_rfm_recompute(): void {
        $result = ( new RfmCalculator() )->recompute();
        if ( empty( $result['skipped'] ) && empty( $result['failed'] ) ) {
            Options::set( 'last_customer_refresh', time() );
        } elseif ( ( $result['failed'] ?? '' ) !== 'storage_engine' ) {
            self::schedule_rfm_refresh();
        }
    }

    public static function schedule_rfm_after_order( $order_id, string $from, string $to ): void {
        $paid = function_exists( 'wc_get_is_paid_statuses' ) ? wc_get_is_paid_statuses() : [ 'completed', 'processing' ];
        if ( in_array( $from, $paid, true ) || in_array( $to, $paid, true ) ) {
            self::schedule_rfm_refresh();
        }
    }

    /** Debounce new purchases/registrations into one background rebuild. */
    public static function schedule_rfm_refresh(): void {
        if ( ! wp_next_scheduled( 'nabz_rfm_recompute' ) ) {
            wp_schedule_single_event( time() + 60, 'nabz_rfm_recompute' );
        }
    }

    private function acquire_daily_refresh_lock(): bool {
        $now      = time();
        $existing = get_option( 'nabz_daily_refresh_lock', false );
        if ( is_array( $existing ) && (int) ( $existing['expires'] ?? 0 ) > $now ) {
            return false;
        }
        if ( false !== $existing ) {
            delete_option( 'nabz_daily_refresh_lock' );
        }
        $token = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( 'nabz_daily_', true );
        if ( ! add_option( 'nabz_daily_refresh_lock', [ 'token' => $token, 'expires' => $now + 1800 ], '', 'no' ) ) {
            return false;
        }
        $this->daily_refresh_lock_token = $token;
        return true;
    }

    private function release_daily_refresh_lock(): void {
        if ( $this->daily_refresh_lock_token === null ) {
            return;
        }
        $current = get_option( 'nabz_daily_refresh_lock', false );
        if ( is_array( $current ) && (string) ( $current['token'] ?? '' ) === $this->daily_refresh_lock_token ) {
            delete_option( 'nabz_daily_refresh_lock' );
        }
        $this->daily_refresh_lock_token = null;
    }

    public function refresh_inventory(): void {
        /** @var Client $client */
        $client = $this->container->get( Client::class );
        // Report liveness and package inventory; refresh delivery and wallet settings.
        $client->announce();
    }

    /** Retry connection telemetry after a transient backend failure. */
    private function maybe_verify(): void {
        if ( ! BusinessAccount::is_authenticated() ) {
            return;
        }
        $last = (int) Options::get( 'last_verify_attempt', 0 );
        if ( ( time() - $last ) < 2 * MINUTE_IN_SECONDS ) {
            return;
        }
        Options::set( 'last_verify_attempt', time() );
        if ( strlen( trim( (string) Options::get( 'installation_token', '' ) ) ) < 8 ) {
            ( new BusinessAccount( $this->container ) )->refresh_context();
            return;
        }
        /** @var Client $client */
        $client = $this->container->get( Client::class );
        $client->announce();
    }

    /** Throttled backend heartbeat (~10 min). Runs inside the worker loopback. */
    private function maybe_heartbeat(): void {
        if ( strlen( trim( (string) Options::get( 'installation_token', '' ) ) ) < 8 ) {
            $this->maybe_verify();
            return;
        }
        // Throttle on the attempt time (not last success) so a down backend isn't
        // hit every minute; the CircuitBreaker is the second line of defence.
        $last = (int) Options::get( 'last_heartbeat_attempt', 0 );
        if ( ( time() - $last ) < 10 * MINUTE_IN_SECONDS ) {
            return;
        }
        Options::set( 'last_heartbeat_attempt', time() );
        /** @var Client $client */
        $client = $this->container->get( Client::class );
        $client->announce();
    }

    /** Catch up a missed daily cron on the first request after 24 hours. */
    private function maybe_daily_inventory_sync(): void {
        if ( (string) Options::get( 'installation_token', '' ) === '' ) {
            return;
        }
        $last = (int) Options::get( 'last_inventory_sync', 0 );
        $changed = (string) Options::get( 'last_inventory_hash', '' ) !== md5( (string) wp_json_encode( Client::inventory() ) );
        if ( ! $changed && $last > 0 && ( time() - $last ) < DAY_IN_SECONDS ) {
            return;
        }
        Options::set( 'last_inventory_sync', time() );
        /** @var Client $client */
        $client = $this->container->get( Client::class );
        $client->announce();
    }
}
