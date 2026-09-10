<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Custom table names are derived exclusively from $wpdb->prefix and all date/value inputs use placeholders.

use Nabz\Analytics\Schema as AnalyticsSchema;
use Nabz\Crm\BusinessRepository;
use Nabz\Crm\Money;
use Nabz\Events\Helpers;
use Nabz\Jobs\Schema as JobSchema;
use Nabz\Settings\Options;
use Nabz\Sms\MessageGroups;
use Nabz\Support\Dates;

/**
 * Read-only, real-data feed for «نبضک», the tiny admin reporting companion.
 *
 * Nothing is copied to a new table: the pet derives its daily summary and
 * seven-day timeline from WooCommerce orders plus Nabz carts, sends, clicks and
 * attribution. This keeps the feature useful without introducing another cron,
 * migration or source of truth.
 */
final class PetReporter {
    private const NONCE_ACTION = 'nabz_pet_reports';
    private const MAX_REPORTS  = 60;

    public function register(): void {
        add_action( 'wp_ajax_nabz_pet_reports', [ $this, 'ajax' ] );
    }

    public static function nonce(): string {
        return wp_create_nonce( self::NONCE_ACTION );
    }

    public function ajax(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => 'شما اجازه مشاهده گزارش‌های نبض را ندارید.' ], 403 );
        }
        check_ajax_referer( self::NONCE_ACTION, 'nonce' );
        wp_send_json_success( $this->payload() );
    }

    /** @return array<string,mixed> */
    public function payload(): array {
        if ( ! current_user_can( 'manage_options' ) ) {
            return [];
        }

        $now         = current_datetime();
        $today_start = $now->setTime( 0, 0, 0 );
        $today_end   = $now->setTime( 23, 59, 59 );
        $range_start = $today_start->modify( '-6 days' );

        $today_from_local = $today_start->format( 'Y-m-d H:i:s' );
        $today_to_local   = $today_end->format( 'Y-m-d H:i:s' );
        $today_from_utc   = gmdate( 'Y-m-d H:i:s', $today_start->getTimestamp() );
        $today_to_utc     = gmdate( 'Y-m-d H:i:s', $today_end->getTimestamp() );

        $orders      = $this->order_reports( $range_start->getTimestamp(), $now->getTimestamp(), $today_start->getTimestamp() );
        $carts       = $this->table_exists( JobSchema::carts_table() )
            ? $this->cart_reports( $range_start->getTimestamp(), $now->getTimestamp(), $today_start->getTimestamp() )
            : [];
        if ( $carts === [] && defined( 'NABZ_DEV' ) && NABZ_DEV ) {
            $carts = $this->demo_cart_reports( $now->getTimestamp(), $today_start->getTimestamp() );
        }
        $attribution = $this->table_exists( AnalyticsSchema::attribution_table() )
            ? $this->attribution_reports( $range_start, $now, $today_start->getTimestamp() )
            : [];
        $clicks      = $this->table_exists( AnalyticsSchema::clicks_table() )
            ? $this->click_reports( $range_start, $now, $today_start->getTimestamp() )
            : [];
        $alerts      = $this->delivery_alerts( $range_start->getTimestamp(), $now->getTimestamp(), $today_start->getTimestamp() );

        $reports = array_merge( $orders, $carts, $attribution, $clicks, $alerts );

        $business = new BusinessRepository();
        $sales    = $business->range_sales( $today_from_local, $today_to_local, false );
        $attrib   = $business->attributed( $today_from_local, $today_to_local );

        global $wpdb;
        $sms_row = $this->table_exists( JobSchema::jobs_table() )
            ? $wpdb->get_row( $wpdb->prepare(
                'SELECT COUNT(*) AS sent_count, MAX(updated_at) AS latest_at FROM ' . JobSchema::jobs_table()
                . " WHERE job_type='sms_send' AND status='completed' AND updated_at BETWEEN %s AND %s",
                $today_from_utc,
                $today_to_utc
            ), ARRAY_A )
            : [];
        $sms_sent = (int) ( $sms_row['sent_count'] ?? 0 );
        $clicked_links = $this->table_exists( AnalyticsSchema::clicks_table() )
            ? (int) $wpdb->get_var( $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . AnalyticsSchema::clicks_table()
                . ' WHERE last_clicked_at BETWEEN %s AND %s',
                $today_from_local,
                $today_to_local
            ) )
            : 0;

        if ( $sms_sent > 0 ) {
            $sms_ts = ! empty( $sms_row['latest_at'] )
                ? ( strtotime( (string) $sms_row['latest_at'] . ' UTC' ) ?: time() )
                : time();
            $reports[] = $this->report( [
                'id'        => 'sms-summary-' . $today_start->format( 'Ymd' ),
                'kind'      => 'message',
                'title'     => 'ارسال‌های امروز',
                'message'   => 'تا این لحظه ' . number_format_i18n( $sms_sent ) . ' پیامک با موفقیت ارسال شده و ' . number_format_i18n( $clicked_links ) . ' لینک پیامکی کلیک گرفته است.',
                'timestamp' => $sms_ts,
                'today'     => true,
                'amount'    => 0,
                'link'      => admin_url( 'admin.php?page=nabz-logs&sms_status=completed' ),
                'linkLabel' => 'مشاهده پیامک‌ها',
            ] );
        }

        usort( $reports, static fn ( array $a, array $b ): int => (int) $b['timestamp'] <=> (int) $a['timestamp'] );
        $reports = array_slice( $reports, 0, self::MAX_REPORTS );

        $today_carts = array_values( array_filter( $carts, static fn ( array $row ): bool => ! empty( $row['today'] ) ) );
        $cart_value  = array_sum( array_map( static fn ( array $row ): float => (float) ( $row['amount'] ?? 0 ), $today_carts ) );
        $today_rows  = array_values( array_filter( $reports, static fn ( array $row ): bool => ! empty( $row['today'] ) ) );

        $summary = [
            'sales'              => Money::price( (float) $sales['sales'] ),
            'salesRaw'           => (float) $sales['sales'],
            'orders'             => (int) $sales['orders'],
            'attributedRevenue'  => Money::price( (float) $attrib['revenue'] ),
            'attributedRaw'      => (float) $attrib['revenue'],
            'attributedOrders'   => (int) $attrib['orders'],
            'abandonedCarts'     => count( $today_carts ),
            'abandonedCartValue' => Money::price( (float) $cart_value ),
            'smsSent'            => $sms_sent,
            'clickedLinks'       => $clicked_links,
        ];

        $bubble = $this->bubble( $today_rows, $summary );

        return [
            'name'        => 'نبضک',
            'date'        => Dates::jalali_local( $today_from_local ),
            'greeting'    => $this->greeting( (int) $now->format( 'G' ) ),
            'bubble'      => $bubble['text'],
            'mood'        => $bubble['mood'],
            'summary'     => $summary,
            'reports'     => $reports,
            'latestId'    => (string) ( $reports[0]['id'] ?? '' ),
            'generatedAt' => time(),
            'links'       => [
                'sales' => admin_url( 'admin.php?page=nabz-sales' ),
                'logs'  => admin_url( 'admin.php?page=nabz-logs' ),
            ],
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function order_reports( int $from, int $to, int $today_start ): array {
        if ( ! function_exists( 'wc_get_orders' ) ) {
            return [];
        }
        $orders = wc_get_orders( [
            'type'         => 'shop_order',
            'limit'        => 30,
            'orderby'      => 'date',
            'order'        => 'DESC',
            'date_created' => $from . '...' . $to,
        ] );
        $out = [];
        foreach ( (array) $orders as $order ) {
            if ( ! $order instanceof \WC_Order ) {
                continue;
            }
            $created = $order->get_date_created();
            $ts      = $created ? $created->getTimestamp() : 0;
            if ( $ts <= 0 ) {
                continue;
            }
            $status = (string) $order->get_status();
            $name   = trim( (string) $order->get_formatted_billing_full_name() );
            $name   = $name !== '' ? $name : 'یک مشتری';
            $phone  = Helpers::order_phone( $order );
            $total  = (float) $order->get_total();
            $paid   = in_array( $status, [ 'processing', 'completed' ], true );
            $bad    = in_array( $status, [ 'failed', 'cancelled', 'refunded' ], true );

            $detail = $name;
            if ( $phone !== '' ) {
                $detail .= ' با شماره ' . $phone;
            }
            $detail .= ' سفارش ' . Money::price( $total ) . ' ثبت کرد.';
            $detail .= ' وضعیت: ' . ( function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $status ) : $status ) . '.';

            $out[] = $this->report( [
                'id'        => 'order-' . $order->get_id() . '-' . $status,
                'kind'      => $bad ? 'alert' : ( $paid ? 'sale' : 'order' ),
                'title'     => $paid ? 'خرید تازه' : ( $bad ? 'تغییر وضعیت سفارش' : 'سفارش تازه' ),
                'message'   => $detail,
                'timestamp' => $ts,
                'today'     => $ts >= $today_start,
                'amount'    => $total,
                'link'      => method_exists( $order, 'get_edit_order_url' ) ? (string) $order->get_edit_order_url() : '',
                'linkLabel' => 'مشاهده سفارش',
            ] );
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function cart_reports( int $from, int $to, int $today_start ): array {
        global $wpdb;
        $delay = max( 5, (int) Options::get( 'abandoned_cart_delay_min', 7 * 60 ) ) * MINUTE_IN_SECONDS;
        $query_from = gmdate( 'Y-m-d H:i:s', max( 0, $from - $delay ) );
        $query_to   = gmdate( 'Y-m-d H:i:s', $to );
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . JobSchema::carts_table() . ' WHERE updated_at BETWEEN %s AND %s ORDER BY updated_at DESC LIMIT 40',
            $query_from,
            $query_to
        ), ARRAY_A );

        $out = [];
        foreach ( (array) $rows as $row ) {
            $updated = strtotime( (string) $row['updated_at'] . ' UTC' );
            $notified = ! empty( $row['notified_at'] ) ? strtotime( (string) $row['notified_at'] . ' UTC' ) : false;
            $ts = $notified ?: ( $updated ? $updated + $delay : 0 );
            if ( $ts < $from || $ts > $to ) {
                continue;
            }
            $phone = trim( (string) ( $row['phone'] ?? '' ) );
            $name  = $this->customer_name( (int) ( $row['customer_id'] ?? 0 ), (string) ( $row['email'] ?? '' ) );
            $total = (float) ( $row['cart_total'] ?? 0 );
            $items = json_decode( (string) ( $row['cart_items'] ?? '' ), true );
            $count = is_array( $items ) ? count( $items ) : 0;
            $text  = $name;
            if ( $phone !== '' ) {
                $text .= ' با شماره ' . $phone;
            }
            $text .= ' سبد خرید ' . Money::price( $total ) . ' را رها کرد.';
            if ( $count > 0 ) {
                $text .= ' این سبد ' . number_format_i18n( $count ) . ' قلم کالا دارد.';
            }
            $link = (int) ( $row['customer_id'] ?? 0 ) > 0
                ? get_edit_user_link( (int) $row['customer_id'] )
                : admin_url( 'admin.php?page=nabz-logs' );

            $out[] = $this->report( [
                'id'        => 'cart-' . (int) $row['id'] . '-' . $ts,
                'kind'      => 'cart',
                'title'     => 'سبد خرید رهاشده',
                'message'   => $text,
                'timestamp' => $ts,
                'today'     => $ts >= $today_start,
                'amount'    => $total,
                'link'      => (string) $link,
                'linkLabel' => (int) ( $row['customer_id'] ?? 0 ) > 0 ? 'مشاهده مشتری' : 'مشاهده گزارش‌ها',
            ] );
        }
        return $out;
    }

    /**
     * A small local-only preview for an empty development store.
     *
     * These rows never touch the database and are never exposed when NABZ_DEV
     * is disabled or the store already has real abandoned-cart reports.
     *
     * @return array<int,array<string,mixed>>
     */
    private function demo_cart_reports( int $now, int $today_start ): array {
        $samples = [
            [
                'name'   => 'سارا احمدی',
                'phone'  => '۰۹۱۲۳۴۵۴۸۳۱',
                'total'  => 2450000.0,
                'items'  => 3,
                'offset' => 14 * MINUTE_IN_SECONDS,
            ],
            [
                'name'   => 'امیر رضایی',
                'phone'  => '۰۹۳۵۷۶۸۲۱۴۷',
                'total'  => 1180000.0,
                'items'  => 1,
                'offset' => 52 * MINUTE_IN_SECONDS,
            ],
            [
                'name'   => 'نازنین مرادی',
                'phone'  => '۰۹۹۱۲۳۴۸۰۶۲',
                'total'  => 3760000.0,
                'items'  => 4,
                'offset' => 2 * HOUR_IN_SECONDS + 18 * MINUTE_IN_SECONDS,
            ],
        ];

        $out = [];
        foreach ( $samples as $index => $sample ) {
            $ts   = max( $today_start + 1, $now - (int) $sample['offset'] );
            $text = (string) $sample['name'] . ' با شماره ' . (string) $sample['phone'];
            $text .= ' سبد خرید ' . Money::price( (float) $sample['total'] ) . ' را رها کرد.';
            $text .= ' این سبد ' . number_format_i18n( (int) $sample['items'] ) . ' قلم کالا دارد.';

            $out[] = $this->report( [
                'id'        => 'demo-cart-' . gmdate( 'Ymd', $today_start ) . '-' . ( $index + 1 ),
                'kind'      => 'cart',
                'title'     => 'سبد خرید رهاشده (نمونه)',
                'message'   => $text,
                'timestamp' => $ts,
                'today'     => true,
                'amount'    => (float) $sample['total'],
                'link'      => admin_url( 'admin.php?page=nabz-logs' ),
                'linkLabel' => 'مشاهده گزارش‌ها',
            ] );
        }

        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function attribution_reports( \DateTimeImmutable $from, \DateTimeImmutable $to, int $today_start ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT * FROM ' . AnalyticsSchema::attribution_table()
            . ' WHERE attributed_at BETWEEN %s AND %s ORDER BY attributed_at DESC LIMIT 30',
            $from->format( 'Y-m-d H:i:s' ),
            $to->format( 'Y-m-d H:i:s' )
        ), ARRAY_A );
        $out = [];
        foreach ( (array) $rows as $row ) {
            $ts = $this->local_timestamp( (string) $row['attributed_at'] );
            if ( $ts <= 0 ) {
                continue;
            }
            $campaign = trim( (string) ( $row['campaign'] ?? '' ) );
            $type     = trim( (string) ( $row['message_type'] ?? '' ) );
            $label    = $campaign !== '' ? MessageGroups::label( $campaign ) : MessageGroups::label( $type );
            $revenue  = (float) ( $row['revenue'] ?? 0 );
            $out[] = $this->report( [
                'id'        => 'attribution-' . (int) $row['id'],
                'kind'      => 'win',
                'title'     => 'نبض فروش ساخت',
                'message'   => 'پیام «' . $label . '» به سفارش شماره ' . (int) $row['order_id'] . ' و فروش ' . Money::price( $revenue ) . ' منجر شد.',
                'timestamp' => $ts,
                'today'     => $ts >= $today_start,
                'amount'    => $revenue,
                'link'      => $this->order_edit_url( (int) $row['order_id'] ),
                'linkLabel' => 'مشاهده سفارش',
            ] );
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function click_reports( \DateTimeImmutable $from, \DateTimeImmutable $to, int $today_start ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT id, campaign, message_type, mobile, click_count, last_clicked_at FROM ' . AnalyticsSchema::clicks_table()
            . ' WHERE last_clicked_at BETWEEN %s AND %s ORDER BY last_clicked_at DESC LIMIT 20',
            $from->format( 'Y-m-d H:i:s' ),
            $to->format( 'Y-m-d H:i:s' )
        ), ARRAY_A );
        $out = [];
        foreach ( (array) $rows as $row ) {
            $ts = $this->local_timestamp( (string) $row['last_clicked_at'] );
            if ( $ts <= 0 ) {
                continue;
            }
            $label = (string) ( $row['campaign'] ?: $row['message_type'] );
            $label = MessageGroups::label( $label );
            $phone = trim( (string) ( $row['mobile'] ?? '' ) );
            $text  = $phone !== '' ? 'مشتری با شماره ' . $phone : 'یک مشتری';
            $text .= ' روی لینک پیام «' . $label . '» کلیک کرد.';
            $out[] = $this->report( [
                'id'        => 'click-' . (int) $row['id'] . '-' . $ts,
                'kind'      => 'click',
                'title'     => 'کلیک روی پیامک',
                'message'   => $text,
                'timestamp' => $ts,
                'today'     => $ts >= $today_start,
                'amount'    => 0,
                'link'      => admin_url( 'admin.php?page=nabz-analytics' ),
                'linkLabel' => 'مشاهده آنالیتیکس',
            ] );
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function delivery_alerts( int $from, int $to, int $today_start ): array {
        global $wpdb;
        $rows = $wpdb->get_results( $wpdb->prepare(
            'SELECT id, payload, status, last_error, updated_at FROM ' . JobSchema::jobs_table()
            . " WHERE job_type='sms_send' AND status='dead' AND updated_at BETWEEN %s AND %s ORDER BY updated_at DESC LIMIT 10",
            gmdate( 'Y-m-d H:i:s', $from ),
            gmdate( 'Y-m-d H:i:s', $to )
        ), ARRAY_A );
        $out = [];
        foreach ( (array) $rows as $row ) {
            $ts      = strtotime( (string) $row['updated_at'] . ' UTC' ) ?: 0;
            $payload = json_decode( (string) $row['payload'], true );
            $payload = is_array( $payload ) ? $payload : [];
            $type    = MessageGroups::label( (string) ( $payload['message_type'] ?? '' ) );
            $phone   = trim( (string) ( $payload['customer_number'] ?? '' ) );
            $text    = 'ارسال پیام «' . $type . '»';
            if ( $phone !== '' ) {
                $text .= ' به شماره ' . $phone;
            }
            $text .= ' ناموفق بود. جزئیات فنی در گزارش‌ها ثبت شده است.';
            $out[] = $this->report( [
                'id'        => 'delivery-' . (int) $row['id'],
                'kind'      => 'alert',
                'title'     => 'ارسال ناموفق',
                'message'   => $text,
                'timestamp' => $ts,
                'today'     => $ts >= $today_start,
                'amount'    => 0,
                'link'      => admin_url( 'admin.php?page=nabz-logs&sms_status=failed' ),
                'linkLabel' => 'بررسی خطا',
            ] );
        }
        return $out;
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function report( array $row ): array {
        $ts = (int) ( $row['timestamp'] ?? 0 );
        $row['time']     = $this->relative_time( $ts );
        $row['dateTime'] = Dates::jalali( gmdate( 'Y-m-d H:i:s', $ts ), true );
        return $row;
    }

    private function customer_name( int $user_id, string $email ): string {
        if ( $user_id > 0 ) {
            $user = get_user_by( 'id', $user_id );
            if ( $user ) {
                $name = trim( (string) $user->display_name );
                if ( $name !== '' ) {
                    return $name;
                }
            }
        }
        if ( $email !== '' ) {
            $local = strstr( $email, '@', true );
            if ( is_string( $local ) && $local !== '' ) {
                return $local;
            }
        }
        return 'یک مشتری';
    }

    private function order_edit_url( int $order_id ): string {
        if ( function_exists( 'wc_get_order' ) ) {
            $order = wc_get_order( $order_id );
            if ( $order instanceof \WC_Order && method_exists( $order, 'get_edit_order_url' ) ) {
                return (string) $order->get_edit_order_url();
            }
        }
        return admin_url( 'admin.php?page=nabz-sales' );
    }

    private function local_timestamp( string $local ): int {
        try {
            return ( new \DateTimeImmutable( $local, wp_timezone() ) )->getTimestamp();
        } catch ( \Throwable $e ) {
            return 0;
        }
    }

    private function relative_time( int $ts ): string {
        $diff = max( 0, time() - $ts );
        if ( $diff < MINUTE_IN_SECONDS ) {
            return 'همین حالا';
        }
        if ( $diff < HOUR_IN_SECONDS ) {
            return Dates::fa_digits( (string) max( 1, (int) floor( $diff / MINUTE_IN_SECONDS ) ) ) . ' دقیقه پیش';
        }
        if ( $diff < DAY_IN_SECONDS ) {
            return Dates::fa_digits( (string) max( 1, (int) floor( $diff / HOUR_IN_SECONDS ) ) ) . ' ساعت پیش';
        }
        return Dates::fa_digits( (string) max( 1, (int) floor( $diff / DAY_IN_SECONDS ) ) ) . ' روز پیش';
    }

    /** @param array<int,array<string,mixed>> $today @param array<string,mixed> $summary @return array{text:string,mood:string} */
    private function bubble( array $today, array $summary ): array {
        foreach ( $today as $report ) {
            if ( (string) $report['kind'] === 'cart' ) {
                return [ 'text' => (string) $report['message'], 'mood' => 'alert' ];
            }
        }
        foreach ( $today as $report ) {
            if ( (string) $report['kind'] === 'win' ) {
                return [ 'text' => (string) $report['message'], 'mood' => 'happy' ];
            }
        }
        if ( (int) $summary['orders'] > 0 ) {
            return [
                'text' => 'تا این لحظه ' . number_format_i18n( (int) $summary['orders'] ) . ' سفارش و ' . (string) $summary['sales'] . ' فروش داشته‌اید.',
                'mood' => 'happy',
            ];
        }
        if ( (int) $summary['smsSent'] > 0 ) {
            return [
                'text' => 'امروز ' . number_format_i18n( (int) $summary['smsSent'] ) . ' پیامک با موفقیت ارسال کردم. برای گزارش کامل روی من بزن!',
                'mood' => 'happy',
            ];
        }
        return [
            'text' => 'من حواسم به فروشگاه هست؛ به‌محض سفارش، کلیک یا سبد رهاشده خبرت می‌کنم.',
            'mood' => 'calm',
        ];
    }

    private function greeting( int $hour ): string {
        if ( $hour < 5 ) {
            return 'هنوز بیداری؟ من که حواسم به فروشگاه هست!';
        }
        if ( $hour < 12 ) {
            return 'صبح بخیر! گزارش امروز آماده است.';
        }
        if ( $hour < 18 ) {
            return 'روزت بخیر! ببینیم امروز چه خبر بوده.';
        }
        return 'عصر بخیر! بیا گزارش امروز را مرور کنیم.';
    }

    private function table_exists( string $table ): bool {
        global $wpdb;
        return $wpdb->get_var(
            $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
        ) === $table;
    }
}
