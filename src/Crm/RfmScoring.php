<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

/**
 * Adaptive, deterministic RFM scoring primitives.
 *
 * Frequency and monetary value are ranked against comparable buyers. Recency
 * is deliberately not a population quintile: a customer is late only when the
 * time since their last order exceeds the shop/customer repurchase cycle.
 */
class RfmScoring {
    /** Conservative cold-start prior; replaced gradually by the shop's data. */
    public const DEFAULT_CYCLE_DAYS = 30.0;

    private const MIN_CYCLE_DAYS = 7.0;
    private const MAX_CYCLE_DAYS = 365.0;
    private const STORE_PRIOR_CUSTOMERS = 10.0;
    private const PERSONAL_PRIOR_INTERVALS = 3.0;

    /**
     * Estimate the shop's normal repurchase cycle from repeat buyers.
     *
     * The median makes the estimate robust to unusually fast/slow customers.
     * A ten-customer prior prevents a new shop from being defined by one early
     * repeat purchase; as history grows, the observed cycle takes over.
     *
     * @param array<string,array{frequency:int,first_ts:int,last_ts:int}> $stats
     */
    public static function store_cycle_days( array $stats ): float {
        $cycles = [];
        foreach ( $stats as $row ) {
            $frequency = (int) ( $row['frequency'] ?? 0 );
            $first_ts  = (int) ( $row['first_ts'] ?? 0 );
            $last_ts   = (int) ( $row['last_ts'] ?? 0 );
            if ( $frequency < 2 || $last_ts <= $first_ts ) {
                continue;
            }
            $cycle = ( ( $last_ts - $first_ts ) / DAY_IN_SECONDS ) / ( $frequency - 1 );
            $cycles[] = self::clamp_cycle( $cycle );
        }

        if ( empty( $cycles ) ) {
            return self::DEFAULT_CYCLE_DAYS;
        }

        sort( $cycles, SORT_NUMERIC );
        $count = count( $cycles );
        $middle = intdiv( $count, 2 );
        $median = $count % 2 === 1
            ? $cycles[ $middle ]
            : ( $cycles[ $middle - 1 ] + $cycles[ $middle ] ) / 2;

        $observed_weight = $count / ( $count + self::STORE_PRIOR_CUSTOMERS );
        return self::clamp_cycle(
            $observed_weight * $median
            + ( 1 - $observed_weight ) * self::DEFAULT_CYCLE_DAYS
        );
    }

    /**
     * Blend a repeat buyer's own cadence with the shop cadence.
     *
     * One observed interval is noisy, so it receives 25% weight. More history
     * increases that weight while a 0.5x..2x shop-cycle guard limits outliers.
     *
     * @param array{frequency:int,first_ts:int,last_ts:int} $row
     */
    public static function expected_cycle_days( array $row, float $store_cycle ): float {
        $store_cycle = self::clamp_cycle( $store_cycle );
        $frequency   = (int) ( $row['frequency'] ?? 0 );
        $first_ts    = (int) ( $row['first_ts'] ?? 0 );
        $last_ts     = (int) ( $row['last_ts'] ?? 0 );
        if ( $frequency < 2 || $last_ts <= $first_ts ) {
            return $store_cycle;
        }

        $intervals = $frequency - 1;
        $personal  = self::clamp_cycle(
            ( ( $last_ts - $first_ts ) / DAY_IN_SECONDS ) / $intervals
        );
        $personal_weight = $intervals / ( $intervals + self::PERSONAL_PRIOR_INTERVALS );
        $blended = ( 1 - $personal_weight ) * $store_cycle + $personal_weight * $personal;

        $lower = max( self::MIN_CYCLE_DAYS, $store_cycle * 0.5 );
        $upper = min( self::MAX_CYCLE_DAYS, $store_cycle * 2.0 );
        return max( $lower, min( $upper, $blended ) );
    }

    /**
     * Score days since purchase against the expected cycle (higher is better).
     *
     * 5: within half a cycle, 4: within one cycle, 3: mildly late,
     * 2: substantially late, 1: more than 2.5 cycles late.
     */
    public static function recency_score( int $recency_days, float $expected_cycle ): int {
        $ratio = max( 0, $recency_days ) / max( 1.0, $expected_cycle );
        if ( $ratio <= 0.5 ) {
            return 5;
        }
        if ( $ratio <= 1.0 ) {
            return 4;
        }
        if ( $ratio <= 1.5 ) {
            return 3;
        }
        if ( $ratio <= 2.5 ) {
            return 2;
        }
        return 1;
    }

    /**
     * Frequency scores keep every one-time buyer at F=1, then rank repeat
     * buyers amongst repeat buyers. This stops a large F=1 tie from distorting
     * all remaining buckets.
     *
     * @param array<string,int|float> $values
     * @return array<string,int>
     */
    public static function frequency_scores( array $values ): array {
        $scores  = [];
        $repeats = [];
        foreach ( $values as $key => $value ) {
            if ( (float) $value <= 1.0 ) {
                $scores[ $key ] = 1;
            } else {
                $repeats[ $key ] = $value;
            }
        }
        foreach ( self::quantile_scores( $repeats, true ) as $key => $score ) {
            $scores[ $key ] = max( 2, $score );
        }
        return $scores;
    }

    /**
     * Assign tie-safe 1..5 empirical quintiles.
     *
     * All equal values receive the neutral score 3. For other ties, the whole
     * tie group uses its midpoint rank, so insertion order cannot change a
     * customer's score.
     *
     * @param array<string,int|float> $values
     * @return array<string,int>
     */
    public static function quantile_scores( array $values, bool $higher_is_better ): array {
        $count = count( $values );
        if ( $count === 0 ) {
            return [];
        }

        asort( $values, SORT_NUMERIC );
        $keys   = array_keys( $values );
        $vals   = array_values( $values );
        $scores = [];
        $start  = 0;

        while ( $start < $count ) {
            $end = $start;
            while ( $end + 1 < $count && $vals[ $end + 1 ] == $vals[ $start ] ) {
                $end++;
            }

            // Ranks are one-based; subtracting 0.5 centres each observation.
            $mid_rank   = ( ( $start + 1 ) + ( $end + 1 ) ) / 2;
            $percentile = ( $mid_rank - 0.5 ) / $count;
            $score      = (int) floor( $percentile * 5 ) + 1;
            $score      = max( 1, min( 5, $score ) );
            if ( ! $higher_is_better ) {
                $score = 6 - $score;
            }

            for ( $i = $start; $i <= $end; $i++ ) {
                $scores[ $keys[ $i ] ] = $score;
            }
            $start = $end + 1;
        }

        return $scores;
    }

    private static function clamp_cycle( float $days ): float {
        return max( self::MIN_CYCLE_DAYS, min( self::MAX_CYCLE_DAYS, $days ) );
    }
}
