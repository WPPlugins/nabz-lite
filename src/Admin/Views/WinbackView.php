<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;

use Nabz\Crm\Money;
use Nabz\Crm\Segments;
use Nabz\Support\Icons;

/** Shared presentation only; actions and paid data providers stay in the add-on. */
class WinbackView {
    public function render( array $s, ?array $stats = null ): void {
        $enabled = ! empty( $s['winback_enabled'] );
        // Lite renders the locked settings preview with no live statistics.
        $activation_only = ! $enabled && $stats !== null;
        $segs = (array) ( $s['winback_segments'] ?? [] );
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <div class="nabz-wrap">

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( Icons::get( 'clock' ), Icons::allowed_html() ); ?>
                        اتوماسیون بازگشت مشتری
                        <?php if ( ! $activation_only ) : ?>
                            <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'اتوماسیون بازگشت مشتری' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                        <?php endif; ?>
                    </h1>
                    <?php if ( ! $activation_only ) : ?>
                        <p class="ss-header__subtitle">یک دنباله‌ی خودکار «بساز و فراموش کن» برای بیدار کردن مشتریان غیرفعال: یادآوری نرم → کد تخفیف → آخرین فرصت</p>
                    <?php endif; ?>
                </div>
                <?php if ( ! $activation_only ) : ?>
                    <span class="ss-header__badge"><?php echo $enabled ? 'فعال' : 'غیرفعال'; ?></span>
                <?php endif; ?>
            </div>

            <?php if ( $activation_only ) : ?>
                <div class="ss-stat ss-stat--activation">
                    <div>
                        <p class="ss-stat__label">وضعیت بازگشت مشتری</p>
                        <div class="ss-stat__value">غیرفعال</div>
                    </div>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'nabz_save_winback' ); ?>
                        <input type="hidden" name="action" value="nabz_save_winback">
                        <button type="submit" class="button button-primary" name="activate_winback" value="1">فعال‌سازی بازگشت مشتری</button>
                    </form>
                </div>
            <?php else : ?>
            <?php if ( $stats !== null && ! empty( $_GET['updated'] ) ) : ?>
                <div class="notice notice-success"><p>تنظیمات اتوماسیون ذخیره شد.</p></div>
            <?php endif; ?>

            <!-- ============== پنل وضعیت ============== -->
            <div class="ss-stats nbz-winback-stats">
                <div class="ss-stat">
                    <p class="ss-stat__label">در حال اجرا</p>
                    <div class="ss-stat__value"><?php echo isset( $stats['active'] ) ? esc_html( number_format_i18n( $stats['active'] ) ) : '—'; ?></div>
                </div>
                <div class="ss-stat ss-stat--success">
                    <p class="ss-stat__label">بازگشته (Converted)</p>
                    <div class="ss-stat__value"><?php echo isset( $stats['converted'] ) ? esc_html( number_format_i18n( $stats['converted'] ) ) : '—'; ?></div>
                </div>
                <div class="ss-stat">
                    <p class="ss-stat__label">دنباله تکمیل‌شده</p>
                    <div class="ss-stat__value"><?php echo isset( $stats['completed'] ) ? esc_html( number_format_i18n( $stats['completed'] ) ) : '—'; ?></div>
                </div>
                <div class="ss-stat ss-stat--success">
                    <p class="ss-stat__label">درآمد بازیافته</p>
                    <div class="ss-stat__value" style="font-size:20px;"><?php echo isset( $stats['recovered_revenue'] ) ? esc_html( Money::price( $stats['recovered_revenue'] ) ) : '—'; ?></div>
                    <p class="ss-stat__label" style="margin-top:4px; opacity:.7;"><?php echo isset( $stats['recovered_orders'] ) ? esc_html( number_format_i18n( $stats['recovered_orders'] ) ) . ' سفارش' : 'آمار در دسترس نیست'; ?></p>
                </div>
            </div>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'nabz_save_winback' ); ?>
                <input type="hidden" name="action" value="nabz_save_winback">

                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'megaphone' ), Icons::allowed_html() ); ?> پیکربندی دنباله <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'پیکربندی دنباله بازگشت مشتری' ), \Nabz\Support\HelpLink::allowed_html() ); ?></h2>
                            <p class="ss-card__desc">با فعال‌سازی، هر شب مشتریان سگمنت‌های هدف به‌صورت خودکار وارد دنباله می‌شوند و در صورت خرید، از آن خارج می‌گردند.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <table class="form-table">
                            <tr>
                                <th>وضعیت اتوماسیون</th>
                                <td>
                                    <label>
                                        <input type="checkbox" name="winback_enabled" value="1" <?php checked( $enabled ); ?>>
                                        فعال باشد
                                    </label>
                                    <p class="description">با فعال‌سازی، پیام‌های دنباله‌ی بازگشت (نرم/تخفیف/آخرین فرصت) به‌طور خودکار فعال می‌شوند. متن آن‌ها در «مدیریت پیام‌ها» قابل ویرایش است.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>سگمنت‌های هدف</th>
                                <td>
                                    <?php foreach ( [ 'at_risk', 'dormant', 'one_time' ] as $key ) : ?>
                                        <label style="display:inline-flex; align-items:center; gap:6px; margin-left:16px;">
                                            <input type="checkbox" name="winback_segments[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $segs, true ) ); ?>>
                                            <?php echo esc_html( Segments::label( $key ) ); ?>
                                        </label>
                                    <?php endforeach; ?>
                                    <p class="description">مشتریانی که در این سگمنت‌ها قرار دارند وارد دنباله می‌شوند.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="winback_step_gap_days">فاصله‌ی بین مراحل (روز)</label></th>
                                <td>
                                    <input id="winback_step_gap_days" name="winback_step_gap_days" type="number" min="1" value="<?php echo esc_attr( $s['winback_step_gap_days'] ); ?>">
                                    <p class="description">چند روز بین هر مرحله از دنباله صبر شود.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="winback_discount_percent">درصد تخفیف کد بازگشت</label></th>
                                <td>
                                    <input id="winback_discount_percent" name="winback_discount_percent" type="number" min="1" max="90" value="<?php echo esc_attr( $s['winback_discount_percent'] ); ?>">
                                    <p class="description">درصد کوپن تخفیفی که در مراحل ۲ و ۳ برای هر مشتری ساخته می‌شود.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="winback_cooldown_days">دوره‌ی استراحت (روز)</label></th>
                                <td>
                                    <input id="winback_cooldown_days" name="winback_cooldown_days" type="number" min="1" value="<?php echo esc_attr( $s['winback_cooldown_days'] ); ?>">
                                    <p class="description">پس از پایان دنباله، مشتری تا این مدت دوباره وارد دنباله نمی‌شود.</p>
                                </td>
                            </tr>
                        </table>
                    </div>
                    <div class="ss-card__footer">
                        <button type="submit" class="button button-primary">
                            <?php echo wp_kses( Icons::get( 'yes' ), Icons::allowed_html() ); ?>
                            ذخیره تنظیمات
                        </button>
                    </div>
                </div>
            </form>
            <?php endif; ?>

            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->
        <?php
    }


}
