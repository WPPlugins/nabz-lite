<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

use Nabz\Container;
use Nabz\Orders\ShipmentNotification;
use Nabz\Orders\TrackingDetails;
use Nabz\Orders\DeliveryEstimate;
use Nabz\Settings\Options;

/** HPOS-safe shipment controls on the WooCommerce order edit screen. */
class OrderTrackingMetaBox {
    private const NONCE_ACTION = 'nabz_save_order_tracking';
    private const NONCE_NAME   = 'nabz_order_tracking_nonce';

    private ShipmentNotification $notifications;

    public function __construct( Container $c ) {
        $this->notifications = $c->get( ShipmentNotification::class );
    }

    /** @return array{url:string,version:string} */
    private static function asset( string $relative ): array {
        $path = NABZ_PATH . $relative;
        return [
            'url'     => NABZ_URL . $relative,
            'version' => is_readable( $path ) ? (string) filemtime( $path ) : NABZ_VERSION,
        ];
    }

    public function register(): void {
        add_action( 'add_meta_boxes', [ $this, 'add_meta_box' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        // WooCommerce saves billing data and status at priority 40. Running at 45
        // lets a same-request status job be upgraded using the final phone/code.
        add_action( 'woocommerce_process_shop_order_meta', [ $this, 'save' ], 45, 2 );
    }

    public function enqueue_assets(): void {
        if ( ! function_exists( 'get_current_screen' ) ) {
            return;
        }
        $screen = get_current_screen();
        if ( ! $screen ) {
            return;
        }
        $screen_ids = [ 'shop_order' ];
        if ( function_exists( 'wc_get_page_screen_id' ) ) {
            $screen_ids[] = wc_get_page_screen_id( 'shop-order' );
        }
        if (
            ! in_array( (string) $screen->id, array_unique( $screen_ids ), true )
            && (string) ( $screen->post_type ?? '' ) !== 'shop_order'
        ) {
            return;
        }
        $css = self::asset( 'assets/css/order-tracking.css' );
        $js  = self::asset( 'assets/js/order-tracking.js' );
        wp_enqueue_style(
            'nabz-order-tracking',
            $css['url'],
            [],
            $css['version']
        );
        wp_enqueue_script(
            'nabz-order-tracking',
            $js['url'],
            [],
            $js['version'],
            true
        );
    }

    public function add_meta_box(): void {
        $screens = [ 'shop_order' ];
        if ( function_exists( 'wc_get_page_screen_id' ) ) {
            $screens[] = wc_get_page_screen_id( 'shop-order' );
        }
        foreach ( array_unique( array_filter( $screens ) ) as $screen ) {
            add_meta_box(
                'nbz-order-shipment',
                'ارسال مرسوله با نبض',
                [ $this, 'render' ],
                $screen,
                'side',
                'default'
            );
        }
    }

    public function render( $object ): void {
        $order = $this->resolve_order( $object );
        if ( ! $order ) {
            return;
        }
        $details  = $this->notifications->tracking_details( $order );
        $tracking = $details['tracking_code'];
        $stored_method = TrackingDetails::stored_shipping_method( $order );
        $stored_url    = TrackingDetails::stored_tracking_url( $order );
        $known_methods = [
            'پست ایران' => 'post',
            'تیپاکس'    => 'tipax',
            'پیک'       => 'courier',
        ];
        $method_choice = $stored_method === ''
            ? 'auto'
            : ( $known_methods[ $stored_method ] ?? 'custom' );
        $custom_method = $method_choice === 'custom' ? $stored_method : '';
        $job      = $this->notifications->job( $order );
        $status   = (string) ( $job['status'] ?? '' );
        $variant  = ShipmentNotification::variant_from_job( $job );
        $sent_code = ShipmentNotification::tracking_code_from_job( $job );
        $enabled  = $this->notifications->enabled();
        $active   = Options::active_message_types();
        $entitled = empty( $active ) || in_array( 'order_shipped', $active, true );
        $auto = (bool) Options::get( 'order_tracking_auto_send', true );

        wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );
        ?>
        <p>
            <label for="nabz_tracking_code"><strong>کد رهگیری مرسوله</strong></label>
        </p>
        <p>
            <input
                type="text"
                class="widefat"
                id="nabz_tracking_code"
                name="nabz_tracking_code"
                value="<?php echo esc_attr( $tracking ); ?>"
                maxlength="64"
                dir="ltr"
                autocomplete="off"
                placeholder="مثلاً 123456789012345678901234"
            >
        </p>

        <p><label for="nabz_delivery_eta_date"><strong>تاریخ تقریبی تحویل</strong></label></p>
        <p><input type="date" class="widefat" id="nabz_delivery_eta_date" name="nabz_delivery_eta_date" value="<?php echo esc_attr( DeliveryEstimate::sanitize_date( (string) $order->get_meta( DeliveryEstimate::DATE_META ) ) ); ?>"></p>
        <p class="description">تاریخ میلادی انتخاب‌شده در پیام به شمسی نمایش داده می‌شود. این تاریخ بر برآورد روزهای تحویل در تنظیمات زمان‌بندی اولویت دارد؛ از سرویس پست دریافت نمی‌شود.</p>

        <div class="nbz-shipping-method-control" data-nbz-shipping-control>
            <p>
                <label for="nabz_shipping_method"><strong>روش ارسال</strong></label>
            </p>
            <div class="nbz-shipping-method-control__row">
                <select class="widefat" id="nabz_shipping_method" name="nabz_shipping_method">
                    <option value="auto" <?php selected( $method_choice, 'auto' ); ?>>
                        خودکار از سفارش<?php echo $details['shipping_method'] !== '' && $stored_method === '' ? ' — ' . esc_html( $details['shipping_method'] ) : ''; ?>
                    </option>
                    <option value="post" <?php selected( $method_choice, 'post' ); ?>>پست ایران</option>
                    <option value="tipax" <?php selected( $method_choice, 'tipax' ); ?>>تیپاکس</option>
                    <option value="courier" <?php selected( $method_choice, 'courier' ); ?>>پیک</option>
                    <option value="custom" <?php selected( $method_choice, 'custom' ); ?>>سفارشی</option>
                </select>
                <button
                    type="button"
                    class="button nbz-shipping-method-control__custom-button"
                    data-nbz-custom-shipping
                    aria-controls="nabz_custom_shipping_fields"
                    aria-expanded="<?php echo $method_choice === 'custom' ? 'true' : 'false'; ?>"
                >روش سفارشی</button>
            </div>
            <div
                id="nabz_custom_shipping_fields"
                class="nbz-shipping-method-control__custom-fields"
                data-nbz-custom-shipping-fields
                <?php echo $method_choice === 'custom' ? '' : 'hidden'; ?>
            >
                <p>
                    <label for="nabz_custom_shipping_method"><strong>نام روش سفارشی</strong></label>
                    <input
                        type="text"
                        class="widefat"
                        id="nabz_custom_shipping_method"
                        name="nabz_custom_shipping_method"
                        value="<?php echo esc_attr( $custom_method ); ?>"
                        maxlength="80"
                        placeholder="مثلاً باربری ویژه"
                        data-nbz-custom-shipping-name
                    >
                </p>
                <p>
                    <label for="nabz_tracking_url"><strong>لینک رهگیری سفارشی</strong></label>
                    <input
                        type="url"
                        class="widefat"
                        id="nabz_tracking_url"
                        name="nabz_tracking_url"
                        value="<?php echo esc_attr( $method_choice === 'custom' ? $stored_url : '' ); ?>"
                        maxlength="2048"
                        dir="ltr"
                        inputmode="url"
                        placeholder="https://example.com/tracking"
                    >
                </p>
                <p class="description">اگر لینک وارد نشود، لینک مشاهده سفارش برای مشتری ارسال می‌شود.</p>
            </div>
        </div>

        <?php if ( $job ) :
            $labels = [
                'queued'    => 'در صف ارسال',
                'running'   => 'در حال ارسال',
                'completed' => 'پذیرفته‌شده توسط سرویس',
                'dead'      => 'ارسال ناموفق',
            ];
            $colors = [
                'queued'    => '#996800',
                'running'   => '#135e96',
                'completed' => '#008a20',
                'dead'      => '#b32d2e',
            ];
            ?>
            <div style="margin:12px 0;padding:10px;border:1px solid #dcdcde;background:#fff;">
                <p style="margin:0 0 6px;color:<?php echo esc_attr( $colors[ $status ] ?? '#50575e' ); ?>;">
                    <strong><?php echo esc_html( $labels[ $status ] ?? $status ); ?></strong>
                </p>
                <p style="margin:0;color:#646970;">
                    <?php echo $variant === 'tracking' ? 'پیام کددار' : 'پیام عادی'; ?>
                    · job #<?php echo (int) $job['id']; ?>
                </p>
                <?php if ( $sent_code !== '' ) : ?>
                    <p style="margin:6px 0 0;color:#646970;" dir="ltr">
                        <code><?php echo esc_html( $sent_code ); ?></code>
                    </p>
                <?php endif; ?>
                <?php if ( $status === 'dead' && ! empty( $job['last_error'] ) ) : ?>
                    <p style="margin:8px 0 0;color:#b32d2e;"><?php echo esc_html( (string) $job['last_error'] ); ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ( ! $job && $enabled ) : ?>
            <p>
                <label>
                    <input type="checkbox" name="nabz_send_shipping_sms" value="1">
                    ارسال پیامک با ذخیره سفارش
                </label>
            </p>
            <?php if ( $auto ) : ?>
                <p class="description">ثبت یا تغییر کد، پیام کددار را خودکار در صف می‌گذارد.</p>
            <?php endif; ?>
        <?php elseif ( ! $job ) : ?>
            <p class="description">
                <?php echo $entitled
                    ? 'رویداد «ارسال سفارش» غیرفعال است.'
                    : 'رویداد «ارسال سفارش» در پلن فعلی فعال نیست.'; ?>
                <?php if ( current_user_can( 'manage_options' ) ) : ?>
                    <a href="<?php echo esc_url( admin_url( 'admin.php?page=nabz-messages' ) ); ?>">تنظیمات پیام‌ها</a>
                <?php endif; ?>
            </p>
        <?php elseif ( $status === 'dead' && $enabled ) : ?>
            <p>
                <label>
                    <input type="checkbox" name="nabz_retry_shipping_sms" value="1">
                    تلاش دوباره با همان پیام و شناسه ارسال
                </label>
            </p>
        <?php elseif ( $status === 'dead' ) : ?>
            <p class="description">برای تلاش دوباره، رویداد «ارسال سفارش» را فعال کنید.</p>
        <?php else : ?>
            <p class="description">این سفارش پیام ارسال دیگری ایجاد نمی‌کند.</p>
        <?php endif;
    }

    public function save( $order_id, $object = null ): void {
        if ( empty( $_POST[ self::NONCE_NAME ] ) ) {
            return;
        }
        $nonce = sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_NAME ] ) );
        if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) || ! $this->can_edit( (int) $order_id ) ) {
            return;
        }
        $order = $this->resolve_order( $object ?: $order_id );
        if ( ! $order ) {
            return;
        }

        $old_details = $this->notifications->tracking_details( $order );
        if ( isset( $_POST['nabz_delivery_eta_date'] ) ) {
            $eta = DeliveryEstimate::sanitize_date( wp_unslash( (string) $_POST['nabz_delivery_eta_date'] ) );
            if ( $eta === '' ) {
                $order->delete_meta_data( DeliveryEstimate::DATE_META );
            } else {
                $order->update_meta_data( DeliveryEstimate::DATE_META, $eta );
            }
        }
        $new = isset( $_POST['nabz_tracking_code'] )
            ? ShipmentNotification::sanitize_tracking_code( wp_unslash( (string) $_POST['nabz_tracking_code'] ) )
            : '';
        if ( $new === '' ) {
            $order->delete_meta_data( ShipmentNotification::TRACKING_CODE_META );
        } else {
            $order->update_meta_data( ShipmentNotification::TRACKING_CODE_META, $new );
        }
        $choice = isset( $_POST['nabz_shipping_method'] )
            ? sanitize_key( wp_unslash( (string) $_POST['nabz_shipping_method'] ) )
            : 'auto';
        $methods = [
            'post'    => 'پست ایران',
            'tipax'   => 'تیپاکس',
            'courier' => 'پیک',
        ];
        $method = $methods[ $choice ] ?? '';
        $url    = '';
        if ( $choice === 'custom' ) {
            $method = TrackingDetails::sanitize_shipping_method(
                wp_unslash( (string) ( $_POST['nabz_custom_shipping_method'] ?? '' ) )
            );
            if ( $method !== '' ) {
                $url = TrackingDetails::sanitize_tracking_url(
                    wp_unslash( (string) ( $_POST['nabz_tracking_url'] ?? '' ) )
                );
            }
        }
        if ( $method === '' ) {
            $order->delete_meta_data( TrackingDetails::SHIPPING_METHOD_META );
            $order->delete_meta_data( TrackingDetails::TRACKING_URL_META );
        } else {
            $order->update_meta_data( TrackingDetails::SHIPPING_METHOD_META, $method );
            if ( $url === '' ) {
                $order->delete_meta_data( TrackingDetails::TRACKING_URL_META );
            } else {
                $order->update_meta_data( TrackingDetails::TRACKING_URL_META, $url );
            }
        }
        $order->save_meta_data();
        ( new DeliveryEstimate( \Nabz\Plugin::instance()->container() ) )->on_order_updated( $order_id, $order );

        if ( ! empty( $_POST['nabz_retry_shipping_sms'] ) ) {
            $this->notifications->retry_failed( $order );
            return;
        }

        $new_details = $this->notifications->tracking_details( $order );
        $manual  = ! empty( $_POST['nabz_send_shipping_sms'] );
        $changed = ! hash_equals( $old_details['tracking_code'], $new_details['tracking_code'] )
            || ! hash_equals( $old_details['shipping_method'], $new_details['shipping_method'] )
            || ! hash_equals( $old_details['tracking_url'], $new_details['tracking_url'] );
        $existing = $this->notifications->job( $order );
        $sync_existing = $changed && $existing !== null;
        $auto_create = Options::get( 'order_tracking_auto_send', true )
            && $new_details['tracking_code'] !== ''
            && $changed
            && $existing === null;
        if ( $manual || $sync_existing || $auto_create ) {
            $this->notifications->queue( $order, $manual ? 'manual' : 'tracking' );
        }
    }

    private function resolve_order( $object ) {
        if ( is_object( $object ) && method_exists( $object, 'get_id' ) && method_exists( $object, 'get_meta' ) ) {
            return $object;
        }
        $order_id = is_object( $object ) && isset( $object->ID )
            ? (int) $object->ID
            : (int) $object;
        return $order_id > 0 && function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;
    }

    private function can_edit( int $order_id ): bool {
        return current_user_can( 'manage_options' )
            || current_user_can( 'manage_woocommerce' )
            || current_user_can( 'edit_shop_orders' )
            || current_user_can( 'edit_post', $order_id );
    }
}
