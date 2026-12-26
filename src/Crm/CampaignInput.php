<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

use Nabz\Events\Helpers;

/**
 * Sanitizes the merchant-provided parts of a targeted campaign.
 *
 * Keeping this outside the admin page makes the exact same normalization run
 * for pasted numbers, CSV uploads and the queueing service.
 */
final class CampaignInput {
    public const SEGMENT_PRICE_TOMAN = 500;
    public const MAX_RECIPIENTS = 5000;
    public const MAX_CSV_BYTES = 2097152;
    public const MAX_VARIABLES = 12;
    public const MAX_VARIABLE_LENGTH = 32;

    private const TOKEN_PATTERN = '/\{\{\s*([A-Za-z][A-Za-z0-9_]*)\s*\}\}|\{\s*([A-Za-z][A-Za-z0-9_]*)\s*\}/';
    private const BUILT_IN_VARIABLES = [ 'customer_name', 'link', 'site_name' ];
    private const RESERVED_VARIABLES = [ 'campaign_key', 'user_id', 'mobile', 'message', 'campaign_message', 'tracked_url' ];

    /**
     * Parse one recipient row per line. When variables are provided, columns
     * after the phone map to them in message order (tab/comma/semicolon are
     * accepted delimiters).
     *
     * @return array{recipients:array<int,array{user_id:int,phone:string,name:string,variables:array<string,string>}>,accepted:int,invalid:int,duplicates:int,truncated:int,missing:int,variables:array<int,string>}
     */
    public static function parse_lines( string $input, array $variables = [] ): array {
        return self::collect_rows( self::parse_rows( self::strip_bom( $input ) ), $variables );
    }

    /**
     * Read a conventional CSV, TSV or semicolon-separated export. The first
     * column is the phone; a header can name the phone column explicitly.
     *
     * @return array{recipients:array<int,array{user_id:int,phone:string,name:string,variables:array<string,string>}>,accepted:int,invalid:int,duplicates:int,truncated:int,missing:int,variables:array<int,string>}
     */
    public static function parse_csv( string $contents, array $variables = [] ): array {
        return self::collect_rows( self::parse_rows( self::strip_bom( $contents ) ), $variables );
    }

    public static function parse_contacts( string $contents ): array {
        return self::collect_rows( self::parse_rows( self::strip_bom( $contents ) ), [], true );
    }

