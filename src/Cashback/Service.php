<?php
namespace Nabz\Cashback;

defined( 'ABSPATH' ) || exit;

use Nabz\Crm\Money;
use Nabz\Settings\Options;

/**
 * Public cashback API used by the free UI and the order/cart integration.
 *
 * Storage and mutation methods use whole Iranian rials (`*_irr`). Conversion
 * helpers accept/return the named WooCommerce currency, defaulting to the active
 * store currency. Only registered WordPress users own a wallet.
 */
final class Service {
    private Ledger $ledger;

    public function __construct( ?Ledger $ledger = null ) {
        $this->ledger = $ledger ?: new Ledger();
    }

    public function ledger(): Ledger {
        return $this->ledger;
    }

    /** Whether the free cashback program is enabled in this store. */
    public function enabled(): bool {
        $enabled = (bool) Options::get( 'cashback_enabled', false )
            && $this->percent() > 0
            && $this->currency_supported();
        return (bool) apply_filters( 'nabz_cashback_enabled', $enabled );
    }

    /** Configured earning percentage, clamped to 0..100. */
    public function percent(): float {
        $percent = (float) Options::get( 'cashback_percent', 5 );
        $percent = max( 0.0, min( 100.0, $percent ) );
        return max( 0.0, min( 100.0, (float) apply_filters( 'nabz_cashback_percent', $percent ) ) );
    }

    /** Lifetime of a new grant; zero means it never expires. */
    public function expiry_days(): int {
        $days = max( 0, min( 3650, (int) Options::get( 'cashback_expiry_days', 30 ) ) );
        return max( 0, min( 3650, (int) apply_filters( 'nabz_cashback_expiry_days', $days ) ) );
    }

