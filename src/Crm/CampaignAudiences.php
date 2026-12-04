<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

use Nabz\Events\Helpers;

final class CampaignAudiences {
    public const SOURCES = [
        'all' => 'همه منابع',
        'woo' => 'خریداران ووکامرس',
        'manual' => 'ورود دستی',
        'csv' => 'فایل CSV',
        'form' => 'فرم عضویت',
    ];

    public static function contacts_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_campaign_contacts';
    }

    public static function groups_table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_campaign_audiences';
    }

    public static function install(): void {
        global $wpdb;
        $contacts = self::contacts_table();
        $groups = self::groups_table();
        $charset = $wpdb->get_charset_collate();
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( "CREATE TABLE {$contacts} (
            phone VARCHAR(11) NOT NULL,
            name VARCHAR(190) NOT NULL DEFAULT '',
            source VARCHAR(12) NOT NULL,
            label VARCHAR(80) NOT NULL DEFAULT '',
            permission VARCHAR(12) NOT NULL DEFAULT 'pending',
            permission_at DATETIME NOT NULL,
            last_queued BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (phone),
            KEY permission (permission),
            KEY source_label (source,label)
        ) ENGINE=InnoDB {$charset};" );
        dbDelta( "CREATE TABLE {$groups} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(80) NOT NULL,
            source VARCHAR(12) NOT NULL DEFAULT 'all',
            label VARCHAR(80) NOT NULL DEFAULT '',
            frequency VARCHAR(12) NOT NULL DEFAULT 'any',
            min_days INT UNSIGNED NOT NULL DEFAULT 0,
            max_days INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY  (id)
        ) ENGINE=InnoDB {$charset};" );
    }

    /** A repeat import cannot change the original source or reactivate a blocked phone. */
    public static function import( array $rows, string $source, string $label, string $permission ): bool {
        global $wpdb;
        $table = self::contacts_table();
        if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
            return false;
        }
        foreach ( array_chunk( $rows, 200 ) as $batch ) {
            $args = [];
            foreach ( $batch as $row ) {
                array_push( $args, $row['phone'], mb_substr( $row['name'], 0, 190 ), $source, $label, $permission );
            }
            $values = implode( ',', array_fill( 0, count( $batch ), '(%s,%s,%s,%s,%s,UTC_TIMESTAMP())' ) );
            $sql = "INSERT INTO {$table} (phone,name,source,label,permission,permission_at) VALUES {$values}
                    ON DUPLICATE KEY UPDATE
                    name=IF(permission='blocked' OR VALUES(name)='' OR (VALUES(source)='form' AND name<>''),name,VALUES(name)),
                    label=IF(permission='blocked' OR VALUES(label)='' OR (VALUES(source)='form' AND label<>''),label,VALUES(label)),
                    permission_at=IF(permission='pending' AND VALUES(permission)='allowed',UTC_TIMESTAMP(),permission_at),
                    permission=IF(permission='blocked',permission,IF(VALUES(permission)='allowed',VALUES(permission),permission))";
            if ( false === $wpdb->query( $wpdb->prepare( $sql, $args ) ) ) {
                $wpdb->query( 'ROLLBACK' );
                return false;
            }
        }
        return false !== $wpdb->query( 'COMMIT' );
    }

    public static function change_permission( string $phone, string $permission ): bool {
        global $wpdb;
        return false !== $wpdb->update(
            self::contacts_table(),
            [ 'permission' => $permission, 'permission_at' => gmdate( 'Y-m-d H:i:s' ) ],
            [ 'phone' => $phone ],
            [ '%s', '%s' ],
            [ '%s' ]
        );
    }

    /** @return array<string,array{permission:string,last_queued:int}> */
    public static function contact_rules( array $phones ): array {
        global $wpdb;
        $table = self::contacts_table();
        $result = [];
        foreach ( array_chunk( array_values( array_unique( array_filter( $phones ) ) ), 500 ) as $part ) {
            $marks = implode( ',', array_fill( 0, count( $part ), '%s' ) );
            foreach ( (array) $wpdb->get_results( $wpdb->prepare(
                "SELECT phone,permission,last_queued FROM {$table} WHERE phone IN ({$marks})", $part
            ), ARRAY_A ) as $row ) {
                $result[ $row['phone'] ] = $row;
            }
        }
        return $result;
    }

    public static function mark_queued( string $phone, int $timestamp ): void {
        global $wpdb;
        $table = self::contacts_table();
        $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET last_queued=GREATEST(last_queued,%d) WHERE phone=%s", $timestamp, $phone
        ) );
    }

    public static function recent_contacts(): array {
        global $wpdb;
        $table = self::contacts_table();
        return (array) $wpdb->get_results(
            "SELECT phone,name,source,label,permission FROM {$table} ORDER BY permission_at DESC,phone LIMIT 30", ARRAY_A
        );
    }

    public static function groups(): array {
        global $wpdb;
        $table = self::groups_table();
        return (array) $wpdb->get_results( "SELECT * FROM {$table} ORDER BY name,id", ARRAY_A );
    }

    public static function group( int $id ): ?array {
        global $wpdb;
        $table = self::groups_table();
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id=%d", $id ), ARRAY_A );
    }

    /** Uses the current order snapshot and the current permission at preview and queue time. */
    public static function recipients( array $group ): array {
        global $wpdb;
        $contacts = self::contacts_table();
        $rfm = Schema::rfm_table();
        $where = [];
        $params = [];
        $source = $group['source'];
        if ( $source === 'woo' ) {
            $where[] = 'r.id IS NOT NULL';
        } elseif ( $source !== 'all' ) {
            $where[] = 'c.source=%s';
            $params[] = $source;
        }
        if ( $group['label'] !== '' ) {
            $where[] = 'c.label=%s';
            $params[] = $group['label'];
        }
        if ( $group['frequency'] === 'first' ) {
            $where[] = 'r.frequency=1';
        } elseif ( $group['frequency'] === 'repeat' ) {
            $where[] = 'r.frequency>=2';
        } elseif ( $group['frequency'] === 'lead' ) {
            $where[] = 'r.id IS NULL';
        }
        if ( $group['min_days'] > 0 ) {
            $where[] = 'r.last_order_at <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)';
            $params[] = (int) $group['min_days'];
        }
        if ( $group['max_days'] > 0 ) {
            $where[] = 'r.last_order_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL %d DAY)';
            $params[] = (int) $group['max_days'];
        }
        $rules = $where ? ' AND ' . implode( ' AND ', $where ) : '';
        $sql = "SELECT p.phone,MAX(COALESCE(r.customer_id,0)) AS user_id,
                       COALESCE(MAX(NULLIF(c.name,'')),MAX(r.display_name),'') AS name
                  FROM (SELECT phone FROM {$contacts} WHERE permission='allowed'
                        UNION SELECT phone FROM {$rfm} WHERE phone<>'') p
                  LEFT JOIN {$rfm} r ON r.phone=p.phone
                  LEFT JOIN {$contacts} c ON c.phone=p.phone
                 WHERE (c.permission='allowed' OR (c.phone IS NULL AND r.id IS NOT NULL))
                       {$rules}
              GROUP BY p.phone ORDER BY p.phone LIMIT " . ( CampaignInput::MAX_RECIPIENTS + 1 );
        $rows = (array) $wpdb->get_results( $params ? $wpdb->prepare( $sql, $params ) : $sql, ARRAY_A );
        return array_values( array_filter( $rows, static function ( array $row ): bool {
            return Helpers::normalize_phone( $row['phone'] ) === $row['phone']
                && ( ! (int) $row['user_id'] || Helpers::is_customer_user( (int) $row['user_id'] ) );
        } ) );
    }
}
