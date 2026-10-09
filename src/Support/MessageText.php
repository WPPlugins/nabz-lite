<?php
namespace Nabz\Support;

defined( 'ABSPATH' ) || exit;

/** Distinguish a stored send body from a server-rendered preview. */
final class MessageText {
    public static function resolve( array $payload, array $server_entry = [] ): array {
        foreach ( [ $server_entry['message'] ?? '', $payload['delivery']['message'] ?? '', $payload['message'] ?? '' ] as $message ) {
            if ( is_string( $message ) && trim( $message ) !== '' ) {
                return [ 'message' => $message, 'source' => 'delivery' ];
            }
        }
        $preview = $payload['message_preview']['message'] ?? '';
        return is_string( $preview ) && trim( $preview ) !== ''
            ? [ 'message' => $preview, 'source' => 'preview' ]
            : [ 'message' => '', 'source' => 'unavailable' ];
    }
}
