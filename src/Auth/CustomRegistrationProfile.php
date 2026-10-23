<?php
namespace Nabz\Auth;

defined( 'ABSPATH' ) || exit;

/** Edit the same select values used by registration and campaign targeting. */
final class CustomRegistrationProfile {
    public function register(): void {
        add_action( 'show_user_profile', [ $this, 'render' ] );
        add_action( 'edit_user_profile', [ $this, 'render' ] );
        add_action( 'user_profile_update_errors', [ $this, 'validate' ], 10, 3 );
        add_action( 'personal_options_update', [ $this, 'save' ] );
        add_action( 'edit_user_profile_update', [ $this, 'save' ] );
    }

    private function can_edit( int $user_id ): bool {
        return current_user_can( 'manage_options' ) && current_user_can( 'edit_user', $user_id );
    }

    public function render( \WP_User $user ): void {
        $fields = CustomRegistrationFields::form_fields();
        if ( ! $this->can_edit( (int) $user->ID ) || ! $fields ) {
            return;
        }
        ?>
        <h2>نبض — اطلاعات ثبت‌نام مشتری</h2>
        <?php wp_nonce_field( 'nabz_registration_profile_' . $user->ID, 'nabz_registration_profile_nonce' ); ?>
        <table class="form-table" role="presentation">
            <?php foreach ( $fields as $id => $field ) :
                $stored = get_user_meta( (int) $user->ID, $field['key'], true );
                // Do not reinterpret structured values from another plugin.
                $value = is_scalar( $stored ) ? (string) $stored : '';
                $unknown = $value !== '' && ! in_array( $value, $field['options'], true );
                ?>
                <tr>
                    <th><label for="nabz_profile_<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ); ?></label></th>
                    <td>
                        <select id="nabz_profile_<?php echo esc_attr( $id ); ?>" name="nabz_registration_profile[<?php echo esc_attr( $id ); ?>]"<?php disabled( ! is_scalar( $stored ) ); ?>>
                            <option value="">انتخاب نشده</option>
                            <?php if ( $unknown ) : ?>
                                <option value="<?php echo esc_attr( $value ); ?>" selected>مقدار قبلی: <?php echo esc_html( $value ); ?></option>
                            <?php endif; ?>
                            <?php foreach ( $field['options'] as $option ) : ?>
                                <option value="<?php echo esc_attr( $option ); ?>" <?php selected( $value, $option ); ?>><?php echo esc_html( $option ); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description">همان اطلاعات فرم ثبت‌نام و گروه‌بندی مخاطبان پیامک<?php echo $field['required'] ? '؛ انتخاب برای ثبت‌نام جدید الزامی است.' : '.'; ?></p>
                        <?php if ( ! is_scalar( $stored ) ) : ?>
                            <p class="description">قالب دادهٔ قبلی انتخابی نیست؛ برای حفظ اطلاعات، ویرایش این مقدار غیرفعال است.</p>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php
    }

    /** @return array<string,string>|\WP_Error */
    private function posted_values( int $user_id ) {
        if ( ! $this->can_edit( $user_id )
            || ! isset( $_POST['nabz_registration_profile_nonce'] )
            || ! is_string( $_POST['nabz_registration_profile_nonce'] )
            || ! wp_verify_nonce( wp_unslash( $_POST['nabz_registration_profile_nonce'] ), 'nabz_registration_profile_' . $user_id )
            || ! isset( $_POST['nabz_registration_profile'] )
            || ! is_array( $_POST['nabz_registration_profile'] )
        ) {
            return [];
        }

        $values = [];
        foreach ( CustomRegistrationFields::form_fields() as $id => $field ) {
            if ( ! array_key_exists( $id, $_POST['nabz_registration_profile'] ) ) {
                continue;
            }
            $raw = $_POST['nabz_registration_profile'][ $id ];
            $stored = get_user_meta( $user_id, $field['key'], true );
            if ( ! is_scalar( $stored ) ) {
                continue;
            }
            if ( ! is_string( $raw ) ) {
                return new \WP_Error( 'nabz_invalid_profile_field', 'مقدار «' . $field['label'] . '» معتبر نیست.' );
            }
            $value = wp_unslash( $raw );
            // An unrelated profile save must preserve missing/retired choices.
            if ( $value === (string) $stored ) {
                continue;
            }
            if ( $value === '' && $field['required'] ) {
                return new \WP_Error( 'nabz_required_profile_field', 'انتخاب «' . $field['label'] . '» الزامی است.' );
            }
            if ( $value !== '' && ! in_array( $value, $field['options'], true ) ) {
                return new \WP_Error( 'nabz_invalid_profile_field', 'مقدار «' . $field['label'] . '» معتبر نیست.' );
            }
            $values[ $field['key'] ] = $value;
        }
        return $values;
    }

    public function validate( \WP_Error $errors, bool $update, $user ): void {
        if ( ! $update || empty( $user->ID ) ) {
            return;
        }
        $values = $this->posted_values( (int) $user->ID );
        if ( is_wp_error( $values ) ) {
            $errors->add( $values->get_error_code(), $values->get_error_message() );
        }
    }

    public function save( int $user_id ): void {
        $values = $this->posted_values( $user_id );
        if ( is_wp_error( $values ) ) {
            return;
        }
        foreach ( $values as $key => $value ) {
            if ( $value === '' ) {
                delete_user_meta( $user_id, $key );
            } else {
                update_user_meta( $user_id, $key, $value );
            }
        }
    }
}
