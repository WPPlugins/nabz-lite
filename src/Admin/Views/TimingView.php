<?php
namespace Nabz\Admin\Views;

use Nabz\Admin\PremiumPreview;
use Nabz\Product\Features;

defined( 'ABSPATH' ) || exit;


/** Cart recovery is free; advanced automation controls stay locked in Lite. */
class TimingView {
    public function render( array $s ): void {
        ?>
        <div class="wrap">

            <hr class="wp-header-end">

            <div class="nabz-wrap">

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get('clock'), \Nabz\Support\Icons::allowed_html() ); ?>
                        تنظیمات زمان‌بندی و رفتار
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'تنظیمات زمان‌بندی و رفتار' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h1>
                    <p class="ss-header__subtitle">کنترل سرعت ارسال، تأخیر در ارسال‌های هوشمند و قواعد رفتار مشتری</p>
                </div>
                <span class="ss-header__badge">پیکربندی پیشرفته</span>
            </div>

            <?php if ( ! empty( $_GET['updated'] ) ) : ?>
                <div class="notice notice-success"><p>تنظیمات زمان‌بندی با موفقیت ذخیره شد.</p></div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'nabz_save_timing' ); ?>
                <input type="hidden" name="action" value="nabz_save_timing">

                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('cart'), \Nabz\Support\Icons::allowed_html() ); ?>
                                بازیابی سبد رهاشده
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'بازیابی سبد رهاشده' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">زمان‌بندی یادآوری و بازسازی سبد مشتری در نبض لایت.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <table class="form-table">
                            <tr>
                                <th><label for="abandoned_cart_delay_min">تأخیر سبد خرید رهاشده (دقیقه)</label></th>
                                <td>
                                    <input id="abandoned_cart_delay_min" name="abandoned_cart_delay_min" type="number" min="5" value="<?php echo esc_attr( $s['abandoned_cart_delay_min'] ); ?>">
                                    <p class="description">پس از این مدت بی‌فعالیتی، برای هر سبد خرید فقط یک یادآوری ارسال می‌شود. بازدید مجدد و تغییر کالاها باعث ارسال دوباره نمی‌شود؛ سبد جدید پس از خالی‌کردن سبد یا ثبت سفارش شروع می‌شود.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>پرداخت بدون اصطکاک</th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="frictionless_cart_enabled" value="1" <?php checked( ! empty( $s['frictionless_cart_enabled'] ) ); ?>>
                                        لینک پیامک سبد رهاشده مستقیم به سبدِ پُرشده + پرداخت برود
                                    </label>
                                    <p class="description">با یک کلیک، سبد مشتری بازسازی و به صفحه‌ی پرداخت هدایت می‌شود (حتی برای مهمان یا دستگاه جدید).</p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>

                <?php PremiumPreview::open_section( Features::ADVANCED_AUTOMATION ); ?>
                <div class="ss-card">
                    <div class="ss-card__header"><div><h2 class="ss-card__title">تخفیف پس از خرید</h2><p class="ss-card__desc">زمان‌بندی پیام تخفیف وفاداری در نبض پریمیوم.</p></div></div>
                    <div class="ss-card__body"><table class="form-table">
                            <tr>
                                <th><label for="post_purchase_delay_days">تأخیر تخفیف پس از خرید (روز)</label></th>
                                <td>
                                    <input id="post_purchase_delay_days" name="post_purchase_delay_days" type="number" min="0" value="<?php echo esc_attr( $s['post_purchase_delay_days'] ); ?>">
                                    <p class="description">چند روز پس از تکمیل خرید، کد تخفیف وفاداری ارسال شود.</p>
                                </td>
                            </tr>
                    </table></div>
                </div>

                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('cart'), \Nabz\Support\Icons::allowed_html() ); ?>
                                سفارش مجدد
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'سفارش مجدد' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">یادآوری خرید مجدد کالای مصرفی در نبض پریمیوم.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <table class="form-table">
                            <tr>
                                <th>سفارش مجدد یک‌کلیکی</th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="reorder_enabled" value="1" <?php checked( ! empty( $s['reorder_enabled'] ) ); ?>>
                                        فعال باشد
                                    </label>
                                    <p class="description">چند روز پس از تکمیل خرید، پیامک «دوباره سفارش بده» با لینک یک‌کلیکی ارسال شود.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="reorder_delay_days">بازه‌ی مصرف (روز)</label></th>
                                <td>
                                    <input id="reorder_delay_days" name="reorder_delay_days" type="number" min="1" value="<?php echo esc_attr( $s['reorder_delay_days'] ); ?>">
                                    <p class="description">چند روز پس از خرید، یادآوری سفارش مجدد ارسال شود.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="reorder_category">محدود به دسته‌ی محصول</label></th>
                                <td>
                                    <?php
                                    if ( function_exists( 'wp_dropdown_categories' ) ) {
                                        wp_dropdown_categories( [
                                            'taxonomy'         => 'product_cat',
                                            'name'             => 'reorder_category',
                                            'id'               => 'reorder_category',
                                            'selected'         => (int) ( $s['reorder_category'] ?? 0 ),
                                            'show_option_all'  => 'همه‌ی محصولات',
                                            'hide_empty'       => false,
                                            'hierarchical'     => true,
                                            'value_field'      => 'term_id',
                                        ] );
                                    }
                                    ?>
                                    <p class="description">فقط سفارش‌های دارای محصولی از این دسته یادآوری می‌گیرند (برای کالای مصرفی). «همه‌ی محصولات» = بدون محدودیت.</p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>

                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('warning'), \Nabz\Support\Icons::allowed_html() ); ?>
                                هشدارهای هوشمند به مدیر
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'هشدارهای هوشمند به مدیر' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">مدیر را در حلقه نگه می‌دارد: افت فروش و رها شدن سبد توسط مشتریان پرارزش.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <table class="form-table">
                            <tr>
                                <th>هشدار افت فروش</th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="alert_sales_drop_enabled" value="1" <?php checked( ! empty( $s['alert_sales_drop_enabled'] ) ); ?>>
                                        فعال باشد
                                    </label>
                                    <p class="description">اگر فروش دیروز به‌طور محسوس کمتر از میانگین اخیر باشد، به مدیر پیامک هشدار برود.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="alert_sales_drop_percent">آستانه‌ی افت (٪)</label></th>
                                <td>
                                    <input id="alert_sales_drop_percent" name="alert_sales_drop_percent" type="number" min="1" max="99" value="<?php echo esc_attr( $s['alert_sales_drop_percent'] ); ?>">
                                    <p class="description">افت بیش از این درصد نسبت به میانگین، هشدار ایجاد می‌کند.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="alert_sales_drop_window">بازه‌ی میانگین (روز)</label></th>
                                <td>
                                    <input id="alert_sales_drop_window" name="alert_sales_drop_window" type="number" min="2" value="<?php echo esc_attr( $s['alert_sales_drop_window'] ); ?>">
                                    <p class="description">میانگین فروش چند روز اخیر مبنای مقایسه قرار گیرد.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>هشدار سبد رهاشده‌ی نهنگ</th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="alert_whale_cart_enabled" value="1" <?php checked( ! empty( $s['alert_whale_cart_enabled'] ) ); ?>>
                                        فعال باشد
                                    </label>
                                    <p class="description">وقتی یک مشتری نهنگ (پرارزش) سبد خرید را رها کند، به مدیر اطلاع داده شود.</p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>

                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('groups'), \Nabz\Support\Icons::allowed_html() ); ?>
                                دسته‌بندی مشتریان
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'دسته‌بندی مشتریان' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">شرایط شناسایی مشتریان غیرفعال و وفادار برای ارسال پیامک‌های هدفمند.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <table class="form-table">
                            <tr>
                                <th><label for="inactive_customer_days">مشتری غیرفعال (روز)</label></th>
                                <td>
                                    <input id="inactive_customer_days" name="inactive_customer_days" type="number" min="1" value="<?php echo esc_attr( $s['inactive_customer_days'] ); ?>">
                                    <p class="description">پس از چند روز نخریدن، مشتری در دسته «غیرفعال» قرار می‌گیرد.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="loyal_min_orders">حداقل سفارش برای مشتری وفادار</label></th>
                                <td>
                                    <input id="loyal_min_orders" name="loyal_min_orders" type="number" min="1" value="<?php echo esc_attr( $s['loyal_min_orders'] ); ?>">
                                    <p class="description">حداقل تعداد سفارش لازم برای قرار گرفتن در دسته مشتری وفادار.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="loyal_window_days">بازه زمانی محاسبه وفاداری (روز)</label></th>
                                <td>
                                    <input id="loyal_window_days" name="loyal_window_days" type="number" min="1" value="<?php echo esc_attr( $s['loyal_window_days'] ); ?>">
                                    <p class="description">سفارش‌های ثبت‌شده در این بازه زمانی برای محاسبه وفاداری در نظر گرفته می‌شوند.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="high_views_threshold">آستانه محصول پربازدید</label></th>
                                <td>
                                    <input id="high_views_threshold" name="high_views_threshold" type="number" min="1" value="<?php echo esc_attr( $s['high_views_threshold'] ); ?>">
                                    <p class="description">حداقل تعداد بازدید برای اعلام «محصول پربازدید» به مشتریان.</p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>
                <?php PremiumPreview::close_section( Features::ADVANCED_AUTOMATION ); ?>
                    <div class="ss-card__footer">
                        <button type="submit" class="button button-primary">
                            <?php echo wp_kses( \Nabz\Support\Icons::get('yes'), \Nabz\Support\Icons::allowed_html() ); ?>
                            ذخیره همه تنظیمات
                        </button>
                    </div>
            </form>
            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->
        <?php
    }


}
