<?php
namespace Nabz\Settings;

defined( 'ABSPATH' ) || exit;

use Nabz\Sms\MessageGroups;
use Nabz\Sms\SuggestedJourneys;

/** Per-event audience switches, with compatibility for the old store-wide switches. */
final class MessageEvents {
    public static function managed( string $type ): bool {
        return ! empty( Options::get( 'managed_message_events', [] )[ $type ] );
    }

    public static function customer_delivery_enabled( string $type ): bool {
        return self::customer_enabled( $type ) || SuggestedJourneys::active_generation( $type ) !== '';
    }

    public static function customer_enabled( string $type ): bool {
        return Options::is_message_enabled( $type )
            && ( self::managed( $type ) || Options::get( 'notify_customers_enabled', true ) );
    }

    public static function admin_enabled( string $type ): bool {
        return MessageGroups::has_admin( $type )
            && ! empty( Options::get( 'enabled_admin_messages', [] )[ $type ] )
            && ( self::managed( $type ) || ( Options::get( 'notify_admin_enabled', false ) && self::customer_enabled( $type ) ) );
    }

    public static function admin_notices_enabled(): bool {
        return Options::normalize_boolean(
            Options::get( 'admin_notices_enabled' ),
            (bool) Options::get( 'notify_admin_enabled', false )
        );
    }

    /** Save only the event types editable in this edition. */
    public static function posted_settings( array $post, array $types ): array {
        $posted_customers = is_array( $post['enabled'] ?? null ) ? $post['enabled'] : [];
        $posted_admins = is_array( $post['enabled_admin'] ?? null ) ? $post['enabled_admin'] : [];
        $customers = (array) Options::get( 'enabled_messages', [] );
        $admins = (array) Options::get( 'enabled_admin_messages', [] );
        $managed = (array) Options::get( 'managed_message_events', [] );
        foreach ( $types as $type ) {
            $customers[ $type ] = ( $posted_customers[ $type ] ?? '' ) === '1';
            $managed[ $type ] = true;
            if ( MessageGroups::has_admin( $type ) ) {
                $admins[ $type ] = ( $posted_admins[ $type ] ?? '' ) === '1';
            }
        }
        unset( $admins['abandoned_cart'], $admins['cart_recovery_followup'] );

        return [
            'enabled_messages'       => $customers,
            'enabled_admin_messages' => $admins,
            'managed_message_events' => $managed,
        ];
    }
}
