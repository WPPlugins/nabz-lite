<?php
namespace Nabz;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Privacy queries use plugin-owned table names derived from $wpdb->prefix; every external value is passed through prepare().

use Nabz\Analytics\Schema as AnalyticsSchema;
use Nabz\Cashback\Schema as CashbackSchema;
use Nabz\Crm\CampaignAudiences;
use Nabz\Crm\Schema as CrmSchema;
use Nabz\Events\Helpers;
use Nabz\Crm\Tags;
use Nabz\Jobs\Schema as JobsSchema;

/** WordPress privacy-policy text plus personal-data export and erase hooks. */
final class Privacy {
    private function __construct() {}

    public static function register(): void {
        add_action( 'admin_init', [ self::class, 'policy_content' ] );
        add_filter( 'wp_privacy_personal_data_exporters', [ self::class, 'exporters' ] );
        add_filter( 'wp_privacy_personal_data_erasers', [ self::class, 'erasers' ] );
        add_action( 'nabz_daily_refresh', [ self::class, 'cleanup' ], 100 );
        add_action( 'nabz_register_tasks', function ( \Nabz\Jobs\Scheduler $scheduler ): void {
            $scheduler->register( 'privacy_cleanup', [ self::class, 'cleanup' ], DAY_IN_SECONDS, 100 );
        } );
    }

