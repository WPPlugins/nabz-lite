<?php
namespace Nabz\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Date helpers. Datetimes are stored in the DB as UTC (current_time('mysql', true)),
 * so admin-facing dates are converted to Tehran time and the Jalali (Shamsi) calendar.
 */
class Dates {
    private const TZ = 'Asia/Tehran';

    private const JMONTHS = [
        'فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور',
        'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند',
    ];

    /** Convert ASCII digits in a string to Persian digits. */
    public static function fa_digits( string $s ): string {
        return strtr( $s, [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ] );
    }

    /**
     * Label a Gregorian year-month ("2025-11") as a Jalali month + year with a
     * Persian month name and Persian digits, e.g. «آبان ۱۴۰۴». Input is treated
     * as wall-clock (no timezone shift) — suitable for the cohort chart, whose
     * months come from DATE_FORMAT(...). Unparseable input is returned as-is.
     */
    public static function jalali_month_label( string $ym ): string {
        if ( ! preg_match( '/^(\d{4})-(\d{1,2})/', trim( $ym ), $m ) ) {
            return $ym;
        }
        [ $jy, $jm ] = self::gregorian_to_jalali( (int) $m[1], (int) $m[2], 1 );
        return self::JMONTHS[ $jm - 1 ] . ' ' . self::fa_digits( (string) $jy );
    }

    /**
     * Format a *local* (Tehran wall-clock) "Y-m-d" or "Y-m-d H:i:s" datetime as a
     * Jalali date with Persian digits, WITHOUT any timezone shift. Use this for
     * values already stored in local time (clicks.sent_at / last_clicked_at,
     * attribution.attributed_at). Empty/unparseable input → '' / as-is.
     */
    public static function jalali_local( string $local_mysql, bool $with_time = false ): string {
        $local_mysql = trim( $local_mysql );
        if ( $local_mysql === '' || strpos( $local_mysql, '0000-00-00' ) === 0 ) {
            return '';
        }
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/', $local_mysql, $m ) ) {
            return $local_mysql;
        }
        [ $jy, $jm, $jd ] = self::gregorian_to_jalali( (int) $m[1], (int) $m[2], (int) $m[3] );
        $out = sprintf( '%04d/%02d/%02d', $jy, $jm, $jd );
        if ( $with_time && isset( $m[4] ) ) {
            $out .= ' ' . $m[4] . ':' . $m[5] . ( isset( $m[6] ) && $m[6] !== '' ? ':' . $m[6] : '' );
        }
        return self::fa_digits( $out );
    }

    /**
     * Format a UTC "Y-m-d H:i:s" datetime as a Jalali date + Tehran time using
     * Latin digits, e.g. «1405/03/25 20:56:01». Empty input → ''.
     */
    public static function jalali( string $utc_mysql, bool $with_time = true ): string {
        $utc_mysql = trim( $utc_mysql );
        if ( $utc_mysql === '' || $utc_mysql === '0000-00-00 00:00:00' ) {
            return '';
        }
        try {
            $dt = new \DateTime( $utc_mysql, new \DateTimeZone( 'UTC' ) );
            $dt->setTimezone( new \DateTimeZone( self::TZ ) );
        } catch ( \Exception $e ) {
            return $utc_mysql;
        }

        [ $jy, $jm, $jd ] = self::gregorian_to_jalali(
            (int) $dt->format( 'Y' ),
            (int) $dt->format( 'n' ),
            (int) $dt->format( 'j' )
        );

        $out = sprintf( '%04d/%02d/%02d', $jy, $jm, $jd );
        if ( $with_time ) {
            $out .= ' ' . $dt->format( 'H:i:s' );
        }
        return $out;
    }

    /** Convert a Gregorian date to Jalali. Returns [year, month, day]. */
    private static function gregorian_to_jalali( int $gy, int $gm, int $gd ): array {
        $g_d_m = [ 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 ];
        $gy2   = ( $gm > 2 ) ? ( $gy + 1 ) : $gy;
        $days  = 355666 + ( 365 * $gy ) + intdiv( $gy2 + 3, 4 ) - intdiv( $gy2 + 99, 100 )
               + intdiv( $gy2 + 399, 400 ) + $gd + $g_d_m[ $gm - 1 ];
        $jy    = -1595 + ( 33 * intdiv( $days, 12053 ) );
        $days %= 12053;
        $jy   += 4 * intdiv( $days, 1461 );
        $days %= 1461;
        if ( $days > 365 ) {
            $jy  += intdiv( $days - 1, 365 );
            $days = ( $days - 1 ) % 365;
        }
        if ( $days < 186 ) {
            $jm = 1 + intdiv( $days, 31 );
            $jd = 1 + ( $days % 31 );
        } else {
            $jm = 7 + intdiv( $days - 186, 30 );
            $jd = 1 + ( ( $days - 186 ) % 30 );
        }
        return [ $jy, $jm, $jd ];
    }
}
