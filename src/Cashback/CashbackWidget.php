<?php
namespace Nabz\Cashback;

defined( 'ABSPATH' ) || exit;

use Nabz\Plugin;

/** Classic WordPress widget for themes that do not use block widgets. */
final class CashbackWidget extends \WP_Widget {
    public function __construct() {
        parent::__construct(
            'nabz_cashback_wallet',
            'نبض — کیف پول کش‌بک',
            [
                'classname'                   => 'nbz-cashback-widget',
                'description'                 => 'موجودی کیف پول یا پیشنهاد کش‌بک را در نوار کناری فروشگاه نمایش می‌دهد.',
                'customize_selective_refresh' => true,
            ]
        );
    }

    public function widget( $args, $instance ): void {
        $service = Plugin::instance()->container()->get( Service::class );
        if ( ! $service instanceof Service || ! $service->enabled() ) {
            return;
        }
        $view     = isset( $instance['view'] ) && $instance['view'] === 'offer' ? 'offer' : 'balance';
        $title    = isset( $instance['title'] ) ? (string) $instance['title'] : '';
        $frontend = new Frontend( $service );
        $content  = $frontend->render_widget_content( $view );
        if ( $content === '' ) {
            return;
        }

        echo wp_kses_post( isset( $args['before_widget'] ) ? (string) $args['before_widget'] : '' );
        if ( $title !== '' ) {
            $title = apply_filters( 'widget_title', $title, $instance, $this->id_base );
            echo wp_kses_post( isset( $args['before_title'] ) ? (string) $args['before_title'] : '' );
            echo esc_html( $title );
            echo wp_kses_post( isset( $args['after_title'] ) ? (string) $args['after_title'] : '' );
        }
        echo wp_kses( $content, Frontend::allowed_html() );
        echo wp_kses_post( isset( $args['after_widget'] ) ? (string) $args['after_widget'] : '' );
    }

    public function form( $instance ): void {
        $title = isset( $instance['title'] ) ? (string) $instance['title'] : 'کیف پول من';
        $view  = isset( $instance['view'] ) && $instance['view'] === 'offer' ? 'offer' : 'balance';
        ?>
        <p>
            <label for="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>">عنوان</label>
            <input class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'title' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'title' ) ); ?>" type="text" value="<?php echo esc_attr( $title ); ?>">
        </p>
        <p>
            <label for="<?php echo esc_attr( $this->get_field_id( 'view' ) ); ?>">نوع نمایش</label>
            <select class="widefat" id="<?php echo esc_attr( $this->get_field_id( 'view' ) ); ?>" name="<?php echo esc_attr( $this->get_field_name( 'view' ) ); ?>">
                <option value="balance" <?php selected( $view, 'balance' ); ?>>موجودی و کیف پول مشتری</option>
                <option value="offer" <?php selected( $view, 'offer' ); ?>>معرفی درصد کش‌بک</option>
            </select>
        </p>
        <p class="description">نمای موجودی برای مهمان، دکمهٔ ورود به حساب را نمایش می‌دهد.</p>
        <?php
    }

    public function update( $new_instance, $old_instance ): array {
        return [
            'title' => isset( $new_instance['title'] ) ? sanitize_text_field( (string) $new_instance['title'] ) : '',
            'view'  => isset( $new_instance['view'] ) && $new_instance['view'] === 'offer' ? 'offer' : 'balance',
        ];
    }
}
