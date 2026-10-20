<?php
namespace Nabz\Cashback;

defined( 'ABSPATH' ) || exit;

use Nabz\Support\Dates;

/**
 * Couples paid WooCommerce orders to the cashback ledger.
 *
 * Every mutation has a stable event key, so gateways firing overlapping
 * payment/status hooks cannot award or spend credit twice. Order metadata is
 * written through WC CRUD and remains compatible with HPOS.
 */
final class Lifecycle {
    private const META_PERCENT       = '_nabz_cashback_percent';
    private const META_EXPIRY_DAYS   = '_nabz_cashback_expiry_days';
    private const META_ELIGIBLE_IRR  = '_nabz_cashback_eligible_irr';
    private const META_EXPECTED_IRR  = '_nabz_cashback_expected_irr';
    // A checkout that ran while the program was disabled must remain
    // ineligible if the merchant turns the program back on before payment.
    // Keep this marker separate from the amount snapshot so legacy/admin
    // orders (which have neither marker nor snapshot) retain their fallback.
    private const META_SNAPSHOT_DISABLED = '_nabz_cashback_snapshot_disabled';
    private const META_EARNED_IRR    = '_nabz_cashback_earned_irr';
    private const META_EARN_GEN      = '_nabz_cashback_earn_generation';
    private const META_EXPIRES_AT    = '_nabz_cashback_expires_at';
    private const META_SPENT_IRR     = '_nabz_cashback_spent_irr';
    private const META_SPEND_EVENT   = '_nabz_cashback_spend_event';
    private const META_SPEND_GEN     = '_nabz_cashback_spend_generation';
    private const META_RESTORED_IRR  = '_nabz_cashback_restored_irr';
    private const META_REVOKED_IRR   = '_nabz_cashback_revoked_irr';

    private Service $service;
    private Cart $cart;

    public function __construct( Service $service, Cart $cart ) {
        $this->service = $service;
        $this->cart    = $cart;
    }

