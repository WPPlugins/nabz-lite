<?php
namespace Nabz\Jobs;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;
use Nabz\Support\Logger;

/** Traffic-driven persistent maintenance and delivery, independent of WP-Cron. */
final class Scheduler {
    private JobManager $jobs;
    private Worker $worker;
    private $dispatch;
    private array $tasks = [];
    private bool $running = false;
    private bool $initialized = false;
    private const DISPATCH = 'nabz_runner_dispatch';

    public function __construct( JobManager $jobs, Worker $worker, callable $dispatch ) {
        $this->jobs = $jobs;
        $this->worker = $worker;
        $this->dispatch = $dispatch;
    }

    public function register( string $name, callable $callback, int $interval = 0, int $priority = 10, string $last_key = '' ): void {
        $this->tasks[ $name ] = compact( 'callback', 'interval', 'priority', 'last_key' );
    }

    public function enqueue( string $name, int $delay = 0, bool $include_running = false, bool $expedite = true ): ?int {
        return $this->jobs->enqueue_maintenance( 'maintenance_' . $name, $delay, $include_running, $expedite );
    }

    public function on_init(): void {
        $this->initialized = true;
        $this->migrate_cron();
        $this->schedule_due();
    }

    private function last_success( string $name ): int {
        $task = $this->tasks[ $name ];
        if ( $task['last_key'] !== '' ) {
            return (int) Options::get( $task['last_key'], 0 );
        }
        // Respect the previous daily cadence during the first upgrade only.
        $fallback = $task['interval'] === DAY_IN_SECONDS ? (int) Options::get( 'last_daily_refresh', 0 ) : 0;
        $last = get_option( 'nabz_task_last_' . $name, false );
        if ( $last === false ) {
            add_option( 'nabz_task_last_' . $name, $fallback, '', 'no' );
            $last = get_option( 'nabz_task_last_' . $name, $fallback );
        }
        return (int) $last;
    }

    public function schedule_due(): void {
        if ( (int) Options::get( 'db_version', 0 ) < 15 || ! function_exists( 'wc_get_orders' ) ) {
            return;
        }
        uasort( $this->tasks, static fn ( array $a, array $b ): int => $a['priority'] <=> $b['priority'] );
        foreach ( $this->tasks as $name => $task ) {
            if ( $task['interval'] > 0 && time() - $this->last_success( $name ) >= $task['interval'] ) {
                // Repeated traffic must not erase a failed task's retry delay.
                $this->enqueue( $name, 0, true, false );
            }
        }
    }

    /** Transfer owned events before clearing them; failed inserts remain recoverable. */
    public function migrate_cron(): void {
        if ( get_option( 'nabz_native_scheduler_migrated', false ) ) {
            return;
        }
        $hooks = [
            'nabz_rfm_recompute' => [ 'rfm' ],
            'nabz_rfm_currency_rebuild' => [ 'currency_rebuild' ],
            'nabz_daily_refresh' => array_keys( array_filter( $this->tasks, static fn ( array $task ): bool => $task['interval'] === DAY_IN_SECONDS ) ),
            'nabz_tick' => [ 'pulse' ],
        ];
        foreach ( $hooks as $hook => $names ) {
            $event = wp_get_scheduled_event( $hook );
            if ( ! $event ) {
                continue;
            }
            foreach ( $names as $name ) {
                if ( ! $this->enqueue( $name, max( 0, (int) $event->timestamp - time() ), true, false ) ) {
                    return;
                }
            }
            $cleared = wp_clear_scheduled_hook( $hook, [], true );
            if ( is_wp_error( $cleared ) || $cleared === false ) {
                return;
            }
        }
        update_option( 'nabz_native_scheduler_migrated', 1, false );
    }

    private function types(): array {
        return array_map( static fn ( string $name ): string => 'maintenance_' . $name, array_keys( $this->tasks ) );
    }

    private function next_due(): ?int {
        return $this->jobs->next_available_at( $this->types(), Options::delivery_connected() );
    }

    /** Small atomic dispatch lease; compare-and-delete protects newer claims. */
    private function reserve_dispatch(): ?array {
        global $wpdb;
        $previous = get_option( self::DISPATCH, false );
        if ( is_array( $previous ) && (int) $previous['expires'] > time() ) {
            return null;
        }
        if ( $previous !== false ) {
            $removed = $wpdb->delete( $wpdb->options, [ 'option_name' => self::DISPATCH, 'option_value' => maybe_serialize( $previous ) ], [ '%s', '%s' ] );
            if ( $removed !== 1 ) {
                return null;
            }
            wp_cache_delete( self::DISPATCH, 'options' );
        }
        $lease = [ 'expires' => time() + 90, 'sent_at' => microtime( true ) ];
        if ( ! add_option( self::DISPATCH, $lease, '', 'no' ) ) {
            return null;
        }
        return [ 'lease' => $lease, 'previous' => $previous ];
    }

