<?php
namespace Nabz\Auth;

defined( 'ABSPATH' ) || exit;

/**
 * Optional profile fields shared by the login and checkout authentication flows.
 * The mobile number is the only required identity value and is handled by each flow.
 */
final class ProfileFields {
    public static function optional(): array {
        return [ 'first_name', 'last_name', 'email' ];
    }

    /** No profile field is required; mobile is validated by the auth flow. */
    public static function required(): array {
        return [];
    }

    public static function missing( \WP_User $user ): array {
        $missing = [];
        if ( trim( (string) get_user_meta( $user->ID, 'first_name', true ) ) === '' ) {
            $missing[] = 'first_name';
        }
        if ( trim( (string) get_user_meta( $user->ID, 'last_name', true ) ) === '' ) {
            $missing[] = 'last_name';
        }
        if ( self::email_is_missing( $user ) ) {
            $missing[] = 'email';
        }
        return $missing;
    }

    /**
     * Sanitize optional values. Empty values are ignored, while a supplied email
     * must still be valid and unique.
     *
     * @return array|\WP_Error
     */
    public static function validate( array $values, array $fields, int $user_id = 0 ) {
        $clean = [];
        foreach ( $fields as $field ) {
            if ( ! in_array( $field, self::optional(), true ) ) {
                continue;
            }

            $raw = isset( $values[ $field ] ) ? (string) $values[ $field ] : '';
            if ( trim( $raw ) === '' ) {
                continue;
            }
            if ( $field === 'email' ) {
                $value = sanitize_email( $raw );
                if ( $value === '' || ! is_email( trim( $raw ) ) ) {
                    return new \WP_Error(
                        'invalid_email',
                        'ایمیل وارد شده معتبر نیست.',
                        [ 'field' => 'email' ]
                    );
                }
                $owner = email_exists( $value );
                if ( $owner && (int) $owner !== $user_id ) {
                    return new \WP_Error(
                        'email_exists',
                        'این ایمیل قبلاً برای حساب دیگری ثبت شده است.',
                        [ 'field' => 'email' ]
                    );
                }
            } else {
                $value = trim( sanitize_text_field( $raw ) );
                if ( $value === '' ) {
                    continue;
                }
            }
            $clean[ $field ] = $value;
        }
        return $clean;
    }

    /**
     * Fill only fields that are still missing; existing profile data is never overwritten.
     *
     * @return \WP_User|\WP_Error
     */
    public static function update_missing( \WP_User $user, array $values ) {
        $missing = self::missing( $user );
        if ( empty( $missing ) ) {
            return $user;
        }

        $clean = self::validate( $values, $missing, $user->ID );
        if ( is_wp_error( $clean ) ) {
            return $clean;
        }

        $update = [ 'ID' => $user->ID ];
        foreach ( $missing as $field ) {
            if ( isset( $clean[ $field ] ) ) {
                $update[ $field === 'email' ? 'user_email' : $field ] = $clean[ $field ];
            }
        }

        $first = $clean['first_name'] ?? (string) get_user_meta( $user->ID, 'first_name', true );
        $last  = $clean['last_name'] ?? (string) get_user_meta( $user->ID, 'last_name', true );
        $display_name = trim( $first . ' ' . $last );
        if (
            $display_name !== ''
            && ( trim( (string) $user->display_name ) === '' || $user->display_name === $user->user_login )
        ) {
            $update['display_name'] = $display_name;
        }

        $result = wp_update_user( $update );
        if ( is_wp_error( $result ) ) {
            return $result;
        }

        if ( isset( $clean['first_name'] ) ) {
            update_user_meta( $user->ID, 'billing_first_name', $clean['first_name'] );
        }
        if ( isset( $clean['last_name'] ) ) {
            update_user_meta( $user->ID, 'billing_last_name', $clean['last_name'] );
        }
        if ( isset( $clean['email'] ) ) {
            update_user_meta( $user->ID, 'billing_email', $clean['email'] );
            delete_user_meta( $user->ID, '_nabz_email_placeholder' );
        }

        $updated_user = get_user_by( 'id', $user->ID );
        if ( ! $updated_user instanceof \WP_User ) {
            return new \WP_Error( 'profile_reload_failed', 'بارگذاری اطلاعات ذخیره‌شده حساب ناموفق بود.' );
        }

        return $updated_user;
    }

    public static function mark_placeholder_email( int $user_id ): void {
        update_user_meta( $user_id, '_nabz_email_placeholder', '1' );
    }

    public static function email_is_missing( \WP_User $user ): bool {
        $email = sanitize_email( (string) $user->user_email );
        if ( $email === '' || ! is_email( $email ) ) {
            return true;
        }
        if ( (bool) get_user_meta( $user->ID, '_nabz_email_placeholder', true ) ) {
            return true;
        }

        // Recognize legacy phone-derived placeholders without rejecting real
        // store-domain addresses whose local part happens to match the username.
        $parts = explode( '@', strtolower( $email ), 2 );
        $host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
        if ( count( $parts ) !== 2 || ! in_array( $parts[1], array_filter( [ $host, 'example.test' ] ), true ) ) {
            return false;
        }

        $phone  = (string) get_user_meta( $user->ID, 'billing_phone', true );
        $digits = preg_replace( '/[^0-9]/', '', $phone );
        $locals = array_filter( [
            $digits,
            $digits !== '' ? 'u_' . $digits : '',
        ] );
        return in_array( $parts[0], $locals, true );
    }
}
