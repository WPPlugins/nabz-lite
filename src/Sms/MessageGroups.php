<?php
namespace Nabz\Sms;

defined( 'ABSPATH' ) || exit;

/**
 * Canonical grouping of SMS message types into categories. Shared by the
 * Messages admin page (tabs) and the Analytics page (category filter) so both
 * stay in sync.
 */
class MessageGroups {
    // Temporarily hidden on the message settings screen, including delivery routes.
    private const HIDDEN_SETTINGS_TYPES = [
        'reorder_reminder',
        'delivery_eta',
        'payment_success',
        'payment_failed',
        'loyalty_milestone',
    ];

    /** @param string[] $types */
    public static function settings_types( array $types ): array {
        return array_values( array_diff( $types, self::HIDDEN_SETTINGS_TYPES ) );
    }

    /** Filter the groups already selected for the settings screen. */
    public static function settings_groups( array $groups, array $exclude = [] ): array {
        foreach ( $groups as $key => $group ) {
            $groups[ $key ]['types'] = self::settings_types( array_diff( $group['types'], $exclude ) );
        }
        return array_filter( $groups, static fn ( array $group ): bool => ! empty( $group['types'] ) );
    }

    /**
     * @return array<string,array{label:string,icon:string,types:string[]}>
     */
    public static function groups(): array {
        return [
            'order'    => [
                'label' => 'سفارش و پرداخت',
                'icon'  => 'cart',
                // ترتیب نمایش: ثبت سفارش → ارسال → تکمیل، سپس بقیه‌ی وضعیت‌ها.
                'types' => [ 'order_processing', 'order_shipped', 'order_completed', 'payment_success', 'payment_failed', 'order_cancelled', 'order_on_hold', 'order_refunded', 'delivery_eta' ],
            ],
            'sales'    => [
                'label' => 'سبد خرید و فروش',
                'icon'  => 'megaphone',
                'types' => [ 'abandoned_cart', 'cart_recovery_followup', 'post_purchase_discount', 'reorder_reminder', 'campaign', 'discount_expiry', 'first_order_thanks', 'review_request' ],
            ],
            'cashback' => [
                'label' => 'کش‌بک و کیف پول',
                'icon'  => 'gift',
                'types' => [ 'cashback_earned', 'cashback_redeemed', 'cashback_expiring' ],
            ],
            'customer' => [
                'label' => 'مشتری',
                'icon'  => 'users',
                // otp_login عمداً اینجا نیست — وضعیت ورود در صفحهٔ «ورود با پیامک» مدیریت می‌شود.
                'types' => [ 'user_registered', 'birthday', 'inactive_customer', 'customer_winback', 'loyalty_milestone' ],
            ],
            'winback'  => [
                'label' => 'بازگشت مشتری (اتوماسیون)',
                'icon'  => 'clock',
                'types' => [ 'winback_soft', 'winback_offer', 'winback_last' ],
            ],
            'product'  => [
                'label' => 'محصول و موجودی',
                'icon'  => 'box',
                'types' => [ 'high_views', 'back_in_stock', 'out_of_stock', 'stock_running_low', 'price_drop' ],
            ],
            'wishlist' => [
                'label' => 'لیست علاقه‌مندی',
                'icon'  => 'heart',
                'types' => [ 'wishlist_reminder', 'wishlist_discounted' ],
            ],
        ];
    }

    /** Category keys selected by default on the analytics filter. */
    public static function default_keys(): array {
        return [ 'sales', 'wishlist', 'product' ];
    }

    /** The discount variant shares its cart automation's controls. */
    public static function event_groups(): array {
        $groups = self::groups();
        foreach ( $groups as &$group ) {
            $group['types'] = array_values( array_diff( $group['types'], [ 'cart_recovery_followup' ] ) );
        }
        unset( $group );
        return $groups;
    }

