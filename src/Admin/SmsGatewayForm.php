<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

use Nabz\Sms\GatewaySettings;
use Nabz\Sms\LocalTemplates;
use Nabz\Product\Features;

final class SmsGatewayForm {
    public static function register(): void { add_action( 'admin_post_nabz_save_sms_gateway', [ self::class, 'save' ] ); }

    public static function save(): void {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'دسترسی کافی ندارید.', '', [ 'response' => 403 ] ); }
        check_admin_referer( 'nabz_save_sms_gateway' );
        if ( ! GatewaySettings::available() ) {
            wp_die( 'اتصال پنل پیامکی شخصی فقط در نبض پریمیوم فعال است.', '', [ 'response' => 403 ] );
        }
        try {
            $input = isset( $_POST['gateway'] ) && is_array( $_POST['gateway'] ) ? wp_unslash( $_POST['gateway'] ) : [];
            GatewaySettings::save( $input );
            $args = [ 'gateway_saved' => 1 ];
        } catch ( \Throwable $e ) { $args = [ 'gateway_error' => $e->getMessage() ]; }
        wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=nabz-messengers#nabz-sms-channel' ) ) );
        exit;
    }

    public static function render(): void {
        if ( ! GatewaySettings::available() ) {
            ?>
            <p>در نسخهٔ رایگان، پیامک و کد ورود از سرویس نبض و اعتبار حساب نبض ارسال می‌شود.</p>
            <p><a class="button button-primary" href="<?php echo esc_url( AccountGate::login_url() ); ?>">اتصال و شارژ حساب نبض</a></p>
            <p class="ss-field__hint">اتصال پنل شخصی ملی‌پیامک، فراز، کاوه‌نگار، SMS.ir و قاصدک فقط در نبض پریمیوم فعال است. تنظیمات قبلی پنل شخصی حفظ می‌شوند و با فعال‌سازی پریمیوم دوباره در دسترس خواهند بود.</p>
            <a class="button" href="<?php echo esc_url( Features::upgrade_url( Features::PERSONAL_SMS_GATEWAYS ) ); ?>" target="_blank" rel="noopener noreferrer">خرید نبض پریمیوم</a>
            <?php
            return;
        }
        $provider = GatewaySettings::provider();
        ?>
        <p class="ss-field__hint">از سرویس نبض یا پنل پیامکی خودتان استفاده کنید. پنل شخصی به حساب یا شارژ کیف پول نبض نیاز ندارد؛ هزینهٔ پیامک از همان پنل کسر می‌شود.</p>
            <form class="nabz-gateway-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'nabz_save_sms_gateway' ); ?>
                <input type="hidden" name="action" value="nabz_save_sms_gateway">
                <div class="nabz-gateway-form__fields">
                    <?php if ( isset( $_GET['gateway_saved'] ) ) : ?>
                        <p role="status">تنظیمات پنل پیامکی ذخیره شد.</p>
                    <?php endif; ?>
                    <?php if ( ! empty( $_GET['gateway_error'] ) ) : ?>
                        <p role="alert"><?php echo esc_html( sanitize_text_field( wp_unslash( $_GET['gateway_error'] ) ) ); ?></p>
                    <?php endif; ?>
                    <p><label for="nabz-sms-provider"><strong>پنل فعال</strong></label></p>
                    <select id="nabz-sms-provider" class="ss-input" name="gateway[provider]">
                        <?php foreach ( [ 'nabz' => 'سرویس نبض' ] + GatewaySettings::providers() as $key => $label ) : ?>
                            <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $provider, $key ); ?>><?php echo esc_html( $label ); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="ss-field__hint">با تعویض پنل، پیام‌های قبلاً صف‌شده از پنل جدید ارسال نمی‌شوند. ابتدا وضعیت صف را بررسی کنید. با انتخاب پنل شخصی، پیام‌های خودکار از همان پنل ارسال می‌شوند؛ پیام‌رسان‌ها به اتصال حساب نبض نیاز دارند.</p>
                    <?php foreach ( GatewaySettings::providers() as $name => $label ) :
                        $profile = GatewaySettings::profile( $name ); ?>
                        <details class="nabz-gateway-profile" <?php echo $provider === $name ? 'open' : ''; ?>>
                            <summary><strong>تنظیمات <?php echo esc_html( $label ); ?></strong><?php echo ! empty( $profile['secret'] ) ? ' — کلید ذخیره شده' : ''; ?></summary>
                            <div class="nabz-gateway-fields">
                                <?php if ( $name === 'melipayamak' ) : ?>
                                    <label>نام کاربری <input class="ss-input" type="text" dir="ltr" autocomplete="off" name="gateway[melipayamak][username]" value="<?php echo esc_attr( $profile['username'] ?? '' ); ?>"></label>
                                <?php endif; ?>
                                <label><?php echo $name === 'melipayamak' ? 'رمز وب‌سرویس / API پنل' : ( $name === 'faraz' ? 'کلید API پنل (Edge)' : 'کلید API پنل' ); ?>
                                    <input class="ss-input" type="password" dir="ltr" autocomplete="new-password" name="gateway[<?php echo esc_attr( $name ); ?>][password]" value="" placeholder="<?php echo empty( $profile['secret'] ) ? 'وارد کنید' : 'برای حفظ کلید قبلی خالی بگذارید'; ?>">
                                </label>
                                <label>شمارهٔ خط ارسال <input class="ss-input" type="text" dir="ltr" autocomplete="off" name="gateway[<?php echo esc_attr( $name ); ?>][sender]" value="<?php echo esc_attr( $profile['sender'] ?? '' ); ?>"></label>
                            </div>
                            <p class="ss-field__hint">رمز و کلید رمزگذاری می‌شوند و دوباره در صفحه نمایش داده نمی‌شوند. پس از تغییر کلیدهای امنیتی وردپرس، کلید پنل را دوباره ذخیره کنید.</p>
                            <details><summary>الگوهای تأییدشده و متن رویدادها</summary>
                                <p>برای کد ورود، الگوی تأییدشده الزامی است. رویدادهای دیگر بدون شناسهٔ الگو، به‌صورت متن از خط شما ارسال می‌شوند. تأیید خط خدماتی و الگوها را در پنل پیامکی خود انجام دهید.</p>
                                <?php if ( $name === 'melipayamak' ) : ?>
                                    <p>متغیرها را به ترتیب جایگاه‌های الگو بنویسید؛ مثلاً <code dir="ltr">otp_code,site_name</code>.</p>
                                <?php elseif ( $name === 'kavenegar' ) : ?>
                                    <p>نام الگوی Lookup را وارد کنید. متغیرهای مجاز: <code dir="ltr">token,token2,token3,token10,token20</code>؛ مثلاً <code dir="ltr">token=otp_code,token10=site_name</code>. هر مقدار حداکثر ۱۰۰ کاراکتر است؛ token، token2 و token3 فاصله نمی‌پذیرند، token10 تا ۵ و token20 تا ۸ فاصله می‌پذیرد.</p>
                                <?php elseif ( $name === 'smsir' ) : ?>
                                    <p>شناسهٔ عددی قالب ارسال سریع SMS.ir را وارد کنید و نام متغیرها را دقیقاً با حروف بزرگ و کوچک پنل بنویسید؛ مثلاً <code dir="ltr">Code=otp_code,Store=site_name</code>.</p>
                                <?php elseif ( $name === 'ghasedak' ) : ?>
                                    <p>نام قالب تأییدشده و نام ورودی‌های آن در وب‌سرویس جدید قاصدک را وارد کنید؛ مثلاً <code dir="ltr">code=otp_code,store=site_name</code>. ارسال الگو از مسیر SendOtpSMS انجام می‌شود.</p>
                                <?php else : ?>
                                    <p>نام متغیر پنل را به متغیر نبض وصل کنید؛ مثلاً <code dir="ltr">code=otp_code,store=site_name</code>.</p>
                                <?php endif; ?>
                                <?php foreach ( LocalTemplates::all() as $type => $spec ) :
                                    $pattern = $profile['patterns'][ $type ] ?? [];
                                    $prefix = 'gateway[' . $name . '][patterns][' . $type . ']'; ?>
                                    <details class="nabz-gateway-pattern">
                                        <summary><?php echo esc_html( $spec['label'] ); ?> <code><?php echo esc_html( $type ); ?></code></summary>
                                        <p class="nabz-gateway-copy"><?php echo nl2br( esc_html( $spec['text'] ) ); ?></p>
                                        <div class="nabz-gateway-fields">
                                            <label><?php echo in_array( $name, [ 'kavenegar', 'ghasedak' ], true ) ? 'نام الگو' : 'شناسهٔ الگو'; ?> <input class="ss-input" type="text" dir="ltr" name="<?php echo esc_attr( $prefix ); ?>[code]" value="<?php echo esc_attr( $pattern['code'] ?? '' ); ?>"></label>
                                            <label>متغیرها <input class="ss-input" type="text" dir="ltr" name="<?php echo esc_attr( $prefix ); ?>[params]" value="<?php echo esc_attr( $pattern['params'] ?? '' ); ?>" placeholder="<?php echo esc_attr( GatewaySettings::default_mapping( $name, $spec['parameters'] ) ); ?>"></label>
                                        </div>
                                        <p class="ss-field__hint">متغیرهای نبض: <code dir="ltr"><?php echo esc_html( implode( ', ', $spec['parameters'] ) ); ?></code></p>
                                    </details>
                                <?php endforeach; ?>
                            </details>
                        </details>
                    <?php endforeach; ?>
                </div>
                <div class="nabz-gateway-form__actions"><button type="submit" class="button button-primary">ذخیرهٔ پنل پیامکی</button></div>
            </form>
        <?php
    }
}
