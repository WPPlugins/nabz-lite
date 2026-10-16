<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;


use Nabz\Support\Icons;

/**
 * Surfaces a customer's RFM segment + manual tags inside the native WordPress /
 * WooCommerce user-edit screen, and adds a «سگمنت» column to the users list.
 */
class UserProfile {
    public function register(): void {
        add_action( 'show_user_profile', [ $this, 'render_panel' ] );
        add_action( 'edit_user_profile', [ $this, 'render_panel' ] );
        add_action( 'personal_options_update', [ $this, 'save' ] );
        add_action( 'edit_user_profile_update', [ $this, 'save' ] );

        add_filter( 'manage_users_columns', [ $this, 'add_column' ] );
        add_filter( 'manage_users_custom_column', [ $this, 'render_column' ], 10, 3 );
    }

    public function render_panel( \WP_User $user ): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $repo = new RfmRepository();
        $row  = $repo->for_customer( (int) $user->ID );
        $tags = Tags::for_user( (int) $user->ID );
        $crm_url = admin_url( 'admin.php?page=nabz-customers' );
        ?>
        <h2 class="nbz-user-profile-heading">
            <?php echo wp_kses( Icons::get( 'users', 'nbz-up-icon' ), Icons::allowed_html() ); ?>
            نبض — پروفایل مشتری (RFM)
        </h2>
        <table class="form-table" role="presentation">
            <tr>
                <th>سگمنت RFM</th>
                <td>
                    <?php if ( $row ) :
                        $seg = (string) $row['segment']; ?>
                        <span class="nbz-user-profile-segment">
                            <?php echo esc_html( Segments::label( $seg ) ); ?>
                        </span>
                        <p class="description nbz-user-profile-summary">
                            امتیاز R/F/M:
                            <code dir="ltr"><?php echo (int) $row['r_score']; ?> / <?php echo (int) $row['f_score']; ?> / <?php echo (int) $row['m_score']; ?></code>
                            &nbsp;•&nbsp; آخرین خرید: <?php echo (int) $row['recency_days']; ?> روز پیش
                            &nbsp;•&nbsp; تعداد سفارش: <?php echo (int) $row['frequency']; ?>
                            &nbsp;•&nbsp; مجموع خرید: <?php echo esc_html( Money::price( (float) $row['monetary'] ) ); ?>
                        </p>
                    <?php else : ?>
                        <em>هنوز داده‌ی RFM برای این مشتری محاسبه نشده است.</em>
                        <p class="description">
                            از صفحه‌ی <a href="<?php echo esc_url( $crm_url ); ?>">مشتریان (CRM)</a> دکمه‌ی «به‌روزرسانی محاسبات» را بزنید.
                        </p>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th><label for="nabz_tags">تگ‌های مشتری</label></th>
                <td>
                    <?php wp_nonce_field( 'nabz_save_user_tags', 'nabz_tags_nonce' ); ?>
                    <input type="text" name="nabz_tags" id="nabz_tags" class="regular-text" dir="rtl"
                           value="<?php echo esc_attr( implode( '، ', $tags ) ); ?>"
                           placeholder="مثلاً: عمده‌فروش، صنف طلا، مشتری ویژه">
                    <p class="description">تگ‌ها را با ویرگول جدا کنید. برای دسته‌بندی آزاد (مثل خط شغلی) استفاده کنید.</p>
                </td>
            </tr>
        </table>
        <?php
    }

    public function save( int $user_id ): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        if ( ! isset( $_POST['nabz_tags_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nabz_tags_nonce'] ) ), 'nabz_save_user_tags' ) ) {
            return;
        }
        $raw = isset( $_POST['nabz_tags'] ) ? sanitize_text_field( wp_unslash( $_POST['nabz_tags'] ) ) : '';
        Tags::set( $user_id, Tags::parse( $raw ) );
    }

    public function add_column( array $cols ): array {
        $cols['nabz_segment'] = 'سگمنت نبض';
        return $cols;
    }

    /** @param string $output @param string $column @param int $user_id */
    public function render_column( $output, $column, $user_id ) {
        if ( $column !== 'nabz_segment' ) {
            return $output;
        }
        $row = ( new RfmRepository() )->for_customer( (int) $user_id );
        if ( ! $row ) {
            return '<span title="فقط سفارش‌های معتبر پرداخت‌شده وارد تحلیل می‌شوند. محاسبات از صفحه مشتریان قابل به‌روزرسانی است.">فاقد سابقه در آخرین محاسبه</span>';
        }
        $seg = (string) $row['segment'];
        return '<span style="display:inline-block;padding:1px 8px;border-radius:8px;color:#fff;font-size:11px;background:#0a0a0a">'
            . esc_html( Segments::label( $seg ) ) . '</span>';
    }
}
