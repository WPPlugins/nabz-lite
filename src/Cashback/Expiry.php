<?php
namespace Nabz\Cashback;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;

/** Runs expiry in batches and emits one grouped reminder per customer/date. */
final class Expiry {
    private Service $service;

    public function __construct( Service $service ) {
        $this->service = $service;
    }

    public function register(): void {
        add_action( 'nabz_daily_refresh', [ $this, 'run' ], 30 );
        add_action( 'nabz_register_tasks', function ( \Nabz\Jobs\Scheduler $scheduler ): void {
            $scheduler->register( 'cashback_expiry', [ $this, 'run' ], DAY_IN_SECONDS, 30 );
        } );
    }

    public function run(): void {
        // Expiry remains enforceable even while the merchant has temporarily
        // disabled new earning. Existing grants keep the promise recorded when
        // they were created.
        for ( $batch = 0; $batch < 20; $batch++ ) {
            $result = $this->service->expire_all_due( null, 100 );
            if ( is_wp_error( $result ) ) {
                throw new \RuntimeException( $result->get_error_code() );
            }
            $count = is_array( $result ) ? (int) ( $result['processed'] ?? 0 ) : 0;
            if ( $count < 100 || empty( $result['has_more'] ) ) {
                break;
            }
        }

        $days = max( 0, min( 30, (int) Options::get( 'cashback_expiry_reminder_days', 3 ) ) );
        if ( $days <= 0 || ! has_action( 'nabz_cashback_expiring' ) || ! method_exists( $this->service, 'expiring_grants' ) ) {
            return;
        }

        $rows = $this->service->expiring_grants( $days, 500 );
        if ( ! is_array( $rows ) || ! $rows ) {
            return;
        }

        $groups = [];
        foreach ( $rows as $row ) {
            $user_id    = (int) ( $row['user_id'] ?? 0 );
            $grant_id   = (int) ( $row['id'] ?? $row['grant_id'] ?? 0 );
            $amount_irr = (int) ( $row['remaining_irr'] ?? $row['amount_irr'] ?? 0 );
            $expires_at = (string) ( $row['expires_at'] ?? '' );
            if ( $user_id <= 0 || $grant_id <= 0 || $amount_irr <= 0 || $expires_at === '' ) {
                continue;
            }
            $key = $user_id . '|' . substr( $expires_at, 0, 10 );
            if ( ! isset( $groups[ $key ] ) ) {
                $groups[ $key ] = [
                    'user_id'    => $user_id,
                    'amount_irr' => 0,
                    'balance_irr' => max( 0, (int) ( $row['balance_irr'] ?? 0 ) ),
                    'expires_at' => $expires_at,
                    'grant_ids'  => [],
                ];
            }
            $groups[ $key ]['amount_irr'] += $amount_irr;
            $groups[ $key ]['grant_ids'][] = $grant_id;
            if ( strcmp( $expires_at, $groups[ $key ]['expires_at'] ) < 0 ) {
                $groups[ $key ]['expires_at'] = $expires_at;
            }
        }

        foreach ( $groups as $group ) {
            // The delivery listener owns claiming these grants. It may mark
            // them only after its durable queue operation returns a job id;
            // null/failed queue attempts must remain eligible for a later run.
            $payload = [
                'user_id'     => (int) $group['user_id'],
                'amount_irr'  => (int) $group['amount_irr'],
                'balance_irr' => (int) $group['balance_irr'],
                'expires_at'  => (string) $group['expires_at'],
                'grant_ids'   => array_values( array_map( 'intval', $group['grant_ids'] ) ),
                'window'      => $days . 'd',
            ];
            do_action(
                'nabz_cashback_expiring',
                (int) $group['user_id'],
                (int) $group['amount_irr'],
                (string) $group['expires_at'],
                $payload
            );
        }
    }
}