    /** UTC expiry used for newly earned or restored cashback. */
    public function new_expiry_at(): ?string {
        $days = $this->expiry_days();
        return $days > 0 ? gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) : null;
    }

    /** Spendable wallet balance in canonical integer IRR. */
    public function balance_irr( ?int $user_id = null ): int {
        $user_id = $this->resolve_user_id( $user_id );
        $balance = $user_id > 0 ? $this->ledger->balance( $user_id, true ) : 0;
        return max( 0, (int) apply_filters( 'nabz_cashback_balance_irr', $balance, $user_id ) );
    }

    /**
     * Credit representable at the store's checkout precision, rounded down.
     *
     * A zero-decimal toman store cannot spend 854 rials as 85.4 tomans:
     * WooCommerce can distribute that fractional coupon as 86 whole tomans.
     * Leave the four-rial remainder in the ledger for a later purchase.
     */
    public function spendable_balance_irr( ?int $user_id = null ): int {
        $balance = $this->balance_irr( $user_id );
        $decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
        $precision = pow( 10, max( 0, min( 8, (int) $decimals ) ) );
        $amount = floor( $this->from_irr( $balance ) * $precision + 0.00000001 ) / $precision;
        return min( $balance, $this->to_irr( $amount ) );
    }

    /** Signed wallet balance, useful for administrators diagnosing refund debt. */
    public function raw_balance_irr( ?int $user_id = null ): int {
        $user_id = $this->resolve_user_id( $user_id );
        return $user_id > 0 ? $this->ledger->raw_balance( $user_id, true ) : 0;
    }

    /** Convert a WooCommerce amount into canonical whole IRR. */
    public function to_irr( float $amount, ?string $currency = null ): int {
        if ( ! is_finite( $amount ) || $amount <= 0 ) {
            return 0;
        }
        $currency = strtoupper( trim( $currency ?: $this->store_currency() ) );
        if ( in_array( $currency, [ 'IRR', 'IRT', 'IRHR', 'IRHT' ], true ) ) {
            $irr = Money::convert_iranian_currency( $amount, $currency, 'IRR' );
        } else {
            // Non-Iranian stores need an explicit, merchant-controlled conversion
            // factor. Silently treating one USD/EUR as one rial would corrupt the
            // wallet and make later currency changes impossible to reconcile.
            $factor = apply_filters( 'nabz_cashback_currency_to_irr_factor', null, $currency );
            if ( ! is_numeric( $factor ) || (float) $factor <= 0 ) {
                return 0;
            }
            $irr = $amount * (float) $factor;
        }
        if ( ! is_finite( $irr ) || $irr <= 0 ) {
            return 0;
        }
        return (int) min( PHP_INT_MAX, round( $irr, 0, PHP_ROUND_HALF_UP ) );
    }

    /** Convert canonical IRR to a WooCommerce/display currency. */
    public function from_irr( int $amount_irr, ?string $currency = null ): float {
        $currency = strtoupper( trim( $currency ?: $this->store_currency() ) );
        if ( in_array( $currency, [ 'IRR', 'IRT', 'IRHR', 'IRHT' ], true ) ) {
            return Money::convert_iranian_currency( (float) $amount_irr, 'IRR', $currency );
        }
        $factor = apply_filters( 'nabz_cashback_currency_to_irr_factor', null, $currency );
        if ( ! is_numeric( $factor ) || (float) $factor <= 0 ) {
            return 0.0;
        }
        return (float) $amount_irr / (float) $factor;
    }

    /** True when the store currency can be reconciled safely with the IRR ledger. */
    public function currency_supported( ?string $currency = null ): bool {
        $currency = strtoupper( trim( $currency ?: $this->store_currency() ) );
        if ( in_array( $currency, [ 'IRR', 'IRT', 'IRHR', 'IRHT' ], true ) ) {
            return true;
        }
        $factor = apply_filters( 'nabz_cashback_currency_to_irr_factor', null, $currency );
        return is_numeric( $factor ) && (float) $factor > 0;
    }

    /** Format canonical IRR in the store's active currency and number format. */
    public function format_irr( int $amount_irr ): string {
        return Money::price( $this->from_irr( $amount_irr ) );
    }

    /** Project earned cashback from an amount expressed in `$currency`. */
    public function estimate_amount_irr( float $amount, ?string $currency = null ): int {
        $eligible_irr = $this->to_irr( $amount, $currency );
        if ( $eligible_irr <= 0 || $this->percent() <= 0 ) {
            return 0;
        }
        return max( 0, (int) round( $eligible_irr * $this->percent() / 100, 0, PHP_ROUND_HALF_UP ) );
    }

    /** Project cashback for the current (or supplied) cart after coupons. */
    public function estimate_cart_irr( $cart = null ): int {
        if ( $cart === null && function_exists( 'WC' ) && WC() ) {
            $cart = WC()->cart;
        }
        if ( ! is_object( $cart ) || ! is_callable( [ $cart, 'get_cart_contents_total' ] ) ) {
            return 0;
        }
        $amount = (float) $cart->get_cart_contents_total();
        if ( is_callable( [ $cart, 'get_cart_contents_tax' ] ) ) {
            $amount += (float) $cart->get_cart_contents_tax();
        }
        return $this->estimate_amount_irr( max( 0.0, $amount ), $this->store_currency() );
    }

    /** Project cashback for a WC_Product (variable products use their minimum). */
    public function estimate_product_irr( $product ): int {
        if ( ! is_object( $product ) && function_exists( 'wc_get_product' ) ) {
            $product = wc_get_product( (int) $product );
        }
        if ( ! is_object( $product ) || ! is_callable( [ $product, 'get_price' ] ) ) {
            return 0;
        }

        if ( is_callable( [ $product, 'is_type' ] ) && $product->is_type( 'variable' ) && is_callable( [ $product, 'get_variation_price' ] ) ) {
            $price = (float) $product->get_variation_price( 'min', true );
        } else {
            $price = (float) $product->get_price();
            if ( function_exists( 'wc_get_price_including_tax' ) ) {
                $price = (float) wc_get_price_including_tax( $product, [ 'price' => $price ] );
            }
        }
        return $this->estimate_amount_irr( max( 0.0, $price ), $this->store_currency() );
    }

    /**
     * Eligible product-line value for an order in canonical IRR.
     *
     * Shipping and arbitrary fees are excluded. Product discounts are already
     * reflected in line totals. The wallet amount stored by the integration is
     * subtracted so spending cashback never earns cashback again.
     */
    public function eligible_order_amount_irr( $order ): int {
        if ( ! is_object( $order ) || ! is_callable( [ $order, 'get_items' ] ) ) {
            return 0;
        }
        $amount = 0.0;
        foreach ( (array) $order->get_items( 'line_item' ) as $item ) {
            if ( ! is_object( $item ) || ! is_callable( [ $item, 'get_total' ] ) ) {
                continue;
            }
            $amount += (float) $item->get_total();
            if ( is_callable( [ $item, 'get_total_tax' ] ) ) {
                $amount += (float) $item->get_total_tax();
            }
        }
        $currency = is_callable( [ $order, 'get_currency' ] ) ? (string) $order->get_currency() : $this->store_currency();
        $eligible = $this->to_irr( max( 0.0, $amount ), $currency );
        // A virtual cashback coupon is already distributed into line totals by
        // WooCommerce. Only subtract explicit wallet meta when an integration
        // used a fee/adjustment instead of a coupon, otherwise it is counted twice.
        $coupon_applied = false;
        foreach ( (array) $order->get_items( 'coupon' ) as $coupon ) {
            if ( is_object( $coupon ) && is_callable( [ $coupon, 'get_code' ] ) && strpos( (string) $coupon->get_code(), 'nbz-cashback-' ) === 0 ) {
                $coupon_applied = true;
                break;
            }
        }
        if ( ! $coupon_applied && is_callable( [ $order, 'get_meta' ] ) ) {
            $redeemed = max( 0, (int) $order->get_meta( '_nabz_cashback_redeemed_irr', true ) );
            if ( $redeemed === 0 ) {
                $redeemed = max( 0, (int) $order->get_meta( '_nabz_cashback_applied_irr', true ) );
            }
            if ( $redeemed === 0 ) {
                $redeemed = max( 0, (int) $order->get_meta( '_nabz_cashback_spent_irr', true ) );
            }
            $eligible = max( 0, $eligible - $redeemed );
        }
        return $eligible;
    }

    /** Product-line portion of a WC_Order_Refund in canonical IRR. */
    public function eligible_refund_amount_irr( $refund ): int {
        if ( ! is_object( $refund ) ) {
            return 0;
        }
        $amount = 0.0;
        if ( is_callable( [ $refund, 'get_items' ] ) ) {
            foreach ( (array) $refund->get_items( 'line_item' ) as $item ) {
                if ( ! is_object( $item ) || ! is_callable( [ $item, 'get_total' ] ) ) {
                    continue;
                }
                $line = (float) $item->get_total();
                if ( is_callable( [ $item, 'get_total_tax' ] ) ) {
                    $line += (float) $item->get_total_tax();
                }
                $amount += abs( $line );
            }
        }
        // Manual refunds may carry no line items. The refund total is then the
        // only proportional signal available to WooCommerce extensions.
        if ( $amount <= 0 && is_callable( [ $refund, 'get_amount' ] ) ) {
            $amount = abs( (float) $refund->get_amount() );
        }
        $currency = is_callable( [ $refund, 'get_currency' ] ) ? (string) $refund->get_currency() : $this->store_currency();
        return $this->to_irr( $amount, $currency );
    }

    /**
     * Earn the configured percentage from an eligible canonical IRR amount.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public function earn( int $user_id, int $eligible_amount_irr, string $event_key, array $metadata = [] ) {
        if ( ! $this->enabled() ) {
            return new \WP_Error( 'nabz_cashback_disabled', __( 'Cashback is disabled.', 'nabz-lite' ) );
        }
        $amount_irr = max( 0, (int) round( $eligible_amount_irr * $this->percent() / 100, 0, PHP_ROUND_HALF_UP ) );
        if ( $amount_irr <= 0 ) {
            return new \WP_Error( 'nabz_cashback_zero_earning', __( 'This purchase does not earn cashback.', 'nabz-lite' ) );
        }
        $metadata['eligible_amount_irr'] = $eligible_amount_irr;
        $metadata['cashback_percent']    = $this->percent();
        return $this->ledger->credit( $user_id, $amount_irr, $event_key, $this->new_expiry_at(), $metadata );
    }

    /**
     * Persist an already-calculated promise without re-reading current settings.
     *
     * Lifecycle code uses this after checkout has snapshotted percentage, value
     * and expiry. It deliberately has no `enabled()` gate: disabling future
     * earning must not cancel cashback promised on an order already accepted.
     *
     * @return array<string,mixed>|\WP_Error
     */
    public function credit_exact(
        int $user_id,
        int $amount_irr,
        string $event_key,
        ?string $expires_at,
        array $metadata = []
    ) {
        return $this->ledger->credit( $user_id, $amount_irr, $event_key, $expires_at, $metadata );
    }

    /** @return array<string,mixed>|\WP_Error */
    public function spend( int $user_id, int $amount_irr, string $event_key, array $metadata = [] ) {
        return $this->ledger->debit( $user_id, $amount_irr, $event_key, $metadata );
    }

    /** @return array<string,mixed>|\WP_Error */
    public function restore(
        int $user_id,
        string $debit_event_key,
        int $amount_irr,
        string $event_key,
        array $metadata = []
    ) {
        return $this->ledger->restore(
            $user_id,
            $debit_event_key,
            $amount_irr,
            $event_key,
            $this->new_expiry_at(),
            $metadata
        );
    }

    /** @return array<string,mixed>|\WP_Error */
    public function revoke(
        int $user_id,
        string $credit_event_key,
        int $amount_irr,
        string $event_key,
        array $metadata = []
    ) {
        return $this->ledger->revoke( $user_id, $credit_event_key, $amount_irr, $event_key, $metadata );
    }

    /** @return array<string,mixed>|\WP_Error */
    public function expire_due( int $user_id, ?string $as_of = null, int $limit = 100 ) {
        return $this->ledger->expire_due( $user_id, $as_of, $limit );
    }

    /** @return array<string,mixed>|\WP_Error */
    public function expire_all_due( ?string $as_of = null, int $limit = 100 ) {
        return $this->ledger->expire_all_due( $as_of, $limit );
    }

    /** @return array<int,array<string,mixed>> */
    public function expiring_grants( int $within_days, int $limit = 100 ): array {
        return $this->ledger->expiring_grants( $within_days, $limit );
    }

    public function mark_expiry_notices( array $grant_ids ): bool {
        return $this->ledger->mark_expiry_notices( $grant_ids );
    }

    public function mark_expiry_notice( int $grant_id ): bool {
        return $this->ledger->mark_expiry_notice( $grant_id );
    }

    /** @return array<string,mixed>|null */
    public function credit_state_by_event( int $user_id, string $event_key ): ?array {
        return $this->ledger->credit_state_by_event( $user_id, $event_key );
    }

    /** @return array<string,mixed>|null */
    public function latest_order_credit_state( int $user_id, int $order_id ): ?array {
        return $this->ledger->latest_order_credit_state( $user_id, $order_id );
    }

    /** @return array<string,mixed>|null */
    public function debit_state_by_event( int $user_id, string $event_key ): ?array {
        return $this->ledger->debit_state_by_event( $user_id, $event_key );
    }

    /** @return array<string,mixed>|null */
    public function latest_order_spend_state( int $user_id, int $order_id ): ?array {
        return $this->ledger->latest_order_spend_state( $user_id, $order_id );
    }

    /** @return array<string,mixed>|null */
    public function next_expiry( ?int $user_id = null ): ?array {
        $user_id = $this->resolve_user_id( $user_id );
        if ( $user_id <= 0 ) {
            return null;
        }
        $expiry = $this->ledger->next_expiry( $user_id, true );
        if ( ! $expiry ) {
            return null;
        }
        $expiry['amount']           = $this->from_irr( (int) $expiry['amount_irr'] );
        $expiry['formatted_amount'] = $this->format_irr( (int) $expiry['amount_irr'] );
        return $expiry;
    }

    /** @return array<int,array<string,mixed>> */
    public function transactions( ?int $user_id = null, int $limit = 20, int $offset = 0 ): array {
        $user_id = $this->resolve_user_id( $user_id );
        if ( $user_id <= 0 ) {
            return [];
        }
        return array_map( function ( array $transaction ): array {
            $transaction['amount']           = $this->from_irr( (int) $transaction['amount_irr'] );
            $transaction['formatted_amount'] = $this->format_irr( (int) $transaction['amount_irr'] );
            return $transaction;
        }, $this->ledger->transactions( $user_id, $limit, $offset ) );
    }

    // Compatibility names kept intentionally small for storefront adapters.
    public function is_enabled(): bool {
        return $this->enabled();
    }

    public function get_percent(): float {
        return $this->percent();
    }

    public function get_expiry_days(): int {
        return $this->expiry_days();
    }

    /** Balance in the requested/store currency (not canonical IRR). */
    public function get_available_balance( ?int $user_id = null, ?string $currency = null ): float {
        $value = $this->from_irr( $this->balance_irr( $user_id ), $currency );
        return (float) apply_filters( 'nabz_cashback_available_balance', $value, $this->resolve_user_id( $user_id ), $currency ?: $this->store_currency() );
    }

    /** Input and output use the same requested/store currency. */
    public function get_earning_preview( float $amount, ?string $currency = null ): float {
        $currency = $currency ?: $this->store_currency();
        $value = $this->from_irr( $this->estimate_amount_irr( $amount, $currency ), $currency );
        return (float) apply_filters( 'nabz_cashback_earning_preview', $value, $amount, $currency );
    }

    /** @return array{amount:float,amount_irr:int,expires_at:string}|null */
    public function get_expiring_balance( ?int $user_id = null, ?string $currency = null ): ?array {
        $expiry = $this->next_expiry( $user_id );
        if ( ! $expiry ) {
            return null;
        }
        $currency = $currency ?: $this->store_currency();
        $value = [
            'amount'      => $this->from_irr( (int) $expiry['amount_irr'], $currency ),
            'amount_irr'  => (int) $expiry['amount_irr'],
            'expires_at'  => (string) $expiry['expires_at'],
        ];
        return apply_filters( 'nabz_cashback_expiring_balance', $value, $this->resolve_user_id( $user_id ), $currency );
    }

    private function resolve_user_id( ?int $user_id ): int {
        if ( $user_id !== null ) {
            return max( 0, $user_id );
        }
        return function_exists( 'get_current_user_id' ) ? max( 0, (int) get_current_user_id() ) : 0;
    }

    private function store_currency(): string {
        return function_exists( 'get_woocommerce_currency' )
            ? strtoupper( (string) get_woocommerce_currency() )
            : 'IRR';
    }
}
