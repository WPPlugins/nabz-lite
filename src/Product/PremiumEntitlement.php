<?php
namespace Nabz\Product;

defined( 'ABSPATH' ) || exit;

use Nabz\Api\Client;
use Nabz\Settings\Options;

/** Cached, server-confirmed subscription for the current WordPress connection. */
final class PremiumEntitlement {
    private const OPTION = 'nabz_premium_entitlement';
    private const STATUSES = [ 'active', 'not_purchased', 'expired', 'pending', 'suspended', 'revoked' ];

    public static function record( string $scope, $entitlement ): void {
        if ( $scope === '' || ! hash_equals( $scope, Client::premium_scope() ) ) {
            return;
        }
        if ( ! is_array( $entitlement ) || ! in_array( $entitlement['status'] ?? '', self::STATUSES, true )
            || (int) ( $entitlement['site_id'] ?? 0 ) <= 0 ) {
            delete_option( self::OPTION );
            return;
        }
        $ttl = max( 0, min( 900, (int) ( $entitlement['cache_ttl_seconds'] ?? 0 ) ) );
        update_option( self::OPTION, [
            'scope' => $scope,
            'site_id' => (int) $entitlement['site_id'],
            'status' => $entitlement['status'],
            'expires_at' => max( 0, (int) ( $entitlement['expires_at'] ?? 0 ) ),
            'checked_until' => time() + $ttl,
        ], false );
    }

    public static function state(): array {
        $scope = Client::premium_scope();
        $state = get_option( self::OPTION, [] );
        if ( $scope === '' || ! is_array( $state ) || ! hash_equals( $scope, (string) ( $state['scope'] ?? '' ) ) ) {
            return [];
        }
        return $state;
    }

    public static function active(): bool {
        $state = self::state();
        $now = time();
        return ( $state['status'] ?? '' ) === 'active'
            && ( $state['expires_at'] ?? 0 ) > $now
            && ( $state['checked_until'] ?? 0 ) > $now;
    }

    public static function label(): string {
        $state = self::state();
        if ( ! Options::account_connected() ) {
            return 'اتصال به حساب نبض لازم است';
        }
        if ( ( $state['status'] ?? '' ) === 'active' ) {
            if ( $state['expires_at'] <= time() ) {
                return 'منقضی شده';
            }
            return self::active() ? 'فعال' : 'در انتظار تأیید سرور';
        }
        return [
            'not_purchased' => 'اشتراک تهیه نشده',
            'expired' => 'منقضی شده',
            'pending' => 'در انتظار تأیید',
            'suspended' => 'تعلیق شده',
            'revoked' => 'لغو شده',
        ][ $state['status'] ?? '' ] ?? 'در انتظار تأیید سرور';
    }
}