    /**
     * Canonical Persian label for every SMS message_type. Single source of truth
     * shared by the Messages/Logs/Analytics/Sales pages so a type renders the same
     * everywhere. Unknown types fall back to the raw code.
     *
     * @return array<string,string>
     */
    public static function labels(): array {
        return [
            'order_processing'       => 'ثبت سفارش',
            'order_shipped'          => 'ارسال سفارش',
            'order_completed'        => 'تکمیل سفارش',
            'order_cancelled'        => 'لغو سفارش',
            'order_on_hold'          => 'سفارش در انتظار',
            'order_refunded'         => 'بازپرداخت سفارش',
            'delivery_eta'            => 'زمان تقریبی تحویل',
            'payment_success'        => 'پرداخت موفق',
            'payment_failed'         => 'پرداخت ناموفق',
            'abandoned_cart'         => 'سبد خرید رهاشده',
            'post_purchase_discount' => 'تخفیف پس از خرید',
            'reorder_reminder'       => 'یادآور خرید مجدد',
            'cart_recovery_followup' => 'پیگیری سبد رهاشده',
            'campaign'               => 'کمپین تبلیغاتی',
            'discount_expiry'        => 'انقضای کد تخفیف',
            'first_order_thanks'     => 'تشکر از اولین خرید',
            'review_request'         => 'درخواست ثبت نظر',
            'cashback_earned'        => 'افزوده‌شدن کش‌بک',
            'cashback_redeemed'      => 'مصرف اعتبار کش‌بک',
            'cashback_expiring'      => 'یادآوری انقضای کش‌بک',
            'user_registered'        => 'ثبت‌نام کاربر',
            'birthday'               => 'تبریک تولد',
            'inactive_customer'      => 'مشتری غیرفعال',
            'customer_winback'       => 'دعوت به بازگشت مشتری',
            'loyalty_milestone'      => 'ارتقای سطح وفاداری',
            'winback_soft'           => 'بازگشت مشتری (یادآوری)',
            'winback_offer'          => 'بازگشت مشتری (پیشنهاد)',
            'winback_last'           => 'بازگشت مشتری (آخرین تلاش)',
            'high_views'             => 'محصول پربازدید',
            'back_in_stock'          => 'بازگشت به موجودی',
            'out_of_stock'           => 'اتمام موجودی',
            'stock_running_low'      => 'هشدار موجودی کم',
            'price_drop'             => 'کاهش قیمت',
            'wishlist_reminder'      => 'یادآور لیست علاقه‌مندی',
            'wishlist_discounted'    => 'تخفیف محصول علاقه‌مندی',
            'otp_login'              => 'کد یکبارمصرف ورود',
            'admin_notice'           => 'اطلاع‌رسانی به مدیر',
        ];
    }

    /** Persian label for one message_type (raw code if unknown). */
    public static function label( string $type ): string {
        return self::labels()[ $type ] ?? $type;
    }

    /** Every message type that belongs to a known group (used to compute «سایر»). */
    public static function all_types(): array {
        $out = [];
        foreach ( self::groups() as $g ) {
            $out = array_merge( $out, $g['types'] );
        }
        return array_values( array_unique( $out ) );
    }

    /** Message types exposed as customer event switches in the plugin. */
    public static function customer_types(): array {
        return array_values( array_diff( self::all_types(), [ 'campaign' ] ) );
    }

    /** Transactional and cart-recovery switches included in the free plugin. */
    public static function free_types(): array {
        return [
            'order_processing',
            'order_completed',
            'order_cancelled',
            'order_on_hold',
            'order_refunded',
            'delivery_eta',
            'payment_success',
            'payment_failed',
            'user_registered',
            'order_shipped',
            'abandoned_cart',
            'cart_recovery_followup',
            'cashback_earned',
            'cashback_redeemed',
            'cashback_expiring',
        ];
    }

    /** Events for which the backend owns a dedicated store-admin message. */
    public static function admin_types(): array {
        return [
            'order_processing', 'order_completed', 'order_shipped',
            'order_cancelled', 'order_on_hold', 'order_refunded',
            'payment_success', 'payment_failed',
            'back_in_stock', 'out_of_stock', 'user_registered',
        ];
    }

    public static function has_admin( string $type ): bool {
        return in_array( $type, self::admin_types(), true );
    }

    /**
     * Flatten a set of group keys into their message types.
     *
     * @param string[] $keys
     * @return string[]
     */
    public static function types_for( array $keys ): array {
        $groups = self::groups();
        $out = [];
        foreach ( $keys as $k ) {
            if ( isset( $groups[ $k ] ) ) {
                $out = array_merge( $out, $groups[ $k ]['types'] );
            }
        }
        return array_values( array_unique( $out ) );
    }
}
