<?php
namespace Nabz\Settings;

defined( 'ABSPATH' ) || exit;

use Nabz\Sms\SuggestedJourneys;

/** One cart automation, with two server-owned message variants. */
final class CartRecovery {
    public const TYPES = [ 'abandoned_cart', 'cart_recovery_followup' ];

    public static function message_type(): string {
        $type = self::configured_type();
        if ( ! MessageEvents::customer_enabled( $type ) && SuggestedJourneys::active_generation( 'abandoned_cart' ) !== '' ) {
            return 'abandoned_cart';
        }
        return $type;
    }

    public static function configured_type(): string {
        // Adopt existing discount-only configurations without a migration. If
        // both legacy switches were on, prefer one offer over two messages.
        foreach ( array_reverse( self::TYPES ) as $type ) {
            if ( Options::is_message_enabled( $type ) ) {
                return $type;
            }
        }
        return '';
    }

    /** Parse the shared controls on both Messages and Timing. */
    public static function posted_settings( array $post, ?array $enabled = null ): array {
        $changes = [];
        if ( isset( $post['cart_recovery_mode'] ) ) {
            $type = sanitize_key( (string) $post['cart_recovery_mode'] );
            if ( $type !== '' && ! in_array( $type, self::TYPES, true ) ) {
                wp_die( 'نوع پیام بازیابی سبد معتبر نیست.', '', [ 'response' => 422, 'back_link' => true ] );
            }
            $percent = (float) ( $post['abandoned_cart_discount_percent'] ?? Options::get( 'abandoned_cart_discount_percent', 0 ) );
            // A legacy offer with no discount must not block unrelated message settings.
            if ( $type === 'cart_recovery_followup' && $percent <= 0
                && ( ! MessageEvents::customer_enabled( $type ) || self::message_type() !== $type
                    || $percent !== (float) Options::get( 'abandoned_cart_discount_percent', 0 ) ) ) {
                wp_die( 'برای پیام پیشنهاد تخفیف، درصد تخفیف را بیشتر از صفر وارد کنید.', '', [ 'response' => 422, 'back_link' => true ] );
            }
            $enabled = $enabled ?? (array) Options::get( 'enabled_messages', [] );
            foreach ( self::TYPES as $variant ) {
                $enabled[ $variant ] = $variant === $type;
            }
            $changes['enabled_messages'] = $enabled;
        }
        if ( isset( $post['abandoned_cart_delay_min'] ) ) {
            $changes['abandoned_cart_delay_min'] = max( 5, (int) $post['abandoned_cart_delay_min'] );
        }
        if ( isset( $post['abandoned_cart_discount_percent'] ) ) {
            $changes['abandoned_cart_discount_percent'] = max( 0, min( 100, (float) $post['abandoned_cart_discount_percent'] ) );
        }
        if ( isset( $post['cart_recovery_mode'] ) || isset( $post['abandoned_cart_delay_min'] ) ) {
            $changes['frictionless_cart_enabled'] = ! empty( $post['frictionless_cart_enabled'] );
        }
        return $changes;
    }
}
