<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;

use Nabz\Sms\MessageGroups;

/** Shared presentation only; actions and paid data providers stay in the add-on. */
class DeliveryRoutesView {
    public function render( array $data ): void {
        $preview = (bool) ( $data['preview'] ?? false );
        extract( $data, EXTR_SKIP );
        ?>
        <div class="ss-card" id="nbz-message-routes">
            <div class="ss-card__header">
                <div>
                    <h2 class="ss-card__title">مسیر ارسال هر پیام</h2>
                    <p class="ss-card__desc">
                        مسیر هر رویداد را جداگانه تعیین کنید. رویدادهای بدون انتخاب اختصاصی از کانال پیش‌فرض صفحهٔ پیام‌رسان‌ها ارسال می‌شوند.
                    </p>
                </div>
            </div>
            <div class="ss-card__body">
                <?php if ( $preview ) : ?>
                    <p class="description">گزینه‌ها برای مرور تنظیمات نمایش داده می‌شوند؛ وضعیت اتصال و دسترسی واقعی کانال‌ها در پیش‌نمایش بررسی نمی‌شود.</p>
                <?php endif; ?>
                <?php if ( ! $available ) : ?>
                    <div class="notice notice-error inline"><p>
                        وضعیت کانال‌های ارسال از حساب نبض دریافت نشد؛ برای جلوگیری از ذخیرهٔ مسیر اشتباه، این بخش موقتاً غیرفعال است.
                    </p></div>
                <?php elseif ( ! $routable ) : ?>
                    <div class="ss-help">
                        فعلاً پیام‌رسان فعال و مجاز در پلن به این حساب متصل نیست؛ مسیر همهٔ پیام‌ها روی پیامک می‌ماند.
                        برای انتخاب مسیر دیگر، ابتدا یک شماره را در صفحهٔ پیام‌رسان‌ها متصل کنید.
                        <p><a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=nabz-messengers' ) ); ?>">رفتن به پیام‌رسان‌ها</a></p>
                    </div>
                <?php else : ?>
                    <div class="nbz-msgr-route-legend" aria-label="مسیرهای قابل انتخاب">
                        <?php if ( $sms_enabled ) : ?><span class="nbz-msgr-route-legend__sms">SMS</span><b>پیامک</b><?php endif; ?>
                        <?php foreach ( (array) $catalogue['platforms'] as $platform ) :
                            $legend_code = (string) ( $platform['code'] ?? '' );
                            if ( ! in_array( $legend_code, $routable, true ) ) {
                                continue;
                            }
                            ?>
                            <span class="nbz-msgr-route-legend__item">
                                <?php echo \Nabz\Support\MessengerBrands::mark( $legend_code, 18 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                <b><?php echo esc_html( (string) ( $platform['label'] ?? $legend_code ) ); ?></b>
                            </span>
                        <?php endforeach; ?>
                    </div>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'nabz_messenger_routes' ); ?>
                        <input type="hidden" name="action" value="nabz_messenger_save_routes">
                        <?php foreach ( MessageGroups::groups() as $group ) :
                            $route_types = (array) $group['types'];
                            ?>
                            <h3><?php echo esc_html( (string) $group['label'] ); ?></h3>
                            <table class="widefat striped nbz-msgr-route-table">
                                <thead><tr><th>نوع پیام</th><th>مسیر ارسال</th></tr></thead>
                                <tbody>
                                <?php foreach ( $route_types as $type ) :
                                    $effective = (string) ( $routes[ $type ] ?? '' );
                                    $current   = $effective !== '' ? $effective : 'sms'; ?>
                                    <tr>
                                        <td><?php echo esc_html( $labels[ $type ] ?? $type ); ?></td>
                                        <td>
                                            <select name="routes[<?php echo esc_attr( $type ); ?>]">
                                                <?php if ( $sms_enabled ) : ?><option value="sms" <?php selected( $current, 'sms' ); ?>>پیامک (SMS)</option><?php endif; ?>
                                                <?php foreach ( (array) $catalogue['platforms'] as $platform ) :
                                                    $code = (string) ( $platform['code'] ?? '' );
                                                    if ( ! in_array( $code, $routable, true ) ) {
                                                        continue;
                                                    } ?>
                                                    <option value="<?php echo esc_attr( $code ); ?>" <?php selected( $current, $code ); ?>>
                                                        <?php echo esc_html( (string) ( $platform['label'] ?? $code ) ); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        <?php endforeach; ?>
                        <p><button type="submit" class="button button-primary">ذخیرهٔ مسیرهای ارسال</button></p>
                    </form>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }


}