    /**
     * Return an absolute same-site URL, an empty string for no URL, or null for
     * an invalid destination. HTTP is accepted only when the shop itself is on
     * HTTP (notably local development sites).
     */
    public static function destination_url( string $raw_url, string $site_url = '' ): ?string {
        $raw_url = trim( $raw_url );
        if ( $raw_url === '' ) {
            return '';
        }

        $site_url = $site_url !== '' ? $site_url : home_url( '/' );
        $url      = esc_url_raw( $raw_url, [ 'http', 'https' ] );
        $site     = wp_parse_url( $site_url );
        $parsed   = wp_parse_url( $url );
        if ( $url === '' || ! is_array( $site ) || ! is_array( $parsed ) ) {
            return null;
        }

        $scheme      = strtolower( (string) ( $parsed['scheme'] ?? '' ) );
        $site_scheme = strtolower( (string) ( $site['scheme'] ?? '' ) );
        $host        = strtolower( rtrim( (string) ( $parsed['host'] ?? '' ), '.' ) );
        $site_host   = strtolower( rtrim( (string) ( $site['host'] ?? '' ), '.' ) );
        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || $host === '' || $host !== $site_host ) {
            return null;
        }
        if ( $scheme === 'http' && $site_scheme !== 'http' ) {
            return null;
        }
        if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
            return null;
        }

        if ( isset( $site['port'] ) ) {
            $port = self::effective_port( $scheme, isset( $parsed['port'] ) ? (int) $parsed['port'] : 0 );
            return $port === (int) $site['port'] ? $url : null;
        }
        if ( isset( $parsed['port'] ) && (int) $parsed['port'] !== self::effective_port( $scheme, 0 ) ) {
            return null;
        }
        return $url;
    }

    /**
     * Canonicalize the only supported link token. When a destination exists
     * without an explicit token, the central campaign Pattern appends it.
     *
     * @return array{ok:bool,message:string,error:string,variables:array<int,string>,custom_variables:array<int,string>}
     */
    public static function prepare_message( string $message, string $destination_url ): array {
        $message = preg_replace_callback( self::TOKEN_PATTERN, static function ( array $match ): string {
            return '{' . strtolower( (string) ( $match[1] !== '' ? $match[1] : $match[2] ) ) . '}';
        }, $message ) ?? $message;
        $message = trim( $message );
        if ( $message === '' ) {
            return [ 'ok' => false, 'message' => '', 'error' => 'متن کمپین را وارد کنید.', 'variables' => [], 'custom_variables' => [] ];
        }

        if ( preg_match( '~(?:https?://|www\.)\S+|(?<!@)\b(?:[a-z0-9-]+\.)+(?:ir|com|net|org|co|io|me|shop|online)(?:/\S*)?~iu', $message ) ) {
            return [ 'ok' => false, 'message' => '', 'error' => 'لینک خام را داخل متن ننویسید؛ لینک مقصد را در فیلد جداگانه وارد کنید.', 'variables' => [], 'custom_variables' => [] ];
        }
        // Preserve first-appearance order rather than regex capture-column order.
        $variables = self::message_variables( $message );
        if ( count( $variables ) > self::MAX_VARIABLES ) {
            return [ 'ok' => false, 'message' => '', 'error' => 'تعداد متغیرهای کمپین نباید بیشتر از ' . self::MAX_VARIABLES . ' مورد باشد.', 'variables' => [], 'custom_variables' => [] ];
        }
        foreach ( $variables as $variable ) {
            if ( strlen( $variable ) > self::MAX_VARIABLE_LENGTH ) {
                return [ 'ok' => false, 'message' => '', 'error' => 'نام هر متغیر باید حداکثر ' . self::MAX_VARIABLE_LENGTH . ' نویسه باشد.', 'variables' => [], 'custom_variables' => [] ];
            }
        }
        $reserved = array_values( array_intersect( $variables, self::RESERVED_VARIABLES ) );
        if ( $reserved ) {
            return [ 'ok' => false, 'message' => '', 'error' => 'این نام‌ها برای استفاده داخلی رزرو شده‌اند: ' . implode( '، ', $reserved ), 'variables' => [], 'custom_variables' => [] ];
        }
        $without_known_tokens = preg_replace( self::TOKEN_PATTERN, '', $message ) ?? $message;
        if ( strpos( $without_known_tokens, '{' ) !== false || strpos( $without_known_tokens, '}' ) !== false ) {
            return [ 'ok' => false, 'message' => '', 'error' => 'نام متغیرها باید انگلیسی و بدون فاصله باشد؛ نمونه: {name} یا {tracking_code}.', 'variables' => [], 'custom_variables' => [] ];
        }

        $link_count = substr_count( $message, '{link}' );
        if ( $link_count > 1 ) {
            return [ 'ok' => false, 'message' => '', 'error' => 'در هر کمپین فقط یک متغیر {link} مجاز است.', 'variables' => [], 'custom_variables' => [] ];
        }
        if ( $destination_url === '' && $link_count > 0 ) {
            return [ 'ok' => false, 'message' => '', 'error' => 'برای متغیر {link} باید لینک مقصد را وارد کنید.', 'variables' => [], 'custom_variables' => [] ];
        }
        $length = function_exists( 'mb_strlen' ) ? mb_strlen( $message, 'UTF-8' ) : strlen( $message );
        if ( $length > 500 ) {
            return [ 'ok' => false, 'message' => '', 'error' => 'متن کمپین با احتساب لینک نباید بیشتر از ۵۰۰ نویسه باشد.', 'variables' => [], 'custom_variables' => [] ];
        }

        $custom_variables = array_values( array_diff( $variables, self::BUILT_IN_VARIABLES ) );
        return [ 'ok' => true, 'message' => $message, 'error' => '', 'variables' => $variables, 'custom_variables' => $custom_variables ];
    }

    /**
     * @param string[] $candidates
     * @return array{recipients:array<int,array{user_id:int,phone:string,name:string,variables:array<string,string>}>,accepted:int,invalid:int,duplicates:int,truncated:int,missing:int,variables:array<int,string>}
     */
    private static function collect_candidates( array $candidates ): array {
        return self::collect_rows( array_map( static function ( $candidate ): array {
            return [ (string) $candidate ];
        }, $candidates ), [] );
    }

    /**
     * Parse tab/comma/semicolon/pipe rows. The first column is the phone; all
     * following columns map to custom variables in the order they appear in the
     * message. A CSV header may name the phone column and is skipped.
     *
     * @param array<int,array<int,string>> $rows
     * @param string[] $variables
     * @return array{recipients:array<int,array{user_id:int,phone:string,name:string,variables:array<string,string>}>,accepted:int,invalid:int,duplicates:int,truncated:int,missing:int,variables:array<int,string>}
     */
    private static function collect_rows( array $rows, array $variables, bool $optional_name = false ): array {
        $variables = self::normalize_variables( $variables );
        // customer_name may be supplied per row; site_name comes from the
        // store and link comes from the shared destination field.
        $custom    = array_values( array_diff( $variables, [ 'link', 'site_name' ] ) );
        $phones     = [];
        $invalid    = 0;
        $duplicates = 0;
        $truncated  = 0;
        $missing    = 0;
        $first_row  = true;
        $phone_col  = 0;
        $recipients = [];

        foreach ( $rows as $cells ) {
            $cells = array_map( 'strval', $cells );
            if ( count( array_filter( $cells, static fn ( string $cell ): bool => trim( $cell ) !== '' ) ) === 0 ) {
                continue;
            }
            if ( $first_row && self::looks_like_header( $cells, $custom ) ) {
                $phone_col = self::header_phone_column( $cells );
                $first_row = false;
                continue;
            }
            $first_row = false;
            $phone = Helpers::normalize_phone( (string) ( $cells[ $phone_col ] ?? '' ) );
            if ( $phone === '' ) {
                $invalid++;
                continue;
            }
            if ( isset( $phones[ $phone ] ) ) {
                $duplicates++;
                continue;
            }
            if ( count( $phones ) >= self::MAX_RECIPIENTS ) {
                $truncated++;
                continue;
            }
            $value_cells = [];
            foreach ( $cells as $index => $cell ) {
                if ( $index !== $phone_col ) {
                    $value_cells[] = trim( $cell );
                }
            }
            $values = [];
            foreach ( $custom as $index => $variable ) {
                if ( ! array_key_exists( $index, $value_cells ) ) {
                    $missing++;
                    continue 2;
                }
                $values[ $variable ] = (string) $value_cells[ $index ];
            }
            $phones[ $phone ] = true;
            $recipients[ $phone ] = [
                'user_id'   => 0,
                'phone'     => $phone,
                'name'      => (string) ( $values['customer_name'] ?? ( $optional_name ? sanitize_text_field( $value_cells[0] ?? '' ) : '' ) ),
                'variables' => $values,
            ];
        }

        $recipients = array_values( $recipients );

        return [
            'recipients' => $recipients,
            'accepted'   => count( $recipients ),
            'invalid'    => $invalid,
            'duplicates' => $duplicates,
            'truncated'  => $truncated,
            'missing'    => $missing,
            'variables'  => $variables,
        ];
    }

    /** @return array<int,array<int,string>> */
    private static function parse_rows( string $contents ): array {
        $delimiter = self::detect_delimiter( $contents );
        $stream    = fopen( 'php://temp', 'r+' );
        if ( $stream === false ) {
            return [ [ $contents ] ];
        }
        fwrite( $stream, $contents );
        rewind( $stream );
        $rows = [];
        while ( ( $cells = fgetcsv( $stream, 0, $delimiter, '"', '' ) ) !== false ) {
            $rows[] = array_map( 'strval', $cells );
        }
        fclose( $stream );
        return $rows;
    }

    /** @param string[] $variables */
    private static function message_variables( string $message ): array {
        preg_match_all( self::TOKEN_PATTERN, $message, $matches, PREG_SET_ORDER );
        $variables = [];
        foreach ( $matches as $match ) {
            $name = strtolower( (string) ( $match[1] !== '' ? $match[1] : $match[2] ) );
            if ( ! in_array( $name, $variables, true ) ) {
                $variables[] = $name;
            }
        }
        return $variables;
    }

    /** @param array<int,mixed> $variables @return string[] */
    private static function normalize_variables( array $variables ): array {
        $out = [];
        foreach ( $variables as $variable ) {
            $variable = strtolower( trim( (string) $variable ) );
            if ( $variable === '' || strlen( $variable ) > self::MAX_VARIABLE_LENGTH || preg_match( '/^[a-z][a-z0-9_]*$/', $variable ) !== 1 ) {
                continue;
            }
            if ( ! in_array( $variable, $out, true ) ) {
                $out[] = $variable;
            }
        }
        return array_slice( $out, 0, self::MAX_VARIABLES );
    }

    private static function detect_delimiter( string $contents ): string {
        $scores = [ ',' => 0, ';' => 0, "\t" => 0 ];
        foreach ( array_keys( $scores ) as $delimiter ) {
            $stream = fopen( 'php://temp', 'r+' );
            if ( $stream === false ) {
                continue;
            }
            fwrite( $stream, $contents );
            rewind( $stream );
            for ( $row = 0; $row < 5 && ( $cells = fgetcsv( $stream, 0, $delimiter, '"', '' ) ) !== false; $row++ ) {
                $scores[ $delimiter ] += max( 0, count( $cells ) - 1 );
            }
            fclose( $stream );
        }
        arsort( $scores );
        $delimiter = (string) array_key_first( $scores );
        return (int) reset( $scores ) > 0 ? $delimiter : ',';
    }

    /** @param string[] $cells @param string[] $variables */
    private static function looks_like_header( array $cells, array $variables = [] ): bool {
        $header = strtolower( implode( ' ', array_map( 'strval', $cells ) ) );
        if ( preg_match( '/phone|mobile|cell|tel|شماره|موبایل|تلفن/u', $header ) === 1 ) {
            return true;
        }
        foreach ( $variables as $variable ) {
            if ( in_array( strtolower( $variable ), array_map( 'strtolower', $cells ), true ) ) {
                return true;
            }
        }
        return false;
    }

    /** @param string[] $cells */
    private static function header_phone_column( array $cells ): int {
        foreach ( $cells as $index => $cell ) {
            if ( preg_match( '/phone|mobile|cell|tel|شماره|موبایل|تلفن/u', strtolower( trim( $cell ) ) ) === 1 ) {
                return (int) $index;
            }
        }
        return 0;
    }

    private static function strip_bom( string $value ): string {
        return preg_replace( '/^\xEF\xBB\xBF/', '', $value ) ?? $value;
    }

    private static function effective_port( string $scheme, int $port ): int {
        if ( $port > 0 ) {
            return $port;
        }
        return $scheme === 'https' ? 443 : 80;
    }
}
