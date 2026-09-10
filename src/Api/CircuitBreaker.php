<?php
namespace Nabz\Api;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;

/**
 * Three-state circuit breaker. State persisted in wp_options so all PHP requests
 * see the same picture. Used by every outbound call to the FastAPI backend.
 */
class CircuitBreaker {
    public const STATE_CLOSED    = 'closed';
    public const STATE_OPEN      = 'open';
    public const STATE_HALF_OPEN = 'half_open';

    private int $failure_threshold;
    private int $cooldown_seconds;
    private string $option;

    public function __construct( int $failure_threshold = 5, int $cooldown_seconds = 60 ) {
        $this->failure_threshold = $failure_threshold;
        $this->cooldown_seconds  = $cooldown_seconds;
        $this->option            = 'nabz_breaker';
    }

    private function state(): array {
        $s = get_option( $this->option, [] );
        if ( ! is_array( $s ) ) {
            $s = [];
        }
        return array_merge( [
            'state'        => self::STATE_CLOSED,
            'failures'     => 0,
            'opened_at'    => 0,
        ], $s );
    }

    private function save( array $s ): void {
        update_option( $this->option, $s, false );
    }

    public function status(): array {
        $s = $this->state();
        $s['cooldown_seconds'] = $this->cooldown_seconds;
        return $s;
    }

    /** True if a call should be allowed through. */
    public function allow(): bool {
        $s = $this->state();
        if ( $s['state'] === self::STATE_OPEN ) {
            if ( ( time() - (int) $s['opened_at'] ) >= $this->cooldown_seconds ) {
                $s['state'] = self::STATE_HALF_OPEN;
                $this->save( $s );
                return true; // allow a single probe
            }
            return false;
        }
        return true;
    }

    public function record_success(): void {
        $s = $this->state();
        $this->save( [ 'state' => self::STATE_CLOSED, 'failures' => 0, 'opened_at' => 0 ] );
        unset( $s );
    }

    public function record_failure(): void {
        $s = $this->state();
        $s['failures'] = (int) $s['failures'] + 1;
        if ( $s['state'] === self::STATE_HALF_OPEN || $s['failures'] >= $this->failure_threshold ) {
            $s['state']     = self::STATE_OPEN;
            $s['opened_at'] = time();
        }
        $this->save( $s );
    }

    public function cooldown_seconds(): int {
        return $this->cooldown_seconds;
    }

    public function is_open(): bool {
        return $this->state()['state'] === self::STATE_OPEN;
    }
}