    public function register(): void {
        // Snapshot the commercial promise while checkout is being created. A
        // later settings change must not alter what this order earns.
        add_action( 'woocommerce_checkout_create_order', [ $this, 'snapshot_order' ], 20, 2 );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'snapshot_order' ], 20, 2 );

        // `woocommerce_checkout_order_created` covers classic checkout. The
        // Store API hook is retained as an explicit Blocks safety net; ledger
        // idempotency makes the overlap harmless.
        add_action( 'woocommerce_checkout_order_created', [ $this, 'reserve_wallet' ], 20, 1 );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'reserve_wallet' ], 20, 1 );

        add_action( 'woocommerce_payment_complete', [ $this, 'on_paid' ], 20, 1 );
        add_action( 'woocommerce_order_status_completed', [ $this, 'on_paid' ], 20, 1 );

        add_action( 'woocommerce_order_status_cancelled', [ $this, 'release_order' ], 20, 1 );
        add_action( 'woocommerce_order_status_failed', [ $this, 'release_order' ], 20, 1 );
        add_action( 'woocommerce_order_status_refunded', [ $this, 'release_order' ], 20, 1 );
        add_action( 'woocommerce_order_refunded', [ $this, 'on_refund' ], 20, 2 );
    }

    /** Save percentage, eligibility and expiry policy directly on the order. */
    public function snapshot_order( $order, $data = [] ): void {
        if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
            return;
        }

        // `woocommerce_checkout_create_order` can run while the merchant has
        // cashback disabled. Record that checkout decision so a later
        // re-enable cannot retroactively award a promise that was never shown
        // to the customer. Do not overwrite an existing positive/zero
        // snapshot: it is the immutable checkout-time promise.
        if ( ! $this->service->enabled() ) {
            if ( ! $this->has_checkout_snapshot( $order ) ) {
                $order->update_meta_data( self::META_SNAPSHOT_DISABLED, '1' );
            }
            return;
        }

        $percent     = $this->service->percent();
        $eligible    = max( 0, $this->service->eligible_order_amount_irr( $order ) );
        $expected    = (int) round( $eligible * $percent / 100 );
        $expiry_days = $this->service->expiry_days();

        // A later checkout snapshot while enabled supersedes a transient
        // disabled marker (for example, the customer refreshed after the
        // merchant re-enabled cashback before submitting the order).
        if ( method_exists( $order, 'delete_meta_data' ) ) {
            $order->delete_meta_data( self::META_SNAPSHOT_DISABLED );
        } else {
            // Keep lightweight test doubles and older order wrappers from
            // carrying a stale marker when they expose only update_meta_data.
            $order->update_meta_data( self::META_SNAPSHOT_DISABLED, '' );
        }
        $order->update_meta_data( self::META_PERCENT, (string) $percent );
        $order->update_meta_data( self::META_EXPIRY_DAYS, $expiry_days );
        $order->update_meta_data( self::META_ELIGIBLE_IRR, $eligible );
        $order->update_meta_data( self::META_EXPECTED_IRR, $expected );
    }

    /** Reserve the exact discount persisted in the order's Nabz coupon item. */
    public function reserve_wallet( $order ): void {
        $order = $this->order( $order );
        if ( ! $order ) {
            return;
        }
        $order_id = (int) $order->get_id();
        $user_id  = (int) $order->get_user_id();
        $amount   = $this->cart->order_discount_irr( $order );
        if ( $order_id <= 0 || $user_id <= 0 || $amount <= 0 ) {
            return;
        }

        $generation = max( 0, (int) $order->get_meta( self::META_SPEND_GEN, true ) );
        $prior_state = $this->service->latest_order_spend_state( $user_id, $order_id );
        if ( $prior_state ) {
            $ledger_generation = max( 0, (int) ( $prior_state['generation'] ?? 0 ) );
            $generation = (int) ( $prior_state['remaining_irr'] ?? 0 ) > 0
                ? $ledger_generation
                : max( $generation, $ledger_generation + 1 );
        }
        $event_key  = self::spend_event( $order_id, $generation );
        $result = $this->service->spend( $user_id, $amount, $event_key, [
            'order_id'    => $order_id,
            'description' => 'استفاده از اعتبار در سفارش #' . $order->get_order_number(),
        ] );
        if ( is_wp_error( $result ) ) {
            $error_data = $result->get_error_data();
            if ( ! is_array( $error_data ) ) {
                $error_data = [];
            }
            if ( function_exists( 'wc_get_logger' ) ) {
                wc_get_logger()->error( 'Cashback wallet reservation failed.', [
                    'source'        => 'nabz-cashback',
                    'error_code'    => $result->get_error_code(),
                    'user_id'       => $user_id,
                    'order_id'      => $order_id,
                    'requested_irr' => $amount,
                    'available_irr'  => isset( $error_data['available_irr'] ) ? (int) $error_data['available_irr'] : $this->service->balance_irr( $user_id ),
                ] );
            }
            // Never let checkout continue with a discount that could not be
            // reserved. WooCommerce turns this exception into a checkout notice.
            throw new \Exception( esc_html__( 'موجودی کش‌بک شما تغییر کرده است. لطفاً سبد خرید را تازه کنید.', 'nabz-lite' ) );
        }

        $spent = $this->result_amount( $result, $amount );
        $state = $this->service->debit_state_by_event( $user_id, $event_key );
        if ( $state ) {
            $this->sync_spend_meta( $order, $state, $generation );
            $spent = (int) $state['spent_irr'];
        } else {
            $order->update_meta_data( self::META_SPENT_IRR, $spent );
            $order->update_meta_data( self::META_SPEND_EVENT, $event_key );
            $order->update_meta_data( self::META_SPEND_GEN, $generation );
            if ( $this->result_created( $result ) ) {
                $order->update_meta_data( self::META_RESTORED_IRR, 0 );
            }
        }
        $order->save_meta_data();

        if ( $this->result_created( $result ) ) {
            $order->add_order_note( sprintf(
                /* translators: %s: formatted cashback amount. */
                __( '%s از کیف پول کش‌بک نبض استفاده شد.', 'nabz-lite' ),
                $this->service->format_irr( $spent )
            ) );
        }
    }

    public function on_paid( $order_id ): void {
        $order = $this->order( $order_id );
        if ( ! $order ) {
            return;
        }

        $order_id = (int) $order->get_id();
        $wallet_discount = $this->cart->order_discount_irr( $order );

        // A failed order may be paid later. Re-acquire any wallet reservation
        // that the failed-status hook released before awarding new cashback.
        if ( $wallet_discount > 0 ) {
            try {
                $this->reserve_wallet( $order );
            } catch ( \Throwable $error ) {
                $order->add_order_note( __( 'هشدار نبض: سفارش پرداخت شد اما اعتبار کش‌بک آن دوباره قابل رزرو نبود؛ مدیر فروشگاه باید این اختلاف را بررسی کند.', 'nabz-lite' ) );
                return;
            }
        }

        $user_id = (int) $order->get_user_id();
        if ( $user_id <= 0 ) {
            return;
        }

        // A reservation happens while checkout is created, but notifying the
        // customer before payment would be misleading when the gateway later
        // fails. Publish redemption only from the paid path; the generation-
        // aware Premium queue deduplicates overlapping payment/status hooks.
        if ( $wallet_discount > 0 ) {
            $spend_state = $this->service->latest_order_spend_state( $user_id, $order_id );
            if ( $spend_state && (int) $spend_state['remaining_irr'] > 0 ) {
                do_action(
                    'nabz_cashback_redeemed',
                    $user_id,
                    (int) $spend_state['spent_irr'],
                    $this->service->balance_irr( $user_id ),
                    $order_id,
                    max( 0, (int) ( $spend_state['generation'] ?? 0 ) )
                );
            }
        }

        $earn_generation = max( 0, (int) $order->get_meta( self::META_EARN_GEN, true ) );
        $existing_credit = $this->service->latest_order_credit_state( $user_id, $order_id );
        if ( $existing_credit && (int) $existing_credit['revoked_irr'] < (int) $existing_credit['credited_irr'] ) {
            // The ledger may have committed immediately before an order-meta
            // write failed. Recover from the immutable transaction/grant rather
            // than recalculating the amount or moving its expiry date forward.
            $this->sync_credit_meta( $order, $existing_credit );
            $order->save_meta_data();
            return;
        }
        if ( $existing_credit ) {
            // A failed/cancelled attempt can later be paid successfully. Its
            // fully revoked grant stays immutable; the retry earns generation
            // N+1 instead of replaying the consumed N event.
            $earn_generation = max( $earn_generation, (int) ( $existing_credit['generation'] ?? 0 ) + 1 );
            $this->sync_credit_meta( $order, $existing_credit );
        }
        $earn_event = self::earn_event( $order_id, $earn_generation );

        $percent = (float) $order->get_meta( self::META_PERCENT, true );
        $expected = (int) $order->get_meta( self::META_EXPECTED_IRR, true );
        if ( $expected <= 0 ) {
            // An order explicitly snapshotted while cashback was disabled is
            // not a legacy/admin order. Keep it ineligible even if the
            // merchant re-enables the feature before the gateway callback.
            if ( $this->snapshot_was_disabled( $order ) ) {
                return;
            }
            // A valid checkout snapshot may intentionally be zero (for
            // example, a free order or a rounding result). Do not reinterpret
            // that immutable decision as a new, current-settings award merely
            // because the line totals or percentage changed before payment.
            if ( $this->has_checkout_snapshot( $order ) ) {
                return;
            }
            // Admin-created/legacy pending orders have no checkout snapshot.
            // Only apply today's rule when cashback is currently enabled.
            if ( ! $this->service->enabled() ) {
                return;
            }
            $percent  = $this->service->percent();
            $eligible = $this->service->eligible_order_amount_irr( $order );
            $expected = (int) round( max( 0, $eligible ) * $percent / 100 );
            $order->update_meta_data( self::META_PERCENT, (string) $percent );
            $order->update_meta_data( self::META_ELIGIBLE_IRR, $eligible );
            $order->update_meta_data( self::META_EXPECTED_IRR, $expected );
        }
        if ( $expected <= 0 ) {
            return;
        }

        $days = (int) $order->get_meta( self::META_EXPIRY_DAYS, true );
        if ( $order->get_meta( self::META_EXPIRY_DAYS, true ) === '' ) {
            $days = $this->service->expiry_days();
        }
        $expires_at = $days > 0 ? gmdate( 'Y-m-d H:i:s', time() + $days * DAY_IN_SECONDS ) : null;
        $result = $this->service->credit_exact( $user_id, $expected, $earn_event, $expires_at, [
            'order_id'    => $order_id,
            'generation'  => $earn_generation,
            'percent'     => $percent,
            'eligible_amount_irr' => (int) $order->get_meta( self::META_ELIGIBLE_IRR, true ),
            'description' => 'کش‌بک سفارش #' . $order->get_order_number(),
        ] );
        if ( is_wp_error( $result ) ) {
            $order->add_order_note( 'خطای نبض در ثبت کش‌بک: ' . $result->get_error_message() );
            return;
        }

        $earned = $this->result_amount( $result, $expected );
        $canonical_expiry = is_array( $result ) && array_key_exists( 'expires_at', $result )
            ? $result['expires_at']
            : $expires_at;
        $credit_state = $this->service->credit_state_by_event( $user_id, $earn_event );
        if ( $credit_state ) {
            $credit_state['generation'] = $earn_generation;
            $this->sync_credit_meta( $order, $credit_state );
            $earned = (int) $credit_state['credited_irr'];
            $canonical_expiry = $credit_state['expires_at'] ?? null;
        } else {
            $order->update_meta_data( self::META_EARNED_IRR, $earned );
            $order->update_meta_data( self::META_EXPIRES_AT, $canonical_expiry ?: '' );
        }
        $order->save_meta_data();

        if ( $this->result_created( $result ) ) {
            $balance = $this->result_balance( $result, $this->service->balance_irr( $user_id ) );
            $order->add_order_note( sprintf(
                /* translators: 1: cashback amount, 2: cashback percentage. */
                __( '%1$s کش‌بک (%2$s٪) به کیف پول مشتری اضافه شد.', 'nabz-lite' ),
                $this->service->format_irr( $earned ),
                $this->format_percent( $percent )
            ) );
            do_action( 'nabz_cashback_earned', $user_id, $earned, $balance, $canonical_expiry, $order_id, $earn_generation );
        }
    }

    /** Restore wallet spend and revoke earned cashback for a terminal order. */
    public function release_order( $order_id ): void {
        $order = $this->order( $order_id );
        if ( ! $order ) {
            return;
        }
        $id      = (int) $order->get_id();
        $user_id = (int) $order->get_user_id();
        $status  = sanitize_key( (string) $order->get_status() );
        if ( $user_id <= 0 ) {
            return;
        }

        $spend_state = $this->service->latest_order_spend_state( $user_id, $id );
        if ( $spend_state && (int) $spend_state['remaining_irr'] > 0 ) {
            $generation = max( 0, (int) ( $spend_state['generation'] ?? 0 ) );
            $this->service->restore(
                $user_id,
                (string) $spend_state['event_key'],
                (int) $spend_state['remaining_irr'],
                'cashback:restore:order:' . $id . ':g' . $generation . ':' . $status,
                [ 'order_id' => $id, 'description' => 'بازگشت اعتبار سفارش #' . $order->get_order_number() ]
            );
        }
        $spend_state = $this->service->latest_order_spend_state( $user_id, $id );
        if ( $spend_state ) {
            $this->sync_spend_meta( $order, $spend_state, (int) ( $spend_state['generation'] ?? 0 ) );
        }

        $credit_state = $this->service->latest_order_credit_state( $user_id, $id );
        $earn_event = $credit_state ? (string) $credit_state['event_key'] : self::earn_event( $id );
        if ( $credit_state && (int) $credit_state['credited_irr'] > (int) $credit_state['revoked_irr'] ) {
            $generation = max( 0, (int) ( $credit_state['generation'] ?? 0 ) );
            $this->service->revoke(
                $user_id,
                $earn_event,
                (int) $credit_state['credited_irr'] - (int) $credit_state['revoked_irr'],
                'cashback:revoke:order:' . $id . ':g' . $generation . ':' . $status,
                [ 'order_id' => $id, 'description' => 'لغو کش‌بک سفارش #' . $order->get_order_number() ]
            );
        }
        $credit_state = $this->service->latest_order_credit_state( $user_id, $id );
        if ( $credit_state ) {
            $this->sync_credit_meta( $order, $credit_state );
        }
        $order->save_meta_data();
    }

    /** Reverse proportional credit/spend for a partial WooCommerce refund. */
    public function on_refund( $order_id, $refund_id ): void {
        $order  = $this->order( $order_id );
        $refund = $this->order( $refund_id );
        if ( ! $order || ! $refund || ! is_a( $refund, 'WC_Order_Refund' ) ) {
            return;
        }
        $user_id = (int) $order->get_user_id();
        if ( $user_id <= 0 ) {
            return;
        }

        $id           = (int) $order->get_id();
        $rid          = (int) $refund->get_id();
        $credit_state = $this->service->latest_order_credit_state( $user_id, $id );
        $earn_event   = $credit_state ? (string) $credit_state['event_key'] : self::earn_event( $id );
        $eligible     = max( 0, (int) $order->get_meta( self::META_ELIGIBLE_IRR, true ) );
        if ( $eligible <= 0 && $credit_state ) {
            $eligible = max( 0, (int) ( $credit_state['metadata']['eligible_amount_irr'] ?? 0 ) );
        }
        if ( $eligible <= 0 ) {
            return;
        }
        $refunded = min( $eligible, max( 0, $this->service->eligible_refund_amount_irr( $refund ) ) );
        if ( $refunded <= 0 ) {
            return;
        }
        $ratio = min( 1, $refunded / $eligible );

        if ( $credit_state ) {
            $earned = (int) $credit_state['credited_irr'];
            $amount = min(
                max( 0, $earned - (int) $credit_state['revoked_irr'] ),
                (int) round( $earned * $ratio )
            );
        } else {
            $amount = 0;
        }
        if ( $amount > 0 ) {
            $this->service->revoke(
                $user_id,
                $earn_event,
                $amount,
                'cashback:revoke:refund:' . $rid,
                [ 'order_id' => $id, 'refund_id' => $rid, 'description' => 'بازپرداخت کش‌بک سفارش #' . $order->get_order_number() ]
            );
        }
        $credit_state = $this->service->latest_order_credit_state( $user_id, $id );
        if ( $credit_state ) {
            $this->sync_credit_meta( $order, $credit_state );
        }

        $spend_state = $this->service->latest_order_spend_state( $user_id, $id );
        if ( $spend_state ) {
            $spent  = (int) $spend_state['spent_irr'];
            $amount = min(
                (int) $spend_state['remaining_irr'],
                (int) round( $spent * $ratio )
            );
            if ( $amount > 0 ) {
                $this->service->restore(
                    $user_id,
                    (string) $spend_state['event_key'],
                    $amount,
                    'cashback:restore:refund:' . $rid,
                    [ 'order_id' => $id, 'refund_id' => $rid, 'description' => 'بازگشت اعتبار بابت بازپرداخت #' . $rid ]
                );
            }
            $spend_state = $this->service->latest_order_spend_state( $user_id, $id );
            if ( $spend_state ) {
                $this->sync_spend_meta( $order, $spend_state, (int) ( $spend_state['generation'] ?? 0 ) );
            }
        }
        $order->save_meta_data();
    }

    /** Mirror immutable grant state back to Woo order meta after any crash. */
    private function sync_credit_meta( $order, array $state ): void {
        $credited = max( 0, (int) ( $state['credited_irr'] ?? 0 ) );
        $metadata = is_array( $state['metadata'] ?? null ) ? $state['metadata'] : [];
        $order->update_meta_data( self::META_EARNED_IRR, $credited );
        $order->update_meta_data( self::META_EXPECTED_IRR, $credited );
        $order->update_meta_data( self::META_REVOKED_IRR, max( 0, (int) ( $state['revoked_irr'] ?? 0 ) ) );
        $order->update_meta_data( self::META_EXPIRES_AT, (string) ( $state['expires_at'] ?? '' ) );
        $generation = max( 0, (int) ( $state['generation'] ?? $metadata['generation'] ?? 0 ) );
        $order->update_meta_data(
            self::META_EARN_GEN,
            (int) ( $state['revoked_irr'] ?? 0 ) >= $credited && $credited > 0 ? $generation + 1 : $generation
        );
        if ( isset( $metadata['percent'] ) ) {
            $order->update_meta_data( self::META_PERCENT, (string) (float) $metadata['percent'] );
        } elseif ( isset( $metadata['cashback_percent'] ) ) {
            $order->update_meta_data( self::META_PERCENT, (string) (float) $metadata['cashback_percent'] );
        }
        if ( isset( $metadata['eligible_amount_irr'] ) ) {
            $order->update_meta_data( self::META_ELIGIBLE_IRR, max( 0, (int) $metadata['eligible_amount_irr'] ) );
        }
    }

    /** Mirror debit/allocation state and advance only fully restored generations. */
    private function sync_spend_meta( $order, array $state, int $generation ): void {
        $spent      = max( 0, (int) ( $state['spent_irr'] ?? 0 ) );
        $restored   = min( $spent, max( 0, (int) ( $state['restored_irr'] ?? 0 ) ) );
        $generation = max( 0, $generation );
        $order->update_meta_data( self::META_SPENT_IRR, $spent );
        $order->update_meta_data( self::META_RESTORED_IRR, $restored );
        $order->update_meta_data( self::META_SPEND_EVENT, (string) ( $state['event_key'] ?? self::spend_event( (int) $order->get_id(), $generation ) ) );
        $order->update_meta_data( self::META_SPEND_GEN, $restored >= $spent && $spent > 0 ? $generation + 1 : $generation );
    }

    private static function earn_event( int $order_id, int $generation = 0 ): string {
        $event = 'cashback:earn:order:' . $order_id;
        return $generation > 0 ? $event . ':g' . $generation : $event;
    }

    private static function spend_event( int $order_id, int $generation = 0 ): string {
        return 'cashback:spend:order:' . $order_id . ':g' . max( 0, $generation );
    }

    private function format_percent( float $percent ): string {
        $value = rtrim( rtrim( number_format( $percent, 2, '.', '' ), '0' ), '.' );
        return Dates::fa_digits( str_replace( '.', '٫', $value ) );
    }

    private function order( $order ) {
        if ( is_object( $order ) && method_exists( $order, 'get_id' ) ) {
            return $order;
        }
        return function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order ) : false;
    }

    private function result_created( $result ): bool {
        return is_array( $result ) ? ! empty( $result['created'] ) : true;
    }

    private function result_amount( $result, int $fallback ): int {
        if ( ! is_array( $result ) ) {
            return $fallback;
        }
        foreach ( [ 'restored_irr', 'revoked_irr', 'applied_irr', 'amount_irr' ] as $key ) {
            if ( isset( $result[ $key ] ) ) {
                return abs( (int) $result[ $key ] );
            }
        }
        return $fallback;
    }

    private function result_balance( $result, int $fallback ): int {
        return is_array( $result ) && isset( $result['balance_irr'] ) ? (int) $result['balance_irr'] : $fallback;
    }

    /** Whether checkout explicitly captured the disabled cashback state. */
    private function snapshot_was_disabled( $order ): bool {
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
            return false;
        }
        $value = strtolower( trim( (string) $order->get_meta( self::META_SNAPSHOT_DISABLED, true ) ) );
        return in_array( $value, [ '1', 'true', 'yes', 'on' ], true );
    }

    /** Whether checkout persisted any part of its immutable earning policy. */
    private function has_checkout_snapshot( $order ): bool {
        if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
            return false;
        }
        foreach ( [ self::META_EXPECTED_IRR, self::META_PERCENT, self::META_ELIGIBLE_IRR, self::META_EXPIRY_DAYS ] as $key ) {
            $value = $order->get_meta( $key, true );
            if ( $value !== '' && $value !== null ) {
                return true;
            }
        }
        return false;
    }
}