    public static function policy_content(): void {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }
        $content = '<p>'
            . esc_html__( 'نبض در خود وردپرس، تنظیمات افزونه، صف ارسال و گزارش عملیاتی، دسته‌بندی RFM، تگ‌های مشتری، موجودی و تاریخچهٔ کیف پول کش‌بک و در صورت استفاده از لینک کوتاه، اطلاعات کلیک را نگهداری می‌کند. داده‌های RFM و کش‌بک از سفارش‌ها و پروفایل مشتری در ووکامرس ساخته می‌شوند.', 'nabz-lite' )
            . '</p><p>'
            . esc_html__( 'تا پیش از اقدام مدیر برای اتصال سرویس، نبض اطلاعات فروشگاه را به سرویس بیرونی ارسال نمی‌کند. پس از اتصال، افزونه برای اعتبارسنجی و ارسال پیام با nabz.business ارتباط می‌گیرد. داده‌های ارسالی می‌توانند شامل دامنه، نسخه‌های وردپرس/ووکامرس/افزونه، شناسه و کلید عمومی نصب، توکن نصب، نوع رویداد، شماره موبایل گیرنده و پارامترهای لازم پیام مانند نام مشتری، شماره سفارش، مبلغ و لینک مرتبط باشند. متن نهایی پیام و وضعیت تحویل روی سرویس نبض پردازش می‌شوند. سیاست کامل حریم خصوصی و شرایط سرویس در https://nabz.business/legal.html در دسترس است.', 'nabz-lite' )
            . '</p><p>'
            . esc_html__( 'پس از اتصال حساب نبض، آمار ارسال موفق و کلیک شامل شناسهٔ هش‌شدهٔ پیام، نوع پیام، تعداد کلیک و زمان ارسال و اولین/آخرین کلیک نیز با سرویس نبض همگام می‌شود. همگام‌سازی آمار، شماره موبایل، نام مشتری، IP، مرورگر، متن پیام یا نشانی مقصد را ارسال نمی‌کند.', 'nabz-lite' )
            . '</p><p>'
            . esc_html__( 'نبض برای احراز درخواست‌ها یک کلید خصوصی Ed25519 را فقط در پایگاه داده همین وردپرس ذخیره می‌کند و کلید خصوصی را به سرویس ارسال نمی‌کند. حذف افزونه، داده‌های محلی اختصاصی نبض را پاک می‌کند؛ حذف داده‌های ذخیره‌شده روی سرویس بیرونی باید از حساب یا پشتیبانی نبض درخواست شود.', 'nabz-lite' )
            . '</p><p>'
            . esc_html__( 'افزودنی جداگانهٔ نبض پریمیوم، در صورت نصب و فعال‌بودن اشتراک، ممکن است برای OTP شماره موبایل، شناسه درخواست و کد واردشده و برای پیام‌رسان‌ها پلتفرم، شناسه یا شماره گیرنده و پارامترهای پیام را به nabz.business بفرستد. دادهٔ سبد رهاشده و انتساب فروش پریمیوم در جدول‌های اختصاصی همین وردپرس نیز ذخیره می‌شود. افزونه فرم رضایت بازاریابی ایجاد نمی‌کند؛ مدیر فروشگاه مسئول داشتن رضایت یا مبنای قانونی لازم است.', 'nabz-lite' )
            . '</p>';
        wp_add_privacy_policy_content( 'نبض', wp_kses_post( wpautop( $content, false ) ) );
    }

    public static function exporters( array $exporters ): array {
        $exporters['nabz'] = [
            'exporter_friendly_name' => __( 'داده‌های نبض', 'nabz-lite' ),
            'callback'               => [ self::class, 'export' ],
        ];
        return $exporters;
    }

    public static function erasers( array $erasers ): array {
        $erasers['nabz'] = [
            'eraser_friendly_name' => __( 'داده‌های نبض', 'nabz-lite' ),
            'callback'             => [ self::class, 'erase' ],
        ];
        return $erasers;
    }

    public static function export( string $email_address, int $page = 1 ): array {
        if ( $page > 1 ) {
            return [ 'data' => [], 'done' => true ];
        }
        global $wpdb;
        $user = get_user_by( 'email', $email_address );
        $user_id = $user ? (int) $user->ID : 0;
        $phone = $user_id > 0 ? (string) get_user_meta( $user_id, 'billing_phone', true ) : '';
        $items = [];

        $campaign_phone = Helpers::normalize_phone( $phone );
        if ( $campaign_phone !== '' && self::table_exists( CampaignAudiences::contacts_table() ) ) {
            $contact = $wpdb->get_row( $wpdb->prepare(
                'SELECT phone,name,source,label,permission,permission_at FROM ' . CampaignAudiences::contacts_table() . ' WHERE phone=%s',
                $campaign_phone
            ), ARRAY_A );
            if ( is_array( $contact ) ) {
                $items[] = self::export_item( 'campaign-contact', 'عضویت و اجازهٔ ارسال کمپین', $contact );
            }
        }

        if ( self::table_exists( CrmSchema::rfm_table() ) ) {
            $row = $wpdb->get_row(
                $wpdb->prepare(
                    'SELECT customer_id, email, phone, display_name, recency_days, frequency, monetary, segment, first_order_at, last_order_at, computed_at FROM ' . CrmSchema::rfm_table() . ' WHERE customer_id = %d OR email = %s LIMIT 1',
                    $user_id,
                    $email_address
                ),
                ARRAY_A
            ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            if ( is_array( $row ) ) {
                $items[] = self::export_item( 'rfm', 'پروفایل RFM و CRM نبض', $row );
            }
        }

        if ( $user_id > 0 ) {
            $tags = get_user_meta( $user_id, Tags::META_KEY, true );
            if ( ! empty( $tags ) ) {
                $items[] = self::export_item( 'tags', 'تگ‌های مشتری در نبض', [ 'tags' => $tags ] );
            }
        }

        if ( $user_id > 0 && self::table_exists( CashbackSchema::transactions_table() ) ) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT id, event_key, transaction_type, amount_irr, order_id, refund_id, metadata, created_at FROM ' . CashbackSchema::transactions_table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 500',
                    $user_id
                ),
                ARRAY_A
            ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            foreach ( (array) $rows as $row ) {
                $items[] = self::export_item( 'cashback-' . (int) $row['id'], 'تاریخچه کیف پول کش‌بک نبض', $row );
            }
        }

        if ( self::table_exists( AnalyticsSchema::clicks_table() ) && ( $user_id > 0 || $phone !== '' ) ) {
            $rows = $wpdb->get_results(
                $wpdb->prepare(
                    'SELECT campaign, message_type, target_url, sent_at, first_clicked_at, last_clicked_at, click_count, ip, user_agent FROM ' . AnalyticsSchema::clicks_table() . ' WHERE user_id = %d OR mobile = %s ORDER BY id DESC LIMIT 200',
                    $user_id,
                    $phone
                ),
                ARRAY_A
            ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            foreach ( (array) $rows as $index => $row ) {
                $items[] = self::export_item( 'click-' . (int) $index, 'سابقه لینک و کلیک نبض', $row );
            }
        }

        foreach ( self::jobs_for_user( $user_id, $phone ) as $row ) {
            $items[] = self::export_item( 'job-' . (int) $row['id'], 'صف و سابقه ارسال نبض', [
                'status'     => $row['status'],
                'created_at' => $row['created_at'],
                'payload'    => $row['payload'],
            ] );
        }

        return [ 'data' => $items, 'done' => true ];
    }

    public static function erase( string $email_address, int $page = 1 ): array {
        if ( $page > 1 ) {
            return [ 'items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true ];
        }
        global $wpdb;
        $user = get_user_by( 'email', $email_address );
        $user_id = $user ? (int) $user->ID : 0;
        $phone = $user_id > 0 ? (string) get_user_meta( $user_id, 'billing_phone', true ) : '';
        $removed = false;

        if ( $user_id > 0 ) {
            $removed = delete_user_meta( $user_id, Tags::META_KEY ) || $removed;
            $removed = delete_user_meta( $user_id, '_nabz_last_campaign_queued_at' ) || $removed;
        }
        $campaign_phone = Helpers::normalize_phone( $phone );
        if ( $campaign_phone !== '' && self::table_exists( CampaignAudiences::contacts_table() ) ) {
            $updated = $wpdb->update(
                CampaignAudiences::contacts_table(),
                [ 'name' => '', 'label' => '', 'permission' => 'blocked', 'last_queued' => 0 ],
                [ 'phone' => $campaign_phone ],
                [ '%s', '%s', '%s', '%d' ],
                [ '%s' ]
            );
            $removed = $updated > 0 || $removed;
        }
        if ( self::table_exists( CrmSchema::rfm_table() ) ) {
            $deleted = $wpdb->query( $wpdb->prepare(
                'DELETE FROM ' . CrmSchema::rfm_table() . ' WHERE customer_id = %d OR email = %s',
                $user_id,
                $email_address
            ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $removed = $deleted > 0 || $removed;
        }
        if ( self::table_exists( AnalyticsSchema::clicks_table() ) && ( $user_id > 0 || $phone !== '' ) ) {
            $updated = $wpdb->query( $wpdb->prepare(
                'UPDATE ' . AnalyticsSchema::clicks_table() . ' SET user_id = NULL, mobile = NULL, ip = NULL, user_agent = NULL WHERE user_id = %d OR mobile = %s',
                $user_id,
                $phone
            ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            $removed = $updated > 0 || $removed;
        }
        if ( self::table_exists( JobsSchema::jobs_table() ) ) {
            foreach ( self::jobs_for_user( $user_id, $phone ) as $job ) {
                $deleted = $wpdb->delete( JobsSchema::jobs_table(), [ 'id' => (int) $job['id'] ], [ '%d' ] );
                $removed = $deleted > 0 || $removed;
            }
        }

        return [
            'items_removed'  => $removed,
            'items_retained' => true,
            'messages'       => [ __( 'سفارش‌های منبع و دفتر مالی کش‌بک برای حفظ موجودی و سابقهٔ مالی مشتری نگه داشته می‌شوند. شمارهٔ لغوشده فقط برای رعایت لغو ارسال نگه داشته می‌شود. داده‌های منبع ووکامرس و نسخه‌های پردازش‌شده در nabz.business نیز با این ابزار حذف نمی‌شوند.', 'nabz-lite' ) ],
            'done'           => true,
        ];
    }

    /** Apply the local retention periods documented in the plugin readme. */
    public static function cleanup(): void {
        global $wpdb;
        $click_cutoff = gmdate( 'Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS );
        $job_cutoff   = gmdate( 'Y-m-d H:i:s', time() - 365 * DAY_IN_SECONDS );

        if ( self::table_exists( AnalyticsSchema::clicks_table() ) ) {
            $wpdb->query( $wpdb->prepare(
                'UPDATE ' . AnalyticsSchema::clicks_table() . ' SET user_id = NULL, mobile = NULL, ip = NULL, user_agent = NULL WHERE sent_at < %s AND (user_id IS NOT NULL OR mobile IS NOT NULL OR ip IS NOT NULL OR user_agent IS NOT NULL)',
                $click_cutoff
            ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        }
        if ( self::table_exists( JobsSchema::logs_table() ) ) {
            $wpdb->query( $wpdb->prepare(
                'DELETE FROM ' . JobsSchema::logs_table() . ' WHERE created_at < %s',
                $click_cutoff
            ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        }
        if ( self::table_exists( JobsSchema::jobs_table() ) ) {
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM " . JobsSchema::jobs_table() . " WHERE created_at < %s AND status IN ('completed','dead')",
                $job_cutoff
            ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        }
    }

    /** @return array<int,array<string,mixed>> */
    private static function jobs_for_user( int $user_id, string $phone ): array {
        global $wpdb;
        if ( ! self::table_exists( JobsSchema::jobs_table() ) || ( $user_id <= 0 && $phone === '' ) ) {
            return [];
        }
        $needles = [];
        if ( $user_id > 0 ) {
            $needles[] = '%' . $wpdb->esc_like( '"user_id":' . $user_id ) . '%';
        }
        if ( $phone !== '' ) {
            $needles[] = '%' . $wpdb->esc_like( $phone ) . '%';
        }
        if ( count( $needles ) === 2 ) {
            $query = $wpdb->prepare(
                'SELECT id, payload, status, created_at FROM ' . JobsSchema::jobs_table() . ' WHERE payload LIKE %s OR payload LIKE %s ORDER BY id DESC LIMIT 200',
                $needles[0],
                $needles[1]
            );
        } else {
            $query = $wpdb->prepare(
                'SELECT id, payload, status, created_at FROM ' . JobsSchema::jobs_table() . ' WHERE payload LIKE %s ORDER BY id DESC LIMIT 200',
                $needles[0]
            );
        }
        $rows = $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        return is_array( $rows ) ? $rows : [];
    }

    private static function table_exists( string $table ): bool {
        global $wpdb;
        return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) === $table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    }

    /** @param array<string,mixed> $values */
    private static function export_item( string $id, string $name, array $values ): array {
        $data = [];
        foreach ( $values as $key => $value ) {
            $data[] = [
                'name'  => sanitize_text_field( (string) $key ),
                'value' => is_scalar( $value ) || $value === null ? (string) $value : wp_json_encode( $value ),
            ];
        }
        return [ 'group_id' => 'nabz', 'group_label' => 'نبض', 'item_id' => 'nabz-' . sanitize_key( $id ), 'data' => $data ];
    }
}
