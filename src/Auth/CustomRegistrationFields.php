<?php
namespace Nabz\Auth;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;

/**
 * Small, user-meta based registration fields.
 *
 * The same meta key can be used by Digits (or any other registration plugin),
 * so Nabz never needs to own or replace the shop's registration form. Fields
 * are deliberately select-only: consistent values make campaign targeting
 * predictable and keep the settings UI compact.
 */
final class CustomRegistrationFields {
    private const MAX_FIELDS     = 10;
    private const MAX_OPTIONS    = 30;
    private const MAX_KEY_LENGTH = 64;

    /**
     * Discover the distinct scalar values already stored for a user-meta key.
     *
     * This powers the admin-side importer. Values are normalized with the same
     * rules as field options so everything shown here can safely be persisted
     * by sanitize_definitions(). Serialized plugin data is deliberately ignored:
     * it cannot be represented as one select option without changing meaning.
     *
     * @return array<int,array{value:string,count:int}>
     */
    public static function discover_meta_values( string $key ): array {
        global $wpdb;

        $key = self::sanitize_meta_key( $key );
        if ( $key === '' ) {
            return [];
        }

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_value, COUNT(DISTINCT user_id) AS user_count
                 FROM {$wpdb->usermeta}
                 WHERE meta_key = %s AND meta_value <> ''
                 GROUP BY meta_value
                 ORDER BY user_count DESC, meta_value ASC",
                $key
            ),
            ARRAY_A
        );

        $values = [];
        foreach ( (array) $rows as $row ) {
            $raw = trim( (string) ( $row['meta_value'] ?? '' ) );
            if ( $raw === '' || is_serialized( $raw ) ) {
                continue;
            }

            $value = self::limit( trim( sanitize_text_field( $raw ) ), 100 );
            if ( $value === '' ) {
                continue;
            }

            if ( ! isset( $values[ $value ] ) ) {
                $values[ $value ] = [ 'value' => $value, 'count' => 0 ];
            }
            $values[ $value ]['count'] += max( 0, (int) ( $row['user_count'] ?? 0 ) );
        }

        $values = array_values( $values );
        usort( $values, static function ( array $a, array $b ): int {
            $by_count = $b['count'] <=> $a['count'];
            return $by_count !== 0 ? $by_count : strnatcasecmp( $a['value'], $b['value'] );
        } );

        return $values;
    }

    /** Whether a meta key can safely become a Nabz registration field. */
    public static function is_allowed_meta_key( string $key ): bool {
        return self::sanitize_meta_key( $key ) !== '';
    }

    /** Preserve a Digits/WordPress meta key exactly while enforcing a safe shape. */
    public static function sanitize_meta_key( string $key ): string {
        $key = trim( $key );
        if ( sanitize_text_field( $key ) !== $key ) {
            return '';
        }
        return self::key_is_allowed( $key ) ? $key : '';
    }

    /** @return array<int,array{key:string,label:string,options:string[],required:bool}> */
    public static function definitions(): array {
        return self::sanitize_definitions( (array) Options::get( 'sms_login_custom_fields', [] ) );
    }

    /**
     * Sanitize admin rows. Empty/incomplete rows are ignored.
     *
     * @param array<int,mixed> $rows
     * Legacy definitions have no `required` key and remain optional.
     *
     * @return array<int,array{key:string,label:string,options:string[],required:bool}>
     */
    public static function sanitize_definitions( array $rows ): array {
        $out  = [];
        $seen = [];

        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) || count( $out ) >= self::MAX_FIELDS ) {
                continue;
            }

            $key   = self::sanitize_meta_key( (string) ( $row['key'] ?? '' ) );
            $label = trim( sanitize_text_field( (string) ( $row['label'] ?? '' ) ) );
            if ( $key === '' || $label === '' || isset( $seen[ $key ] ) ) {
                continue;
            }

            $raw_options = $row['options'] ?? [];
            if ( is_string( $raw_options ) ) {
                $raw_options = preg_split( '/[\r\n،,]+/u', $raw_options );
            }

            $options = [];
            foreach ( (array) $raw_options as $option ) {
                $option = trim( sanitize_text_field( (string) $option ) );
                if ( $option === '' || in_array( $option, $options, true ) ) {
                    continue;
                }
                $options[] = self::limit( $option, 100 );
                if ( count( $options ) >= self::MAX_OPTIONS ) {
                    break;
                }
            }
            if ( empty( $options ) ) {
                continue;
            }

            $seen[ $key ] = true;
            $out[] = [
                'key'     => $key,
                'label'   => self::limit( $label, 60 ),
                'options' => $options,
                'required' => ! empty( $row['required'] ),
            ];
        }

        return $out;
    }

    /** @return string[] Form identifiers exposed to login.js. */
    public static function registration_field_ids(): array {
        return array_map( static fn ( array $field ): string => self::form_id( $field['key'] ), self::definitions() );
    }

    /** @return array<string,array{key:string,label:string,options:string[],required:bool}> keyed by form id. */
    public static function form_fields(): array {
        $out = [];
        foreach ( self::definitions() as $field ) {
            $out[ self::form_id( $field['key'] ) ] = $field;
        }
        return $out;
    }

    /**
     * Validate values posted by the Nabz registration form.
     *
     * @return array<string,string>|\WP_Error meta_key => value
     */
    public static function validate_request( array $request ) {
        $clean = [];
        foreach ( self::definitions() as $field ) {
            $id    = self::form_id( $field['key'] );
            $value = isset( $request[ 'reg_' . $id ] )
                ? trim( sanitize_text_field( (string) wp_unslash( $request[ 'reg_' . $id ] ) ) )
                : '';
            if ( $value === '' ) {
                if ( ! empty( $field['required'] ) ) {
                    return new \WP_Error(
                        'required_custom_field',
                        'انتخاب «' . $field['label'] . '» الزامی است.',
                        [ 'field' => 'reg_' . $id ]
                    );
                }
                continue;
            }
            if ( ! in_array( $value, $field['options'], true ) ) {
                return new \WP_Error(
                    'invalid_custom_field',
                    'مقدار انتخاب‌شده برای «' . $field['label'] . '» معتبر نیست.',
                    [ 'field' => 'reg_' . $id ]
                );
            }
            $clean[ $field['key'] ] = $value;
        }
        return $clean;
    }

    /** Persist validated values to the shared WordPress user-meta store. */
    public static function save_user( int $user_id, array $values, bool $only_missing = false ): void {
        if ( $user_id <= 0 ) {
            return;
        }
        $allowed = [];
        foreach ( self::definitions() as $field ) {
            $allowed[ $field['key'] ] = $field['options'];
        }
        foreach ( $values as $key => $value ) {
            $key   = self::sanitize_meta_key( (string) $key );
            $value = trim( sanitize_text_field( (string) $value ) );
            if ( ! isset( $allowed[ $key ] ) || ! in_array( $value, $allowed[ $key ], true ) ) {
                continue;
            }
            if ( $only_missing && trim( (string) get_user_meta( $user_id, $key, true ) ) !== '' ) {
                continue;
            }
            update_user_meta( $user_id, $key, $value );
        }
    }

    /**
     * Allowlisted custom filters from an admin request.
     *
     * @return array<string,string>
     */
    public static function sanitize_filters( array $raw ): array {
        $allowed = [];
        foreach ( self::definitions() as $field ) {
            $allowed[ $field['key'] ] = $field['options'];
        }

        $out = [];
        foreach ( $raw as $key => $value ) {
            $key   = self::sanitize_meta_key( (string) $key );
            $value = trim( sanitize_text_field( (string) wp_unslash( $value ) ) );
            if ( isset( $allowed[ $key ] ) && in_array( $value, $allowed[ $key ], true ) ) {
                $out[ $key ] = $value;
            }
        }
        return $out;
    }

    /** @return int[] Users matching every selected custom-field value. */
    public static function matching_user_ids( array $filters ): array {
        $filters = self::sanitize_filters( $filters );
        if ( empty( $filters ) ) {
            return [];
        }
        $meta_query = [ 'relation' => 'AND' ];
        foreach ( $filters as $key => $value ) {
            $meta_query[] = [ 'key' => $key, 'value' => $value, 'compare' => '=' ];
        }
        $query = new \WP_User_Query( [
            'fields'     => 'ID',
            'number'     => 5000,
            'meta_query' => $meta_query,
        ] );
        return array_values( array_unique( array_map( 'intval', $query->get_results() ) ) );
    }

    /**
     * Configured choices with live user counts, for campaign and product UIs.
     *
     * @return array<int,array{key:string,label:string,options:array<int,array{value:string,count:int}>}>
     */
    public static function catalog_with_counts(): array {
        global $wpdb;
        $definitions = self::definitions();
        if ( empty( $definitions ) ) {
            return [];
        }

        $allowed = [];
        foreach ( $definitions as $field ) {
            $allowed[ $field['key'] ] = array_fill_keys( $field['options'], true );
        }
        $keys         = array_keys( $allowed );
        $placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
        $rows         = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ({$placeholders})",
                $keys
            ),
            ARRAY_A
        );

        // Count actual reachable customer numbers, not staff accounts or users
        // without a valid mobile. The phone key also deduplicates shared numbers.
        $phones = [];
        $seen   = [];
        foreach ( (array) $rows as $row ) {
            $key   = (string) $row['meta_key'];
            $value = (string) $row['meta_value'];
            if ( empty( $allowed[ $key ][ $value ] ) ) {
                continue;
            }
            $user_id = (int) $row['user_id'];
            if ( ! array_key_exists( $user_id, $phones ) ) {
                $phones[ $user_id ] = \Nabz\Events\Helpers::is_customer_user( $user_id )
                    ? \Nabz\Events\Helpers::user_phone( $user_id )
                    : '';
            }
            $phone = $phones[ $user_id ];
            if ( $phone !== '' ) {
                $seen[ $key ][ $value ][ $phone ] = true;
            }
        }

        $out = [];
        foreach ( $definitions as $field ) {
            $options = [];
            foreach ( $field['options'] as $value ) {
                $options[] = [
                    'value' => $value,
                    'count' => count( $seen[ $field['key'] ][ $value ] ?? [] ),
                ];
            }
            $out[] = [ 'key' => $field['key'], 'label' => $field['label'], 'options' => $options ];
        }
        return $out;
    }

    /** @return array<string,string> value "key=value" => human label. */
    public static function product_audience_options(): array {
        $out = [];
        foreach ( self::definitions() as $field ) {
            foreach ( $field['options'] as $option ) {
                $out[ $field['key'] . '=' . rawurlencode( $option ) ] = $field['label'] . ': ' . $option;
            }
        }
        return $out;
    }

    /** Parse the compact product setting into an allowlisted campaign filter. */
    public static function parse_product_audience( string $stored ): array {
        $parts = explode( '=', $stored, 2 );
        if ( count( $parts ) !== 2 ) {
            return [];
        }
        return self::sanitize_filters( [ $parts[0] => rawurldecode( $parts[1] ) ] );
    }

    private static function form_id( string $meta_key ): string {
        if ( preg_match( '/^[a-z0-9][a-z0-9_]{0,63}$/D', $meta_key ) ) {
            return 'custom_' . $meta_key;
        }
        return 'custom_' . substr( hash( 'sha256', $meta_key ), 0, 16 );
    }

    private static function key_is_allowed( string $key ): bool {
        if (
            $key === ''
            || self::text_length( $key ) > self::MAX_KEY_LENGTH
            || ! preg_match( '/^[\p{L}\p{N}_][\p{L}\p{M}\p{N}_. \x{200C}\x{200D}-]*$/uD', $key )
        ) {
            return false;
        }
        $comparable_key = strtolower( $key );
        foreach ( [ 'wp_', 'user_', 'billing_', 'shipping_', 'woocommerce_', 'session_' ] as $reserved_prefix ) {
            if ( strpos( $comparable_key, $reserved_prefix ) === 0 ) {
                return false;
            }
        }
        return ! in_array( $comparable_key, [
            'billing_phone', 'phone', 'mobile', 'digits_phone', 'digits_phone_no',
            'digt_phone', 'first_name', 'last_name', 'email', 'nickname',
            'description', 'rich_editing', 'syntax_highlighting', 'locale',
            'admin_color', 'show_admin_bar_front', 'dismissed_wp_pointers',
            'application_passwords', 'community_events_location',
        ], true );
    }

    private static function limit( string $value, int $length ): string {
        return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length, 'UTF-8' ) : substr( $value, 0, $length );
    }

    private static function text_length( string $value ): int {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
    }
}
