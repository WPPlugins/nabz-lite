<?php
namespace Nabz\Events;

defined( 'ABSPATH' ) || exit;

use Nabz\Container;
use Nabz\Crm\Money;
use Nabz\Crm\RfmRepository;
use Nabz\Jobs\Dispatcher;
use Nabz\Jobs\JobManager;
use Nabz\Jobs\Schema;
use Nabz\Settings\Options;
use Nabz\Settings\CartRecovery;
use Nabz\Product\Features;
use Nabz\Support\Logger;

class CartEvents {
    private Dispatcher $dispatcher;
    private JobManager $jobs;

    public function __construct( Container $c ) {
        $this->dispatcher = $c->get( Dispatcher::class );
        $this->jobs = $c->get( JobManager::class );
    }

    public function register(): void {
        add_action( 'woocommerce_cart_updated',          [ $this, 'track_cart' ] );
        add_action( 'woocommerce_add_to_cart',           [ $this, 'track_cart' ] );
        add_action( 'woocommerce_cart_emptied',          [ $this, 'clear_cart' ] );
        add_action( 'woocommerce_checkout_order_processed', [ $this, 'clear_cart' ] );
        add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'clear_cart' ] );
        // روی تیک worker (loopback/heartbeat) اجرا می‌شود تا قابل‌اطمینان‌تر از رویداد خام WP-Cron باشد.
        add_action( 'nabz_worker_tick',             [ $this, 'sweep_abandoned' ] );
    }

    public function track_cart(): void {
        if ( ! function_exists( 'WC' ) || is_admin() || apply_filters( 'nabz_restoring_cart', false ) ) {
            return;
        }
        $cart = WC()->cart;
        if ( ! $cart || $cart->is_empty() ) {
            return;
        }
        $user_id = get_current_user_id();
        $phone   = $user_id ? Helpers::user_phone( $user_id ) : '';
        $email   = $user_id ? (string) wp_get_current_user()->user_email : '';
        if ( $phone === '' && $email === '' ) {
            return;
        }
        $items = $this->snapshot_items( $cart );
        global $wpdb;
        $table = Schema::carts_table();
        $now   = current_time( 'mysql', true );
        $lock = $this->acquire_cart_lock( $user_id );
        if ( $lock === null ) {
            return;
        }
        try {
            $rows = $this->cart_rows( $user_id );
            if ( $rows === null ) {
                return;
            }
            $values = [
                'customer_id' => $user_id,
                'email'       => $email,
                'phone'       => $phone,
                'cart_total'  => (float) $cart->get_total( 'edit' ),
                'cart_items'  => $items,
                'updated_at'  => $now,
            ];
            if ( $rows ) {
                // Keep the same cart and reminder across visits, hours, item
                // edits and phone changes. Older hourly rows remain valid links.
                $values['notified_at'] = $this->reminder_at( $rows );
                $wpdb->update( $table, $values, [ 'id' => (int) $rows[0]['id'] ] );
            } else {
                // A new cycle starts only after clear_cart removed the old one.
                // Its random identity also avoids reusing a previous job key.
                $values['cart_hash'] = sha1( wp_generate_uuid4() );
                $wpdb->insert( $table, $values );
            }
        } finally {
            $this->release_cart_lock( $lock );
        }
    }

    /**
     * Serialize the current cart's line items so a frictionless recovery link can
     * rebuild it later (see {@see CartLinkController}).
     */
    private function snapshot_items( $cart ): string {
        $out = [];
        foreach ( (array) $cart->get_cart() as $line ) {
            $pid = (int) ( $line['product_id'] ?? 0 );
            if ( $pid <= 0 ) {
                continue;
            }
            $out[] = [
                'product_id'   => $pid,
                'variation_id' => (int) ( $line['variation_id'] ?? 0 ),
                'quantity'     => (int) ( $line['quantity'] ?? 1 ),
            ];
        }
        return wp_json_encode( $out ) ?: '[]';
    }

    public function clear_cart( $order = null ): void {
        if ( apply_filters( 'nabz_restoring_cart', false ) ) {
            return;
        }
        // After a checkout completes we don't need to chase the cart any more.
        global $wpdb;
        $user_id = $order instanceof \WC_Order ? (int) $order->get_customer_id() : get_current_user_id();
        if ( $user_id ) {
            $lock = $this->acquire_cart_lock( $user_id );
            if ( $lock === null ) {
                return;
            }
            try {
                foreach ( $this->cart_rows( $user_id ) ?? [] as $row ) {
                    $this->withdraw_unattempted_reminder( $row );
                }
                $wpdb->delete( Schema::carts_table(), [ 'customer_id' => $user_id ], [ '%d' ] );
            } finally {
                $this->release_cart_lock( $lock );
            }
        }
    }

    /** Checkout/emptying cancels untouched sends; attempted requests stay immutable. */
    private function withdraw_unattempted_reminder( array $row ): void {
        global $wpdb;
        $signatures = [];
        foreach ( CartRecovery::TYPES as $type ) {
            $signatures[] = Dispatcher::event_signature( $type, 'cart:' . $row['cart_hash'], (string) $row['phone'] );
        }
        $hash_like = '%' . $wpdb->esc_like( '"cart_hash":"' . $row['cart_hash'] . '"' ) . '%';
        $wpdb->query( $wpdb->prepare(
            'DELETE FROM ' . Schema::jobs_table() . " WHERE job_type IN ('sms_send','messenger_send')
             AND status='queued' AND attempts=0 AND lock_key IS NULL AND first_attempted_at IS NULL
             AND (event_signature IN (%s,%s) OR payload LIKE %s)",
            $signatures[0], $signatures[1], $hash_like
        ) );
    }

    /** Serialize tracking, clearing and sweeps for one customer's active cart. */
    private function acquire_cart_lock( int $customer_id, int $row_id = 0 ): ?string {
        global $wpdb;
        $identity = $customer_id > 0 ? 'customer:' . $customer_id : 'row:' . $row_id;
        $lock = 'nabz_cart_' . sha1( Schema::carts_table() . '|' . $identity );
        return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $lock ) ) === '1'
            ? $lock : null;
    }

    private function release_cart_lock( string $lock ): void {
        global $wpdb;
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
    }

    /** @return array<int,array<string,mixed>>|null Null means a failed lookup. */
    private function cart_rows( int $customer_id, int $row_id = 0 ): ?array {
        global $wpdb;
        $column = $customer_id > 0 ? 'customer_id' : 'id';
        $id = $customer_id > 0 ? $customer_id : $row_id;
        $table = Schema::carts_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table} WHERE {$column}=%d ORDER BY updated_at DESC, id DESC",
            $id
        ), ARRAY_A );
        return $wpdb->last_error === '' && is_array( $rows ) ? $rows : null;
    }

    /** Preserve the reminder on every legacy hourly snapshot of the same cart. */
    private function mark_notified( array $row, ?string $notified_at = null ): void {
        global $wpdb;
        $where = (int) $row['customer_id'] > 0
            ? [ 'customer_id' => (int) $row['customer_id'] ]
            : [ 'id' => (int) $row['id'] ];
        $wpdb->update( Schema::carts_table(),
            [ 'notified_at' => $notified_at ?? current_time( 'mysql', true ) ], $where,
            [ '%s' ], [ '%d' ]
        );
    }

    /** Keep old markers/job signatures authoritative when adopting hourly rows. */
    private function reminder_at( array $rows ): ?string {
        foreach ( $rows as $row ) {
            if ( ! empty( $row['notified_at'] ) ) {
                return (string) $row['notified_at'];
            }
            foreach ( CartRecovery::TYPES as $type ) {
                $signature = Dispatcher::event_signature(
                    $type, 'cart:' . (string) $row['cart_hash'], (string) $row['phone']
                );
                if ( $this->jobs->find_by_signature( 'sms_send', $signature )
                    || $this->jobs->find_by_signature( 'messenger_send', $signature )
                ) {
                    return current_time( 'mysql', true );
                }
            }
        }
        return null;
    }

    public function sweep_abandoned(): void {
        $message_type = CartRecovery::message_type();
        // A disabled message must not consume carts. They remain eligible when
        // the merchant enables delivery, instead of being lost with no job.
        if ( ! Options::delivery_connected()
            || ! Options::get( 'notify_customers_enabled', true )
            || $message_type === ''
        ) {
            return;
        }
        $active = Options::active_message_types();
        if ( $active && ! in_array( $message_type, $active, true ) ) {
            return;
        }

        global $wpdb;
        $delay_min = (int) Options::get( 'abandoned_cart_delay_min', 7 * 60 );
        $cutoff    = gmdate( 'Y-m-d H:i:s', time() - $delay_min * 60 );
        $table = Schema::carts_table();
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table}
             WHERE notified_at IS NULL AND updated_at <= %s",
            $cutoff
        ), ARRAY_A );
        if ( empty( $rows ) ) {
            return;
        }
        foreach ( (array) $rows as $candidate ) {
            $lock = $this->acquire_cart_lock( (int) $candidate['customer_id'], (int) $candidate['id'] );
            if ( $lock === null ) {
                continue;
            }
            try {
                // Re-read under the lock: the customer may have updated or
                // cleared the cart, or another sweep may have queued it.
                $this->sweep_cart( $candidate, $cutoff, $message_type );
            } finally {
                $this->release_cart_lock( $lock );
            }
        }
    }

    private function sweep_cart( array $candidate, string $cutoff, string $message_type ): void {
        $rows = $this->cart_rows( (int) $candidate['customer_id'], (int) $candidate['id'] );
        if ( ! $rows ) {
            return;
        }
        $row = $rows[0];
        $reminder_at = $this->reminder_at( $rows );
        if ( $reminder_at !== null ) {
            $this->mark_notified( $row, $reminder_at );
            return;
        }
        // The newest activity postpones the whole cart, including legacy
        // snapshots which individually appear old enough for a reminder.
        if ( (string) $row['updated_at'] > $cutoff ) {
            return;
        }

        if ( empty( $row['phone'] ) ) {
            Logger::warn( 'abandoned_cart', 'سبد رهاشده بدون شماره موبایل بود؛ پیامکی ارسال نشد.', [
                'cart_id'     => (int) $row['id'],
                'customer_id' => (int) $row['customer_id'],
                'email'       => (string) $row['email'],
            ] );
            $this->mark_notified( $row );
            return;
        }

        $name = '';
        if ( ! empty( $row['customer_id'] ) ) {
            $u = get_user_by( 'id', (int) $row['customer_id'] );
            if ( $u ) {
                $name = $u->display_name;
            }
        }
        // Frictionless recovery: link straight to a restored cart + checkout
        // when we have the items, else fall back to the plain cart page.
        $has_items = ! empty( $row['cart_items'] ) && $row['cart_items'] !== '[]';
        $cart_url  = ( Options::get( 'frictionless_cart_enabled', true ) && $has_items )
            ? CartLinkController::url( 'restore', (int) $row['id'] )
            : ( function_exists( 'wc_get_cart_url' ) ? (string) wc_get_cart_url() : home_url( '/' ) );
        $discount_code = ( new AbandonedCartCoupon() )->for_customer( (int) $row['customer_id'] );
        if ( $message_type === 'cart_recovery_followup' && $discount_code === '' ) {
            // Keep the cart eligible if the merchant fixes its discount. Rate
            // limit this explanation rather than logging it on every tick.
            $notice_key = 'nabz_cart_no_offer_' . (int) $row['id'];
            if ( ! get_transient( $notice_key ) ) {
                Logger::warn( 'abandoned_cart_skipped', 'پیام پیشنهاد تخفیف ارسال نشد؛ این حساب کد تخفیف معتبر و قابل‌مصرف ندارد.', [
                    'cart_id' => (int) $row['id'],
                    'customer_id' => (int) $row['customer_id'],
                    'reason' => 'recovery_discount_unavailable',
                ] );
                set_transient( $notice_key, 1, HOUR_IN_SECONDS );
            }
            return;
        }

        // Keep the manager in the loop when a high-value (whale) customer leaves.
        $this->maybe_alert_whale( $row, $name );

        $job_id = $this->dispatcher->queue(
            $message_type,
            (string) $row['phone'],
            [
                'customer_name' => $name,
                'cart_url'      => $cart_url,
                'user_id'       => (int) $row['customer_id'],
                'cart_hash'     => (string) $row['cart_hash'],
                'mobile'        => (string) $row['phone'],
                'discount_code' => $discount_code,
            ],
            'cart:' . $row['cart_hash']
        );
        if ( $job_id === null ) {
            // A second sweep of the same cart can hit the unique job key
            // after a cart update. It is already accounted for in that case.
            $signature = Dispatcher::event_signature(
                $message_type, 'cart:' . (string) $row['cart_hash'], (string) $row['phone']
            );
            if ( $this->jobs->find_by_signature( 'sms_send', $signature )
                || $this->jobs->find_by_signature( 'messenger_send', $signature )
            ) {
                $this->mark_notified( $row );
                return;
            }
            Logger::warn( 'abandoned_cart', 'پیامک سبد رهاشده به صف اضافه نشد؛ سبد برای تلاش بعدی حفظ شد.', [
                'cart_id' => (int) $row['id'],
                'phone'   => (string) $row['phone'],
            ] );
            return;
        } else {
            if ( $message_type === 'cart_recovery_followup' ) {
                $this->dispatcher->queue_type_admin( 'abandoned_cart', [
                    'customer_name' => $name, 'cart_url' => $cart_url,
                    'user_id' => (int) $row['customer_id'], 'mobile' => (string) $row['phone'],
                    'cart_hash' => (string) $row['cart_hash'],
                ], 'cart:' . $row['cart_hash'] );
            }
            Logger::info( 'abandoned_cart', 'پیامک سبد رهاشده به صف ارسال اضافه شد.', [
                'cart_id' => (int) $row['id'],
                'phone'   => (string) $row['phone'],
                'job_id'  => (int) $job_id,
            ] );
        }
        $this->mark_notified( $row );
    }

    /**
     * Notify the store admin when a high-value (whale) customer abandons a cart.
     * Deduped per cart so the manager isn't pinged twice for the same cart.
     *
     * @param array<string,mixed> $row Abandoned-cart row.
     */
    private function maybe_alert_whale( array $row, string $name ): void {
        if ( ! Features::available( Features::ADVANCED_AUTOMATION ) || ! Options::get( 'alert_whale_cart_enabled', false ) ) {
            return;
        }
        $customer_id = (int) ( $row['customer_id'] ?? 0 );
        if ( $customer_id <= 0 ) {
            return; // segment is only known for registered customers
        }
        $rfm = ( new RfmRepository() )->for_customer( $customer_id );
        if ( ! $rfm || (string) ( $rfm['segment'] ?? '' ) !== 'whale' ) {
            return;
        }
        $who   = $name !== '' ? $name : (string) $row['phone'];
        $value = Money::price( (float) ( $row['cart_total'] ?? 0 ) );
        $this->dispatcher->queue_admin(
            sprintf( 'مشتری نهنگ «%s» یک سبد خرید %s را رها کرد. شاید ارزش پیگیری شخصی داشته باشد.', $who, $value ),
            'whalecart:' . (string) $row['cart_hash']
        );
    }
}
