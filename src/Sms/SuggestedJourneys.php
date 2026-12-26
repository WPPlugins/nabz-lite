<?php
namespace Nabz\Sms;

defined( 'ABSPATH' ) || exit;

use Nabz\Cashback\Service as Cashback;
use Nabz\Product\Features;
use Nabz\Settings\Options;

/** Opt-in groups of existing customer message triggers. */
final class SuggestedJourneys {
    private const CATALOGUE = [
        'order-updates' => [
            'title' => 'پیگیری سفارش',
            'icon' => 'box',
            'steps' => [
                'order_processing' => [ 'سفارش وارد مرحلهٔ انجام می‌شود', 'تأیید ثبت سفارش' ],
                'order_shipped' => [ 'سفارش ارسال می‌شود', 'اطلاع‌رسانی ارسال و رهگیری' ],
                'order_completed' => [ 'سفارش تکمیل می‌شود', 'اطلاع‌رسانی تکمیل سفارش' ],
            ],
        ],
        'cart-recovery' => [
            'title' => 'یادآوری سبد رهاشده',
            'icon' => 'cart',
            'steps' => [
                'abandoned_cart' => [ 'مشتری خرید را نیمه‌کاره رها می‌کند', 'یادآوری همراه با لینک ادامهٔ خرید' ],
            ],
        ],
        'welcome' => [
            'title' => 'خوش‌آمد به مشتری تازه',
            'icon' => 'users',
            'steps' => [
                'user_registered' => [ 'مشتری با شماره موبایل حساب می‌سازد', 'پیام خوش‌آمدگویی' ],
            ],
        ],
        'birthday' => [
            'title' => 'هدیهٔ تولد مشتری',
            'icon' => 'gift',
            'steps' => [
                'birthday' => [ 'تاریخ تولد ثبت‌شدهٔ مشتری می‌رسد', 'تبریک تولد با کد تخفیف ۱۰٪' ],
            ],
        ],
        'repeat-offer' => [
            'title' => 'پیشنهاد خرید بعدی',
            'icon' => 'tag',
            'steps' => [
                'post_purchase_discount' => [ 'سفارش مشتری تکمیل می‌شود', 'کد تخفیف ۱۰٪ برای خرید بعدی' ],
            ],
        ],
        'cashback' => [
            'title' => 'اطلاع‌رسانی اعتبار کش‌بک',
            'icon' => 'gift',
            'steps' => [
                'cashback_earned' => [ 'کش‌بک به کیف پول اضافه می‌شود', 'اعلام اعتبار خرید' ],
                'cashback_redeemed' => [ 'مشتری از اعتبارش استفاده می‌کند', 'تأیید مصرف اعتبار' ],
            ],
        ],
    ];

    private const BY_CATEGORY = [
        'home-kitchen'   => [ 'cart-recovery', 'repeat-offer', 'order-updates' ],
        'home-appliance' => [ 'order-updates', 'cart-recovery', 'welcome' ],
        'fashion'        => [ 'birthday', 'cart-recovery', 'welcome' ],
        'grocery'        => [ 'repeat-offer', 'cart-recovery', 'cashback' ],
        'beauty'         => [ 'repeat-offer', 'birthday', 'cart-recovery' ],
        'tools'          => [ 'order-updates', 'cart-recovery', 'repeat-offer' ],
        'automotive'     => [ 'order-updates', 'repeat-offer', 'cart-recovery' ],
        'culture-art'    => [ 'welcome', 'birthday', 'cart-recovery' ],
        'books'          => [ 'repeat-offer', 'welcome', 'cashback' ],
        'health-medical' => [ 'order-updates', 'repeat-offer', 'cart-recovery' ],
        'digital'        => [ 'cart-recovery', 'order-updates', 'welcome' ],
        'kids-toys'      => [ 'birthday', 'welcome', 'cart-recovery' ],
        'sports-travel'  => [ 'cart-recovery', 'repeat-offer', 'order-updates' ],
        'gold-jewelry'   => [ 'order-updates', 'cart-recovery', 'birthday' ],
    ];

    public static function recommendations( string $category ): array {
        $keys = self::BY_CATEGORY[ $category ] ?? [ 'order-updates', 'cart-recovery', 'welcome' ];
        $journeys = [];
        foreach ( $keys as $key ) {
            $journeys[ $key ] = self::CATALOGUE[ $key ];
        }
        // A change of category never hides a workflow the shop has enabled.
        foreach ( self::CATALOGUE as $key => $journey ) {
            if ( ! isset( $journeys[ $key ] ) && self::generation( $key ) !== '' ) {
                $journeys[ $key ] = $journey;
            }
        }
        return $journeys;
    }

    public static function has( string $key ): bool {
        return isset( self::CATALOGUE[ $key ] );
    }

    public static function requirement( string $key ): string {
        $types = array_keys( self::CATALOGUE[ $key ]['steps'] ?? [] );
        if ( ! $types ) {
            return 'unknown';
        }
        if ( $key !== 'welcome' && ! class_exists( 'WooCommerce' ) ) {
            return 'woocommerce';
        }
        if ( ! Features::premium_active() && array_diff( $types, MessageGroups::free_types() ) ) {
            return 'premium';
        }
        if ( $key === 'cashback' && ! ( new Cashback() )->enabled() ) {
            return 'cashback';
        }
        $allowed = Options::active_message_types();
        return $allowed && array_diff( $types, $allowed ) ? 'event' : '';
    }

    public static function generation( string $key ): string {
        $generation = self::has( $key ) ? get_option( 'nabz_journey_' . $key, '' ) : '';
        return is_string( $generation ) ? $generation : '';
    }

    public static function set_enabled( string $key, bool $enabled ): void {
        if ( ! self::has( $key ) || $enabled === ( self::generation( $key ) !== '' ) ) {
            return;
        }
        update_option( 'nabz_journey_' . $key, $enabled ? wp_generate_uuid4() : '', true );
    }

    public static function key_for_event( string $type ): string {
        foreach ( self::CATALOGUE as $key => $journey ) {
            if ( isset( $journey['steps'][ $type ] ) ) {
                return $key;
            }
        }
        return '';
    }

    /** Queued work is tied to the activation that enabled it. */
    public static function active_generation( string $type ): string {
        $key = self::key_for_event( $type );
        $generation = self::generation( $key );
        return $generation !== '' && self::requirement( $key ) === '' ? $generation : '';
    }

    public static function active_event_types(): array {
        $types = [];
        foreach ( self::CATALOGUE as $key => $journey ) {
            if ( self::generation( $key ) !== '' && self::requirement( $key ) === '' ) {
                $types = array_merge( $types, array_keys( $journey['steps'] ) );
            }
        }
        return $types;
    }
}
