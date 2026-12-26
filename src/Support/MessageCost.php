<?php
namespace Nabz\Support;

defined( 'ABSPATH' ) || exit;

/** Settled SMS fees are stored in rials and displayed in toman. */
final class MessageCost {
    public static function billed_irr( array $entry ): ?int {
        if ( ! in_array( $entry['status'] ?? '', [ 'sent', 'delivered', 'failed', 'failed_final' ], true ) ) {
            return null;
        }

        $amount = $entry['billed_amount_irr'] ?? null;
        if ( ! is_int( $amount ) && ( ! is_string( $amount ) || ! ctype_digit( $amount ) ) ) {
            return null;
        }

        return (int) $amount >= 0 ? (int) $amount : null;
    }

    public static function format_toman( ?int $rials ): string {
        return $rials === null ? '—' : number_format_i18n( $rials / 10, $rials % 10 === 0 ? 0 : 1 );
    }
}
