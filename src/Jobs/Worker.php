<?php
namespace Nabz\Jobs;

defined( 'ABSPATH' ) || exit;

use Nabz\Api\CircuitBreaker;
use Nabz\Settings\Options;
use Nabz\Sms\Sender;
use Nabz\Support\LogFormatter;
use Nabz\Support\Logger;

/**
 * Drains the job queue. Honors:
 *  - tasks_per_minute (min-gap throttling — next job runs only after 60/N seconds since previous)
 *  - circuit breaker (open → re-queue with backoff = breaker cooldown, do not call backend)
 *  - retry/backoff (exponential)
 *  - per-tick budget (count + wall clock)
 */
class Worker {
    private JobManager $jobs;
    private Sender $sender;
    private CircuitBreaker $breaker;

    public function __construct( JobManager $jobs, Sender $sender, CircuitBreaker $breaker ) {
        $this->jobs    = $jobs;
        $this->sender  = $sender;
        $this->breaker = $breaker;
    }

    public function run( int $max_jobs = 25, int $time_budget_seconds = 25 ): void {
        if ( ! Options::delivery_connected() ) {
            return;
        }
        if ( ! $this->jobs->acquire_worker_lock() ) {
            return;
        }

        try {
            $started = time();
            $this->jobs->recover_stuck();

            $rate = max( 1, Options::tasks_per_minute() );
            $min_gap = (int) ceil( 60.0 / $rate );

            for ( $i = 0; $i < $max_jobs; $i++ ) {
                if ( ! Options::delivery_connected() ) {
                    break;
                }
                if ( time() - $started >= $time_budget_seconds ) {
                    break;
                }

                // Min-gap throttle.
                $last = $this->jobs->last_run_unix();
                if ( $last > 0 ) {
                    $wait = ( $last + $min_gap ) - time();
                    if ( $wait > 0 ) {
                        if ( time() - $started + $wait >= $time_budget_seconds ) {
                            break;
                        }
                        sleep( $wait );
                    }
                }

                $job = $this->jobs->claim_next();
                if ( ! $job ) {
                    break;
                }

                $this->execute( $job, $min_gap );
            }
        } finally {
            $this->jobs->release_worker_lock();
        }
    }

    private function execute( array $job, int $min_gap ): void {
        $id          = (int) $job['id'];
        $lock_key    = (string) ( $job['lock_key'] ?? '' );
        $attempts    = (int) $job['attempts'];
        $max         = (int) $job['max_attempts'];
        $payload     = json_decode( (string) $job['payload'], true );
        $payload     = is_array( $payload ) ? $payload : [];

        if ( ( $payload['message_type'] ?? '' ) === 'campaign' ) {
            $phone = \Nabz\Events\Helpers::normalize_phone( (string) ( $payload['customer_number'] ?? '' ) );
            $rule = \Nabz\Crm\CampaignAudiences::contact_rules( [ $phone ] )[ $phone ] ?? null;
            if ( $rule && $rule['permission'] !== 'allowed' ) {
                $this->jobs->fail( $id, 'ارسال تبلیغاتی برای این مخاطب مجاز نیست.', 0, $max, $max );
                return;
            }
        }

        // Breaker open → don't burn an attempt; reschedule after cooldown.
        if ( ! ( (string) $job['job_type'] === 'sms_send' && \Nabz\Sms\GatewaySettings::external() ) && $this->breaker->is_open() ) {
            $this->jobs->reschedule_without_attempt(
                $id,
                $lock_key,
                'breaker_open',
                $this->breaker->cooldown_seconds()
            );
            return;
        }

        try {
            $resp = $this->sender->dispatch( (string) $job['job_type'], $payload );
            if ( ! empty( $resp['ok'] ) ) {
                $result = is_array( $resp['body'] ?? null ) ? $resp['body'] : [];
                $this->jobs->complete( $id, $result );
                Logger::info( 'job_completed', "job #{$id} {$job['job_type']} sent", [
                    'id'       => $id,
                    'job_type' => (string) $job['job_type'],
                    'response' => $resp['body'] ?? null,
                ] );
                return;
            }
            $err = LogFormatter::error(
                (string) ( $resp['error'] ?? 'unknown' ),
                (int) ( $resp['status'] ?? 0 )
            );
            $reason_code = (string) ( $resp['reason_code'] ?? '' );
            $retry_after = max( 0, (int) ( $resp['retry_after_seconds'] ?? 0 ) );
            if ( (int) ( $resp['status'] ?? 0 ) === 402 ) {
                $delay = max( HOUR_IN_SECONDS, $retry_after );
                $this->jobs->reschedule_without_attempt( $id, $lock_key, $err, $delay );
                $campaign_key = isset( $payload['parameters']['campaign_key'] )
                    ? (string) $payload['parameters']['campaign_key']
                    : '';
                if ( (string) ( $payload['message_type'] ?? '' ) === 'campaign' && $campaign_key !== '' ) {
                    $this->jobs->delay_queued_campaign( $campaign_key, $err, $delay );
                }
                Logger::warn( 'job_retry', "job #{$id} waiting for wallet credit: {$err}", [
                    'id'                  => $id,
                    'reason_code'         => 'insufficient_wallet_balance',
                    'retry_after_seconds' => $delay,
                ] );
                return;
            }
            $retryable_policy = in_array( $reason_code, [
                'provider_circuit_open',
                'rate_limit',
            ], true );
            if ( $retryable_policy && $retry_after > 0 ) {
                $this->jobs->reschedule_without_attempt( $id, $lock_key, $err, $retry_after );
                Logger::warn( 'job_retry', "job #{$id} policy delay: {$err}", [
                    'id'                  => $id,
                    'reason_code'         => $reason_code,
                    'retry_after_seconds' => $retry_after,
                ] );
                return;
            }
            // Backend rejected (4xx). Don't loop forever on validation errors.
            $is_validation = isset( $resp['status'] ) && $resp['status'] >= 400 && $resp['status'] < 500 && $resp['status'] !== 429;
            if ( $is_validation ) {
                $this->jobs->fail( $id, $err, 0, $max, $max ); // jump to dead
                Logger::warn( 'job_dead', "job #{$id} dropped: {$err}", [ 'id' => $id, 'job' => $job ] );
                return;
            }
            $this->jobs->fail( $id, $err, $this->backoff( $attempts, $min_gap ), $attempts, $max );
            Logger::warn( 'job_retry', "job #{$id} retry: {$err}", [ 'id' => $id, 'attempts' => $attempts ] );
        } catch ( \Throwable $e ) {
            $err = LogFormatter::error( $e->getMessage() );
            $this->jobs->fail( $id, $err, $this->backoff( $attempts, $min_gap ), $attempts, $max );
            Logger::error( 'job_exception', $err, [ 'id' => $id ] );
        }
    }

    private function backoff( int $attempts, int $min_gap ): int {
        // Exponential with jitter, but never below the configured min-gap.
        $base = min( 600, ( 2 ** max( 1, $attempts ) ) * 5 );
        $jitter = wp_rand( 0, 5 );
        return max( $min_gap, $base + $jitter );
    }
}
