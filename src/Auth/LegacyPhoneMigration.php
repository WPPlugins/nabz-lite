<?php
namespace Nabz\Auth;

defined( 'ABSPATH' ) || exit;

/** Explicit, repeatable import of an existing plugin's phone metadata. */
final class LegacyPhoneMigration {
    private const KEYS = [ 'phone', 'billing_phone', 'mobile', 'digits_phone', 'digits_phone_no', 'digt_phone' ];

    public function register(): void {
        add_action( 'admin_menu', function () {
            add_submenu_page( 'nabz', 'انتقال شماره کاربران', 'انتقال شماره کاربران', 'manage_options', 'nabz-phone-migration', [ $this, 'render' ] );
        }, 30 );
        add_action( 'admin_post_nabz_migrate_phones', [ $this, 'handle' ] );
    }

    public static function normalize( string $raw ): string {
        $raw = strtr( $raw, array_combine(
            preg_split( '//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY ),
            str_split( '01234567890123456789' )
        ) );
        // Do not interpret serialized/JSON/email content as a phone number.
        if ( ! preg_match( '/^[+\d\s().\-]+$/u', $raw ) ) { return ''; }
        $phone = preg_replace( '/\D/', '', $raw );
        if ( strpos( $phone, '0098' ) === 0 ) { $phone = substr( $phone, 2 ); }
        if ( strlen( $phone ) === 12 && strpos( $phone, '98' ) === 0 ) { $phone = '0' . substr( $phone, 2 ); }
        if ( strlen( $phone ) === 10 && strpos( $phone, '9' ) === 0 ) { $phone = '0' . $phone; }
        return preg_match( '/^09\d{9}$/', $phone ) ? $phone : '';
    }

    /** Discover names/counts only; never expose user contact details in the UI. */
    public function sources(): array {
        global $wpdb;
        $rows = $wpdb->get_results( "SELECT meta_key, COUNT(DISTINCT user_id) AS users FROM {$wpdb->usermeta} WHERE meta_key LIKE '%phone%' OR meta_key LIKE '%mobile%' GROUP BY meta_key ORDER BY meta_key", ARRAY_A );
        return array_values( array_filter( $rows, static function ( array $row ): bool {
            return ! in_array( $row['meta_key'], self::KEYS, true ) && $row['meta_key'] !== 'shipping_phone';
        } ) );
    }

    /** Build a normalized ownership index across the legacy and recognized keys. */
    public function inspect( string $source ): array {
        global $wpdb;
        $allowed = array_column( $this->sources(), 'meta_key' );
        if ( ! in_array( $source, $allowed, true ) ) { throw new \RuntimeException( 'فیلد شمارهٔ انتخاب‌شده موجود نیست.' ); }
        $keys = array_merge( self::KEYS, [ $source ] );
        $placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT m.user_id, m.meta_key, m.meta_value FROM {$wpdb->usermeta} m INNER JOIN {$wpdb->users} u ON u.ID=m.user_id WHERE m.meta_key IN ($placeholders)", $keys
        ), ARRAY_A );
        $owners = [];
        $values = [];
        $legacy = [];
        foreach ( $rows as $row ) {
            $id = (int) $row['user_id'];
            $phone = self::normalize( $row['meta_value'] );
            $values[ $id ][ $row['meta_key'] ][] = $row['meta_value'];
            if ( $phone !== '' ) { $owners[ $phone ][ $id ] = true; }
            if ( $row['meta_key'] === $source ) { $legacy[ $id ][] = $phone; }
        }
        // Older Nabz accounts can be identified by username without metadata.
        foreach ( $wpdb->get_results( "SELECT ID,user_login FROM {$wpdb->users} WHERE LEFT(user_login,2)='u_'", ARRAY_A ) as $row ) {
            $phone = self::normalize( substr( $row['user_login'], 2 ) );
            if ( $phone !== '' ) { $owners[ $phone ][ (int) $row['ID'] ] = true; }
        }
        $report = [ 'total' => count( $legacy ), 'ready' => 0, 'already' => 0, 'invalid' => 0, 'conflict' => 0, 'candidates' => [] ];
        foreach ( $legacy as $id => $phones ) {
            $unique = array_values( array_unique( $phones ) );
            if ( in_array( '', $unique, true ) ) { $report['invalid']++; continue; }
            if ( count( $unique ) !== 1 || count( $owners[ $unique[0] ] ) !== 1 ) { $report['conflict']++; continue; }
            $phone = $unique[0];
            $conflict = count( $values[ $id ]['phone'] ?? [] ) > 1;
            foreach ( self::KEYS as $key ) {
                foreach ( $values[ $id ][ $key ] ?? [] as $current ) {
                    if ( trim( $current ) !== '' && self::normalize( $current ) !== $phone ) { $conflict = true; }
                }
            }
            if ( $conflict ) { $report['conflict']++; continue; }
            if ( ( $values[ $id ]['phone'] ?? [] ) === [ $phone ] ) { $report['already']++; continue; }
            $report['ready']++;
            $report['candidates'][ $id ] = $phone;
        }
        return $report;
    }

    /** Only the canonical phone field changes; the source remains the backup. */
    public function migrate( string $source ): array {
        if ( ! current_user_can( 'manage_options' ) ) { throw new \RuntimeException( 'دسترسی کافی نیست.' ); }
        if ( ! add_option( 'nabz_phone_migration_lock', time(), '', false ) ) {
            throw new \RuntimeException( 'انتقال دیگری در حال اجراست؛ پس از پایان دوباره تلاش کنید.' );
        }
        try {
            $report = $this->inspect( $source );
            $report['migrated'] = 0;
            $report['failed'] = 0;
            foreach ( array_slice( $report['candidates'], 0, 200, true ) as $id => $phone ) {
                // Compare the inspected field before writing; never overwrite a
                // concurrent profile edit. Legacy data is never removed.
                foreach ( array_merge( self::KEYS, [ $source ] ) as $key ) {
                    $current = get_user_meta( $id, $key, false );
                    if ( $key === $source && ! $current ) { $report['failed']++; continue 2; }
                    foreach ( $current as $value ) {
                        if ( ! is_scalar( $value ) || ( trim( (string) $value ) !== '' && self::normalize( (string) $value ) !== $phone ) || ( $key === $source && trim( (string) $value ) === '' ) ) {
                            $report['failed']++;
                            continue 3;
                        }
                    }
                }
                $before = get_user_meta( $id, 'phone', false );
                if ( count( $before ) > 1 ) { $report['failed']++; continue; }
                $ok = $before
                    ? update_user_meta( $id, 'phone', $phone, $before[0] )
                    : add_user_meta( $id, 'phone', $phone, true );
                if ( $ok ) { $report['migrated']++; } else { $report['failed']++; }
            }
            unset( $report['candidates'] );
            return $report;
        } finally {
            delete_option( 'nabz_phone_migration_lock' );
        }
    }

    public function handle(): void {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'دسترسی کافی نیست.', '', [ 'response' => 403 ] ); }
        check_admin_referer( 'nabz_migrate_phones' );
        $source = isset( $_POST['source'] ) ? sanitize_text_field( wp_unslash( $_POST['source'] ) ) : '';
        try {
            $report = $this->migrate( $source );
            $message = sprintf( '%d شماره منتقل شد؛ %d مورد ناموفق. فیلد قدیمی و اطلاعات حساب‌ها حفظ شدند.', $report['migrated'], $report['failed'] );
        } catch ( \RuntimeException $e ) { $message = $e->getMessage(); }
        set_transient( 'nabz_phone_migration_' . get_current_user_id(), $message, 300 );
        wp_safe_redirect( add_query_arg( [ 'page' => 'nabz-phone-migration', 'source' => $source ], admin_url( 'admin.php' ) ) );
        exit;
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) { return; }
        $sources = $this->sources();
        $source = isset( $_GET['source'] ) ? sanitize_text_field( wp_unslash( $_GET['source'] ) ) : '';
        echo '<div class="wrap" dir="rtl"><h1>انتقال شماره کاربران به نبض</h1><p>فیلد شمارهٔ افزونهٔ قبلی را انتخاب کنید. فقط شماره‌های معتبر و یکتا در <code>phone</code> ذخیره می‌شوند. شماره‌های متعارض، حساب‌ها و فیلدهای قدیمی دست‌نخورده می‌مانند.</p>';
        $message = get_transient( 'nabz_phone_migration_' . get_current_user_id() );
        if ( $message ) { echo '<div class="notice notice-info"><p>' . esc_html( $message ) . '</p></div>'; }
        echo '<form method="get"><input type="hidden" name="page" value="nabz-phone-migration"><label for="nabz-phone-source">فیلد شمارهٔ قبلی </label><select id="nabz-phone-source" name="source"><option value="">انتخاب کنید</option>';
        foreach ( $sources as $row ) {
            echo '<option value="' . esc_attr( $row['meta_key'] ) . '" ' . selected( $source, $row['meta_key'], false ) . '>' . esc_html( $row['meta_key'] . ' (' . $row['users'] . ')' ) . '</option>';
        }
        echo '</select> <button class="button">بررسی شماره‌ها</button></form>';
        if ( $source !== '' ) {
            try {
                $report = $this->inspect( $source );
                echo '<table class="widefat striped" style="max-width:640px;margin-top:20px"><tbody>';
                foreach ( [ 'total' => 'کل کاربران فیلد قدیمی', 'ready' => 'آمادهٔ انتقال', 'already' => 'قبلاً منتقل‌شده', 'invalid' => 'شمارهٔ خالی یا نامعتبر', 'conflict' => 'شمارهٔ تکراری یا متعارض (نیازمند بررسی)' ] as $key => $label ) {
                    echo '<tr><th>' . esc_html( $label ) . '</th><td>' . esc_html( number_format_i18n( $report[ $key ] ) ) . '</td></tr>';
                }
                echo '</tbody></table>';
                if ( $report['ready'] ) {
                    echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="nabz_migrate_phones"><input type="hidden" name="source" value="' . esc_attr( $source ) . '">';
                    wp_nonce_field( 'nabz_migrate_phones' );
                    submit_button( 'انتقال شماره‌های معتبر (حداکثر ۲۰۰ کاربر در هر نوبت)' );
                    echo '</form>';
                }
            } catch ( \RuntimeException $e ) { echo '<p>' . esc_html( $e->getMessage() ) . '</p>'; }
        }
        echo '</div>';
    }
}
