<?php
namespace Nabz\Sms;

defined( 'ABSPATH' ) || exit;

use Nabz\Cashback\Service as Cashback;
use Nabz\Crm\WinbackEngine;
use Nabz\Messengers\Channels;
use Nabz\Product\Features;
use Nabz\Settings\CartRecovery;
use Nabz\Settings\Options;

/** Read-only view of storefront triggers and the current store configuration. */
final class CustomerFlows {
    private const OTP = [ 'otp_login', 'otp_checkout' ];

    public static function groups(): array {
        $groups = MessageGroups::event_groups();
        $groups['security'] = [ 'label' => 'ورود و پرداخت امن', 'icon' => 'shield', 'types' => self::OTP ];
        $rules = self::triggers();
        foreach ( $groups as &$group ) {
            $group['flows'] = [];
            foreach ( $group['types'] as $type ) {
                if ( ! isset( $rules[ $type ] ) ) {
                    continue;
                }
                [ $trigger, $timing, $settings ] = $rules[ $type ];
                $group['flows'][ $type ] = [
                    'label'    => self::label( $type ),
                    'trigger'  => $trigger,
                    'timing'   => $timing,
                    'settings' => $settings,
                ];
            }
            unset( $group['types'] );
        }
        unset( $group );
        return $groups;
    }

    /** The roadmap covers automatic triggers currently configured for SMS delivery. */
    public static function active_groups( array $groups, ?Channels $channels, Cashback $cashback ): array {
        if ( ! Options::delivery_connected() ) {
            return [];
        }
        $routes = $channels ? $channels->routes() : [];
        $sms_enabled = Options::get( 'notify_customers_enabled', true ) && ( ! $channels || $channels->sms_enabled( false ) );
        $otp_ready = ! GatewaySettings::external() || ! empty( GatewaySettings::profile()['patterns']['otp_login']['code'] );
        $allowed = Options::active_message_types();
        $premium = Features::premium_active();
        $free = MessageGroups::free_types();
        $cashback_enabled = $cashback->enabled();
        $cart_type = CartRecovery::message_type();
        $active = [];

        foreach ( $groups as $key => $group ) {
            $flows = [];
            foreach ( $group['flows'] as $type => $flow ) {
                if ( ! self::enabled( $type, $cart_type, $cashback_enabled ) ) {
                    continue;
                }
                $message_type = $type === 'abandoned_cart' ? $cart_type : $type;
                if ( in_array( $type, self::OTP, true ) ) {
                    if ( ! $otp_ready ) {
                        continue;
                    }
                } elseif ( $type === 'campaign' || ! $sms_enabled || isset( $routes[ $message_type ] )
                    || ( ! $premium && ! in_array( $type, $free, true ) )
                    || ( $allowed && ! in_array( $message_type, $allowed, true ) ) ) {
                    continue;
                }
                if ( $type === 'abandoned_cart' && $cart_type === 'cart_recovery_followup' ) {
                    $flow['label'] = 'پیشنهاد تخفیف برای سبد رهاشده';
                }
                $flows[ $type ] = $flow;
            }
            if ( $flows ) {
                $group['flows'] = $flows;
                $active[ $key ] = $group;
            }
        }
        return $active;
    }

    public static function label( string $type ): string {
        return [
            'otp_login' => 'کد تأیید ورود و ثبت‌نام',
            'otp_checkout' => 'کد تأیید هنگام خرید',
        ][ $type ] ?? MessageGroups::label( $type );
    }

    private static function enabled( string $type, string $cart_type, bool $cashback_enabled ): bool {
        switch ( $type ) {
            case 'otp_checkout':
                return Options::get( 'sms_login_enabled', true ) && Options::get( 'checkout_otp_enabled', false );
            case 'otp_login':
                // Password mode still verifies first-time registration by SMS.
                return (bool) Options::get( 'sms_login_enabled', true );
            case 'abandoned_cart':
                return $cart_type !== '' && ( $cart_type !== 'cart_recovery_followup' || (float) Options::get( 'abandoned_cart_discount_percent', 0 ) > 0 );
            case 'cashback_earned':
            case 'cashback_redeemed':
                return $cashback_enabled && Options::is_message_enabled( $type );
            case 'cashback_expiring':
                return (int) Options::get( 'cashback_expiry_reminder_days', 3 ) > 0 && Options::is_message_enabled( $type );
            case 'reorder_reminder':
                return Options::get( 'reorder_enabled', false ) && Options::is_message_enabled( $type );
        }
        if ( in_array( $type, WinbackEngine::STEPS, true ) && ! Options::get( 'winback_enabled', false ) ) {
            return false;
        }
        return Options::is_message_enabled( $type );
    }

