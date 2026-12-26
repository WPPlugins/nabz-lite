<?php
namespace Nabz\Admin\Views;

use Nabz\Admin\Pages\JourneysPage;
use Nabz\Settings\CartRecovery;
use Nabz\Settings\MessageEvents;
use Nabz\Settings\Options;

defined( 'ABSPATH' ) || exit;

/** Shared, editable cart automation in Lite, Premium and Timing. */
final class CartRecoveryView {
    public function render( bool $admin_controls = false, ?DeliveryRoutesView $delivery = null ): void {
        $type = CartRecovery::configured_type();
        if ( $admin_controls && ! MessageEvents::customer_enabled( $type ) ) {
            $type = '';
        }
        ?>
        <div<?php if ( $admin_controls ) : ?> class="ss-msg-item ss-msg-item--event" data-message-type="abandoned_cart"<?php endif; ?> id="nabz-cart-recovery">
            <?php if ( $admin_controls ) : ?>
            <div class="ss-msg-item__head">
                <div>
                    <h3 class="ss-msg-item__title">بازیابی سبد رهاشده</h3>
                    <?php JourneysPage::render_event_source( 'abandoned_cart' ); ?>
                    <p class="ss-field__hint">برای هر سبد فقط یک پیام، پس از آخرین تغییر سبد. پیام تخفیف به ارسال یادآوری ساده وابسته نیست.</p>
                </div>
            </div>
            <?php else : ?>
                <p class="description">برای هر سبد فقط یک پیام، پس از آخرین تغییر سبد. پیام تخفیف به ارسال یادآوری ساده وابسته نیست.</p>
            <?php endif; ?>
            <table class="form-table">
                <tr><th><label for="cart_recovery_mode"><?php echo $admin_controls ? 'پیام بازیابی برای مشتری' : 'نوع پیام بازیابی'; ?></label></th><td>
                    <select id="cart_recovery_mode" name="cart_recovery_mode">
                        <option value="" <?php selected( $type, '' ); ?>>غیرفعال</option>
                        <option value="abandoned_cart" <?php selected( $type, 'abandoned_cart' ); ?>>یادآوری ساده</option>
                        <option value="cart_recovery_followup" <?php selected( $type, 'cart_recovery_followup' ); ?>>پیشنهاد تخفیف</option>
                    </select>
                    <p class="description">در حالت پیشنهاد تخفیف، همان اولین پیام حاوی کد تخفیف و لینک ادامهٔ خرید است.</p>
                    <?php if ( $admin_controls ) : foreach ( CartRecovery::TYPES as $variant ) : ?>
                        <button type="button" class="button button-small" data-nbz-message-preview="<?php echo esc_attr( $variant ); ?>" data-nbz-message-label="<?php echo esc_attr( $variant === 'abandoned_cart' ? 'یادآوری ساده' : 'پیشنهاد تخفیف' ); ?>" aria-label="<?php echo esc_attr( $variant === 'abandoned_cart' ? 'مشاهده نمونه یادآوری ساده' : 'مشاهده نمونه پیشنهاد تخفیف' ); ?>"><?php echo esc_html( $variant === 'abandoned_cart' ? 'نمونه یادآوری' : 'نمونه تخفیف' ); ?></button>
                    <?php endforeach; endif; ?>
                </td></tr>
                <tr><th><label for="abandoned_cart_delay_min">تأخیر ارسال (دقیقه)</label></th><td>
                    <input id="abandoned_cart_delay_min" name="abandoned_cart_delay_min" type="number" min="5" required value="<?php echo esc_attr( Options::get( 'abandoned_cart_delay_min', 420 ) ); ?>">
                    <p class="description">مثلاً ۳۰ یعنی ۳۰ دقیقه پس از آخرین تغییر سبد. تغییر کالاها زمان انتظار را از نو شروع می‌کند؛ پس از یک یادآوری، بازدید و تغییر سبد پیام تازه‌ای ایجاد نمی‌کند. خالی‌کردن سبد یا ثبت سفارش این چرخه را پایان می‌دهد.</p>
                </td></tr>
                <tr><th><label for="abandoned_cart_discount_percent">تخفیف بازیابی (درصد)</label></th><td>
                    <input id="abandoned_cart_discount_percent" name="abandoned_cart_discount_percent" type="number" min="0" max="100" step="0.1" required value="<?php echo esc_attr( Options::get( 'abandoned_cart_discount_percent', 0 ) ); ?>">
                    <p class="description">برای پیشنهاد تخفیف، بیشتر از صفر وارد کنید. هر حساب فقط یک کد اختصاصی با اعتبار ۷ روز و یک بار مصرف دارد؛ سبد جدید کد یا مهلت تازه‌ای نمی‌سازد. اگر کد معتبر در دسترس نباشد، پیام پیشنهاد تخفیف ارسال نمی‌شود و دلیل در گزارش ثبت می‌شود.</p>
                </td></tr>
                <tr><th>لینک ادامهٔ خرید</th><td>
                    <label><input type="checkbox" name="frictionless_cart_enabled" value="1" <?php checked( (bool) Options::get( 'frictionless_cart_enabled', true ) ); ?>> بازسازی سبد و رفتن مستقیم به پرداخت</label>
                    <p class="description">روی دستگاه جدید هم کالاها بازسازی می‌شوند؛ تخفیف پس از ورود به حساب صاحب کد خودکار اعمال می‌شود.</p>
                </td></tr>
            </table>
            <?php if ( $delivery !== null ) : ?>
                <?php $delivery->render( 'abandoned_cart', 'مسیر یادآوری ساده' ); ?>
                <?php $delivery->render( 'cart_recovery_followup', 'مسیر پیشنهاد تخفیف' ); ?>
            <?php endif; ?>
        </div>
        <?php
    }
}