    private function release_dispatch( array $lease ): void {
        global $wpdb;
        $wpdb->delete( $wpdb->options, [ 'option_name' => self::DISPATCH, 'option_value' => maybe_serialize( $lease ) ], [ '%s', '%s' ] );
        wp_cache_delete( self::DISPATCH, 'options' );
    }

    /** New jobs queued after init (checkout/admin-post) are also discovered here. */
    public function on_shutdown(): void {
        if ( ! $this->initialized || $this->running || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            return;
        }
        // The signed endpoint itself owns its handoff; never fork on denied ticks.
        if ( wp_doing_ajax() && (string) ( $_REQUEST['action'] ?? '' ) === 'nabz_tick' ) {
            return;
        }
        $this->wake();
    }

    private function wake(): void {
        $due = $this->next_due();
        if ( $due === null || $due > time() + MINUTE_IN_SECONDS ) {
            return;
        }
        $reservation = $this->reserve_dispatch();
        if ( ! $reservation ) {
            return;
        }
        $previous = $reservation['previous'];
        $started = (float) get_option( 'nabz_runner_started_at', 0 );
        // A host may accept a non-blocking POST but never deliver it to PHP.
        // Later traffic then drains locally at shutdown instead of stalling forever.
        if ( is_array( $previous ) && $started < (float) $previous['sent_at'] ) {
            $this->release_dispatch( $reservation['lease'] );
            if ( function_exists( 'fastcgi_finish_request' ) ) {
                fastcgi_finish_request();
            }
            $this->run( false );
            return;
        }
        $result = call_user_func( $this->dispatch );
        if ( is_wp_error( $result ) ) {
            $this->release_dispatch( $reservation['lease'] );
            $this->run( false );
        }
    }

    /** Soft batch budget; a single atomic RFM rebuild may take longer. */
    public function run( bool $allow_wait = true ): void {
        if ( $this->running || ! $this->jobs->acquire_runner_lock() ) {
            return;
        }
        $this->running = true;
        ignore_user_abort( true );
        update_option( 'nabz_runner_started_at', microtime( true ), false );
        $lease = get_option( self::DISPATCH, false );
        try {
            if ( $allow_wait ) {
                $due = $this->next_due();
                if ( $due !== null && $due > time() ) {
                    sleep( min( 20, $due - time() ) );
                }
            }
            $owns_worker = $this->run_maintenance();
            // Delivery keeps its existing connection, mutex, rate and breaker rules.
            $this->worker->run( 25, 20 );
            $this->update_daily_success();
        } finally {
            $this->running = false;
            if ( is_array( $lease ) ) {
                $this->release_dispatch( $lease );
            }
            $this->jobs->release_runner_lock();
        }
        if ( $allow_wait && $owns_worker ) {
            $this->wake();
        }
    }

    private function run_maintenance(): bool {
        if ( ! $this->jobs->acquire_worker_lock() ) {
            return false;
        }
        try {
            $this->jobs->recover_stuck();
            $started = time();
            for ( $count = 0; $count < 12 && time() - $started < 20; $count++ ) {
                $job = $this->jobs->claim_next( $this->types() );
                if ( ! $job ) {
                    break;
                }
                $name = substr( $job['job_type'], strlen( 'maintenance_' ) );
                try {
                    $result = call_user_func( $this->tasks[ $name ]['callback'] );
                    if ( is_wp_error( $result ) ) {
                        throw new \RuntimeException( $result->get_error_code() );
                    }
                    if ( $result === false ) {
                        throw new \RuntimeException( 'maintenance_failed' );
                    }
                    update_option( 'nabz_task_last_' . $name, time(), false );
                    $this->jobs->complete( (int) $job['id'] );
                } catch ( \Throwable $error ) {
                    $attempt = (int) $job['attempts'];
                    $delay = min( 1800, 60 * ( 2 ** min( 5, max( 0, $attempt - 1 ) ) ) );
                    $this->jobs->fail( (int) $job['id'], $error->getMessage(), $delay, $attempt, 2147483647 );
                    Logger::warn( 'maintenance_retry', $error->getMessage(), [ 'task' => $name, 'id' => (int) $job['id'], 'retry_after' => $delay, 'error' => $error->getMessage() ] );
                }
            }
        } finally {
            $this->jobs->release_worker_lock();
        }
        return true;
    }

    private function update_daily_success(): void {
        $oldest = null;
        foreach ( $this->tasks as $name => $task ) {
            if ( $task['interval'] !== DAY_IN_SECONDS ) {
                continue;
            }
            $last = $this->last_success( $name );
            if ( time() - $last >= DAY_IN_SECONDS ) {
                return;
            }
            $oldest = $oldest === null ? $last : min( $oldest, $last );
        }
        if ( $oldest !== null ) {
            Options::set( 'last_daily_refresh', $oldest );
        }
    }
}