    /** Executable triggers, with their owner-facing timing and settings destination. */
    private static function triggers(): array {
        $messages = 'nabz-messages';
        $timing = 'nabz-timing';
        $cashback = 'nabz-cashback';
        $winback = 'nabz-winback';
        $login = 'nabz-login';
        $days = static fn ( string $key, int $default ): string => (string) max( 1, (int) Options::get( $key, $default ) );
        $cart_minutes = max( 0, (int) Options::get( 'abandoned_cart_delay_min', 420 ) );
        $gap = $days( 'winback_step_gap_days', 4 );
        $checkout_timing = [
            'page_entry'     => 'با ورود به سبد یا صفحهٔ پرداخت',
            'cart_entry'     => 'با ورود به سبد خرید',
            'checkout_entry' => 'با ورود به صفحهٔ پرداخت',
        ][ Options::get( 'checkout_otp_login_timing', 'place_order' ) ] ?? 'هنگام ثبت سفارش';

        return [
            'order_processing'       => [ 'سفارش وارد وضعیت «در حال انجام» می‌شود.', '', $messages ],
            'order_shipped'          => [ 'سفارش به وضعیت ارسال‌شده می‌رسد یا کد رهگیری برای ارسال ثبت می‌شود.', 'پس از آماده‌شدن اطلاعات رهگیری و بر اساس تنظیمات ارسال سفارش', $messages ],
            'order_completed'        => [ 'سفارش در ووکامرس تکمیل می‌شود.', '', $messages ],
            'payment_success'        => [ 'ووکامرس پرداخت موفق سفارش را ثبت می‌کند.', '', $messages ],
            'payment_failed'         => [ 'سفارش به وضعیت پرداخت ناموفق می‌رسد.', '', $messages ],
            'order_cancelled'        => [ 'سفارش لغو می‌شود.', '', $messages ],
            'order_on_hold'          => [ 'سفارش به وضعیت «در انتظار بررسی» می‌رسد.', '', $messages ],
            'order_refunded'         => [ 'سفارش به وضعیت بازپرداخت‌شده می‌رسد.', '', $messages ],
            'delivery_eta'           => [ 'برای سفارشِ ارسال‌شده تاریخ تقریبی تحویل در دسترس است.', 'پس از مشخص‌شدن تاریخ تحویل', $timing ],
            'abandoned_cart'         => [ 'مشتری سبد خرید را بدون تکمیل سفارش رها می‌کند.', 'پس از دست‌کم ' . $cart_minutes . ' دقیقه بی‌فعالیتی', $timing ],
            'post_purchase_discount' => [ 'سفارش مشتری تکمیل می‌شود.', $days( 'post_purchase_delay_days', 7 ) . ' روز پس از تکمیل سفارش', $timing ],
            'reorder_reminder'       => [ 'سفارش مشمول یادآور خرید مجدد تکمیل می‌شود.', $days( 'reorder_delay_days', 30 ) . ' روز پس از تکمیل سفارش', $timing ],
            'campaign'               => [ 'مدیر فروشگاه ارسال کمپین به مخاطبان انتخاب‌شده را تأیید می‌کند.', 'با تأیید مدیر فروشگاه', $messages ],
            'discount_expiry'        => [ 'کد تخفیفِ استفاده‌شده توسط مشتری به انقضا نزدیک می‌شود.', 'در بررسی روزانه، حداکثر ۲ روز مانده به انقضا', $messages ],
            'cashback_earned'        => [ 'اعتبار کش‌بک خرید به کیف پول مشتری اضافه می‌شود.', '', $cashback ],
            'cashback_redeemed'      => [ 'مشتری از موجودی کیف پول برای پرداخت سفارش استفاده می‌کند.', '', $cashback ],
            'cashback_expiring'      => [ 'اعتبار مصرف‌نشدهٔ کیف پول به انقضا نزدیک می‌شود.', 'در بررسی روزانه، حداکثر ' . max( 0, min( 30, (int) Options::get( 'cashback_expiry_reminder_days', 3 ) ) ) . ' روز مانده به انقضا', $cashback ],
            'user_registered'        => [ 'حساب مشتری در فروشگاه ساخته می‌شود.', '', $messages ],
            'birthday'               => [ 'تاریخ تولد ثبت‌شدهٔ مشتری با امروز یکی است.', 'در بررسی روزانه', $messages ],
            'inactive_customer'      => [ 'از آخرین خرید مشتری مدت تعیین‌شده می‌گذرد.', 'در بررسی روزانه، بعد از ' . $days( 'inactive_customer_days', 30 ) . ' روز بدون خرید', $timing ],
            'winback_soft'           => [ 'مشتری واجد شرایط وارد دنبالهٔ بازگشت می‌شود.', 'مرحلهٔ اول، در اولین اجرای دنباله', $winback ],
            'winback_offer'          => [ 'مشتری پس از یادآوری اول هنوز خرید نکرده است.', 'مرحلهٔ دوم، ' . $gap . ' روز پس از مرحلهٔ قبل', $winback ],
            'winback_last'           => [ 'مشتری پس از پیشنهاد بازگشت هنوز خرید نکرده است.', 'مرحلهٔ سوم، ' . $gap . ' روز پس از مرحلهٔ قبل', $winback ],
            'high_views'             => [ 'بازدید محصول به آستانهٔ تعیین‌شده می‌رسد.', '', $timing ],
            'back_in_stock'          => [ 'محصول دوباره موجود می‌شود.', '', $messages ],
            'out_of_stock'           => [ 'موجودی محصول تمام می‌شود.', '', $messages ],
            'wishlist_discounted'    => [ 'قیمت یا قیمت ویژهٔ محصولِ فهرست علاقه‌مندی تغییر می‌کند.', '', $messages ],
            'otp_login'              => [ 'مشتری برای ورود یا تأیید شماره هنگام ثبت‌نام درخواست کد می‌دهد.', 'در همان درخواست', $login ],
            'otp_checkout'           => [ 'مشتری برای تأیید شماره هنگام خرید درخواست کد می‌دهد.', $checkout_timing, $login ],
        ];
    }
}
