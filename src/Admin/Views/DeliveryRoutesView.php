<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;

use Nabz\Support\MessengerBrands;

/** Delivery choices shown inside each message card. */
final class DeliveryRoutesView {
    private array $choices;
    private array $routes;
    private string $default_channel;

    public function __construct( array $choices, array $routes, string $default_channel ) {
        $this->choices = $choices;
        $this->routes = $routes;
        $this->default_channel = $default_channel;
    }

    public function render( string $type, string $caption = 'مسیر ارسال' ): void {
        $stored = $this->routes[ $type ] ?? '';
        $current = is_string( $stored ) && $stored !== 'sms' ? $stored : '';
        ?>
        <label class="nbz-message-route">
            <span><?php echo esc_html( $caption ); ?></span>
            <select name="routes[<?php echo esc_attr( $type ); ?>]">
                <option value="" <?php selected( $current, '' ); ?>><?php echo esc_html( sprintf( 'پیش‌فرض (%s)', self::label( $this->default_channel ) ) ); ?></option>
                <?php if ( $current !== '' && ! in_array( $current, $this->choices, true ) ) : ?>
                    <option value="<?php echo esc_attr( $current ); ?>" selected><?php echo esc_html( sprintf( '%s (در دسترس نیست)', self::label( $current ) ) ); ?></option>
                <?php endif; ?>
                <?php foreach ( $this->choices as $code ) : ?>
                    <?php if ( $code === 'sms' ) { continue; } ?>
                    <option value="<?php echo esc_attr( $code ); ?>" <?php selected( $current, $code ); ?>><?php echo esc_html( self::label( $code ) ); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php
    }

    private static function label( string $code ): string {
        return $code === 'sms' ? 'پیامک' : MessengerBrands::label( $code );
    }
}
