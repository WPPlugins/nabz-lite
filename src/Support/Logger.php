<?php
namespace Nabz\Support;

defined( 'ABSPATH' ) || exit;

// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- Logger table is fixed from $wpdb->prefix and numeric limits are prepared.

class Logger {
    public static function table(): string {
        global $wpdb;
        return $wpdb->prefix . 'nabz_logs';
    }

    public static function record( string $level, string $event, string $message, array $context = [] ): void {
        global $wpdb;
        $context = LogFormatter::sanitize_context( $context );
        $message = LogFormatter::message( $event, $message, $context );
        $wpdb->insert(
            self::table(),
            [
                'level'      => substr( $level, 0, 16 ),
                'event'      => substr( $event, 0, 64 ),
                'message'    => $message,
                'context'    => wp_json_encode( $context ),
                'created_at' => current_time( 'mysql', true ),
            ],
            [ '%s', '%s', '%s', '%s', '%s' ]
        );
    }

    public static function info( string $event, string $msg, array $ctx = [] ): void { self::record( 'info', $event, $msg, $ctx ); }
    public static function warn( string $event, string $msg, array $ctx = [] ): void { self::record( 'warn', $event, $msg, $ctx ); }
    public static function error( string $event, string $msg, array $ctx = [] ): void { self::record( 'error', $event, $msg, $ctx ); }

    public static function clear(): int {
        global $wpdb;
        $result = $wpdb->query( "TRUNCATE TABLE " . self::table() );
        return $result !== false ? 1 : 0;
    }

    public static function recent( int $limit = 100, string $event = '' ): array {
        global $wpdb;
        $limit = max( 1, min( 500, $limit ) );
        $table = self::table();
        $query = $event === ''
            ? $wpdb->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d", $limit )
            : $wpdb->prepare( "SELECT * FROM {$table} WHERE event=%s ORDER BY id DESC LIMIT %d", $event, $limit );
        $rows = $wpdb->get_results( $query, ARRAY_A );
        return is_array( $rows ) ? $rows : [];
    }
}
