<?php
namespace Nabz\Sms;

defined( 'ABSPATH' ) || exit;

/** Local catalogue used only for customer-owned SMS panels. Nabz copy stays server-owned. */
final class LocalTemplates {
    public static function all(): array {
        static $catalogue;
        if ( $catalogue === null ) {
            $catalogue = json_decode( file_get_contents( __DIR__ . '/templates.json' ), true ) ?: [];
        }
        return $catalogue;
    }

    public static function render( string $type, array $parameters, bool $prepared = false ): string {
        if ( $type === 'campaign' ) {
            if ( ! $prepared ) { $parameters = self::prepare_parameters( $type, $parameters ); }
            return (string) ( $parameters['site_name'] ?? '' ) . ":\n" . $parameters['campaign_message'];
        }
        $spec = self::all()[ $type ] ?? null;
        if ( ! $spec ) { throw new \InvalidArgumentException( 'نوع پیام در پنل انتخاب‌شده تعریف نشده است.' ); }
        return preg_replace_callback( '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', static function ( array $match ) use ( $parameters ): string {
            if ( ! array_key_exists( $match[1], $parameters ) || ! is_scalar( $parameters[ $match[1] ] ) ) {
                throw new \InvalidArgumentException( 'متغیر پیام ناقص است: ' . $match[1] );
            }
            return (string) $parameters[ $match[1] ];
        }, $spec['text'] );
    }

    /** Personalize campaign values before either text rendering or provider pattern mapping. */
    public static function prepare_parameters( string $type, array $parameters ): array {
        if ( $type === 'campaign' ) {
            $copy = (string) ( $parameters['campaign_message'] ?? '' );
            if ( trim( $copy ) === '' ) { throw new \InvalidArgumentException( 'متن کمپین خالی است.' ); }
            $copy = preg_replace_callback( '/\{([a-z][a-z0-9_]{0,31})\}/', static function ( array $match ) use ( $parameters ): string {
                if ( ! isset( $parameters[ $match[1] ] ) || ! is_scalar( $parameters[ $match[1] ] ) ) {
                    throw new \InvalidArgumentException( 'متغیر کمپین ناقص است: ' . $match[1] );
                }
                return (string) $parameters[ $match[1] ];
            }, $copy );
            $parameters['campaign_message'] = $copy;
            $parameters['message'] = $copy;
        }
        return $parameters;
    }

    public static function previews(): array {
        $previews = [];
        foreach ( self::all() as $type => $spec ) {
            $previews[ $type ] = [ 'text' => $spec['text'], 'message' => $spec['text'], 'variables' => $spec['parameters'], 'approval_status' => 'own_panel' ];
        }
        return [ 'ok' => true, 'status' => 200, 'body' => [ 'previews' => $previews ], 'error' => '' ];
    }
}
