<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

/**
 * Tiny money formatter: always «<amount> <currency>» (amount first, symbol on
 * the right), e.g. «۷٬۳۲۴٬۴۵۱ تومان». Currency-aware via WooCommerce when
 * available, with «تومان» as the fallback symbol.
 */
class Money {
    private const RIAL_FACTORS = [
        'IRR'  => 1.0,
        'IRT'  => 10.0,
        'IRHR' => 1000.0,
        'IRHT' => 10000.0,
    ];

    public static function to_rials( float $amount, string $currency ): ?float {
        $factor = self::RIAL_FACTORS[ strtoupper( trim( $currency ) ) ] ?? null;
        return $factor === null ? null : $amount * $factor;
    }

    /**
     * Convert an order amount to the store's current Iranian currency unit.
     *
     * WooCommerce keeps the currency code on every order. A store can therefore
     * contain historical IRR orders beside newer IRT orders after changing its
     * currency setting. Aggregating the raw totals would make the IRR rows look
     * ten times larger in a toman report.
     */
    public static function to_store_currency( float $amount, string $order_currency ): float {
        $store_currency = function_exists( 'get_woocommerce_currency' )
            ? (string) get_woocommerce_currency()
            : $order_currency;

        return self::convert_iranian_currency( $amount, $order_currency, $store_currency );
    }

    /**
     * Convert between the Iranian currency codes commonly stored by
     * WooCommerce and Persian WooCommerce extensions.
     */
    public static function convert_iranian_currency( float $amount, string $from, string $to ): float {
        $from = strtoupper( trim( $from ) );
        $to   = strtoupper( trim( $to ) );
        if ( $from === '' || $to === '' || $from === $to ) {
            return $amount;
        }

        // Each factor is the value of one unit in Iranian rials.
        if ( ! isset( self::RIAL_FACTORS[ $from ], self::RIAL_FACTORS[ $to ] ) ) {
            return $amount;
        }

        return $amount * self::RIAL_FACTORS[ $from ] / self::RIAL_FACTORS[ $to ];
    }

    public static function price( float $amount ): string {
        $decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 0;
        $symbol   = function_exists( 'get_woocommerce_currency_symbol' )
            ? html_entity_decode( get_woocommerce_currency_symbol() )
            : 'تومان';
        return number_format_i18n( $amount, $decimals ) . ' ' . $symbol;
    }
}
