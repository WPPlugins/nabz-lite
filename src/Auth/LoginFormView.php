<?php
namespace Nabz\Auth;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;

/** Shared login presentation; never registers authentication handlers. */
final class LoginFormView {
    public static function labels(): array {
        return [
            'title'         => Options::get( 'sms_login_brand_title', '' ) ?: get_bloginfo( 'name' ),
            'subtitle'      => Options::get( 'sms_login_brand_subtitle', '' ) ?: 'ورود و ثبت‌نام سریع با شماره موبایل و کد پیامکی',
            'identifier'    => 'ایمیل یا شماره موبایل',
            'identifier_ph' => 'name@example.com یا 09xxxxxxxxx',
            'mobile'        => 'شماره موبایل',
            'mobile_ph'     => '09xxxxxxxxx',
            'password'      => 'رمز عبور',
            'password_ph'   => 'رمز عبور خود را وارد کنید',
            'forgot_password' => 'فراموشی رمز عبور',
            'password_reset_hint' => 'ایمیل حساب را وارد کنید تا لینک بازیابی رمز برای شما ارسال شود.',
            'password_reset_email' => 'ایمیل حساب',
            'password_reset_email_ph' => 'name@example.com',
            'password_reset_submit' => 'ارسال لینک بازیابی',
            'password_reset_back' => 'بازگشت به ورود',
            'password_reset_sent' => 'اگر حسابی با این ایمیل وجود داشته باشد، لینک بازیابی برای شما ارسال می‌شود.',
            'password_reset_invalid_email' => 'ایمیل واردشده معتبر نیست.',
            'otp'           => 'کد تأیید',
            'otp_ph'        => 'کد ۶ رقمی ارسال‌شده',
            'send_otp'      => 'دریافت کد تأیید',
            'otp_help'      => 'کد تأیید برای این شماره پیامک می‌شود. در مرحلهٔ بعد آن را وارد کنید.',
            'login_otp'     => 'ورود با کد پیامکی',
            'login_pwd'     => 'ورود با رمز عبور',
            'continue'      => 'ادامه',
            'verify'        => 'تأیید و ورود',
            'switch_otp'    => 'ورود با کد یکبارمصرف',
            'switch_pwd'    => 'ورود با رمز عبور',
            'resend'        => 'ارسال مجدد کد',
            'register_hint' => 'شماره موبایل شما تأیید شد. اطلاعات زیر اختیاری هستند و می‌توانید مستقیم ثبت‌نام کنید.',
            'profile_hint'  => 'در صورت تمایل اطلاعات ثبت‌نشده حساب را وارد کنید',
            'first_name'    => 'نام',
            'last_name'     => 'نام خانوادگی',
            'email'         => 'ایمیل',
            'complete'      => 'ثبت‌نام و ورود',
            'save_profile'  => 'ذخیره و ورود',
            'required'      => 'این فیلد الزامی است.',
            'invalid_email' => 'ایمیل وارد شده معتبر نیست.',
            'change_mobile' => 'ویرایش شماره',
            'success'       => 'با موفقیت وارد شدید…',
            'sent'          => 'کد تأیید برای شما پیامک شد.',
            'invalid_otp'   => 'کد تأیید نامعتبر یا منقضی است.',
            'invalid_pwd'   => 'ایمیل، شماره موبایل یا رمز عبور صحیح نیست.',
            'invalid_mobile'=> 'شماره موبایل وارد شده معتبر نیست.',
            'disabled'      => 'سرویس ورود پیامکی غیرفعال است.',
            'tab_login'     => 'ورود',
            'tab_register'  => 'ثبت‌نام',
            'switch_to_register' => 'حساب ندارید؟ ثبت‌نام کنید',
            'switch_to_login'    => 'حساب دارید؟ وارد شوید',
            'no_account'     => 'حساب ندارید؟',
            'create_account' => 'ساخت حساب',
            'registration_start_hint' => 'برای ساخت حساب، ابتدا شماره موبایل خود را تأیید کنید.',
            'not_found'     => 'این شماره ثبت‌نشده است. در حال انتقال به فرم ثبت‌نام…',
            'already_registered' => 'این شماره قبلاً ثبت‌نام شده است. وارد شوید.',
            'password_weak' => 'رمز عبور باید حداقل قدرت متوسط داشته باشد.',
            'pw_strength_0' => 'خیلی ضعیف',
            'pw_strength_1' => 'ضعیف',
            'pw_strength_2' => 'متوسط',
            'pw_strength_3' => 'قوی',
            'pw_strength_4' => 'خیلی قوی',
            'send_register_otp' => 'دریافت کد و ادامه ثبت‌نام',
            'pw_required'   => 'رمز عبور را وارد کنید',
            'pw_hint'       => Options::get( 'sms_login_password_strength_enabled', true )
                ? 'اختیاری؛ اگر رمز می‌گذارید، حداقل امتیاز «متوسط» را داشته باشد'
                : 'اختیاری؛ قوی‌سنجی رمز عبور در این فرم غیرفعال است',
            'otp_hint'      => 'کد ارسال‌شده به {mobile} را وارد کنید',
            'not_registered'=> 'این شماره ثبت‌نشده است.',
        ];
    }

    public static function render( string $logo, array $labels, string $method, array $render_fields, array $field_meta, bool $preview = false ): void {
        // OTP-only registration should stay frictionless when no optional
        // email field is enabled. If email is enabled, keep the optional
        // password affordance so customers who want password login can set it.
        $needs_password = $method !== 'otp' || in_array( 'email', $render_fields, true );
        $register_open = true;
        $form_id = wp_unique_id( 'nabz-auth-' );
        ?>
        <div class="nabz-auth" data-method="<?php echo esc_attr( $method ); ?>" data-smart="1" data-needs-password="<?php echo $needs_password ? '1' : '0'; ?>" data-password-strength="<?php echo Options::get( 'sms_login_password_strength_enabled', true ) ? '1' : '0'; ?>">
            <div class="ssl-brand">
                <?php if ( $logo ) : ?>
                    <img class="ssl-brand__logo" src="<?php echo esc_url( $logo ); ?>" alt="">
                <?php else : ?>
                    <div class="ssl-brand__mark">
                        <span class="ssl-brand__letter"><?php echo esc_html( mb_substr( $labels['title'], 0, 1, 'UTF-8' ) ); ?></span>
                    </div>
                <?php endif; ?>
                <div class="ssl-brand__title"><?php echo esc_html( $labels['title'] ); ?></div>
                <p class="ssl-brand__subtitle"><?php echo esc_html( $labels['subtitle'] ); ?></p>
            </div>

            <form class="ssl-form ssl-form--smart" novalidate>

                <!-- مرحله ۱: شماره موبایل (و رمز عبور در حالت password/both) -->
                <div class="ssl-stage" data-stage="mobile">
                    <?php if ( $method === 'both' ) : ?>
                    <div class="ssl-tabs" role="group" aria-label="روش ورود یا ثبت‌نام">
                        <button type="button" class="ssl-tab is-active" data-tab="otp" aria-pressed="true"<?php echo $preview ? ' data-nbz-demo-tab="otp"' : ''; ?>><?php echo esc_html( $labels['login_otp'] ); ?></button>
                        <button type="button" class="ssl-tab" data-tab="password" aria-pressed="false"<?php echo $preview ? ' data-nbz-demo-tab="password"' : ''; ?>><?php echo esc_html( $labels['login_pwd'] ); ?></button>
                    </div>
                    <?php endif; ?>

                    <div class="ssl-field">
                        <label class="ssl-field__label" for="<?php echo esc_attr( $form_id . '-mobile' ); ?>" data-identity-label><?php echo esc_html( $method === 'password' ? $labels['identifier'] : $labels['mobile'] ); ?></label>
                        <input class="ssl-input" id="<?php echo esc_attr( $form_id . '-mobile' ); ?>" type="<?php echo $method === 'password' ? 'text' : 'tel'; ?>" name="mobile" inputmode="<?php echo $method === 'password' ? 'text' : 'tel'; ?>" autocomplete="<?php echo $method === 'password' ? 'username' : 'tel'; ?>" dir="ltr" placeholder="<?php echo esc_attr( $method === 'password' ? $labels['identifier_ph'] : $labels['mobile_ph'] ); ?>" required>
                    </div>

                    <?php if ( $method !== 'otp' ) : ?>
                    <div class="ssl-mode-details">
                        <div class="ssl-field ssl-field--password"<?php echo $method === 'password' ? '' : ' hidden'; ?>>
                            <label class="ssl-field__label" for="<?php echo esc_attr( $form_id . '-password' ); ?>"><?php echo esc_html( $labels['password'] ); ?></label>
                            <input class="ssl-input" id="<?php echo esc_attr( $form_id . '-password' ); ?>" type="password" name="password" autocomplete="current-password" placeholder="<?php echo esc_attr( $labels['password_ph'] ); ?>">
                            <button type="button" class="ssl-link ssl-link--forgot" data-action="forgot-password" aria-controls="<?php echo esc_attr( $form_id . '-password-reset' ); ?>"><?php echo esc_html( $labels['forgot_password'] ); ?></button>
                        </div>
                        <p class="ssl-help ssl-otp-note"<?php echo $method === 'password' ? ' hidden' : ''; ?>><?php echo esc_html( $labels['otp_help'] ); ?></p>
                    </div>
                    <?php endif; ?>

                    <button type="submit" class="ssl-btn ssl-btn--primary" data-action="primary">
                        <span class="ssl-btn__label"><?php echo esc_html( $method === 'password' ? $labels['continue'] : $labels['send_otp'] ); ?></span>
                        <span class="ssl-spinner" aria-hidden="true"></span>
                    </button>
                    <p class="ssl-account-prompt">
                        <span><?php echo esc_html( $labels['no_account'] ); ?></span>
                        <button type="button" class="ssl-link" data-action="register-start"><?php echo esc_html( $labels['create_account'] ); ?></button>
                    </p>
                    <p class="ssl-status" aria-live="polite"></p>
                </div>

                <!-- ساخت حساب با تأیید شماره، بدون خروج از فرم -->
                <div class="ssl-stage" data-stage="registration-start" hidden>
                    <p class="ssl-help"><?php echo esc_html( $labels['registration_start_hint'] ); ?></p>
                    <div class="ssl-field">
                        <label class="ssl-field__label" for="<?php echo esc_attr( $form_id . '-registration-mobile' ); ?>"><?php echo esc_html( $labels['mobile'] ); ?></label>
                        <input class="ssl-input" id="<?php echo esc_attr( $form_id . '-registration-mobile' ); ?>" type="tel" name="registration_mobile" inputmode="tel" autocomplete="tel" dir="ltr" placeholder="<?php echo esc_attr( $labels['mobile_ph'] ); ?>">
                    </div>
                    <button type="submit" class="ssl-btn ssl-btn--primary" data-action="primary">
                        <span class="ssl-btn__label"><?php echo esc_html( $labels['send_register_otp'] ); ?></span>
                        <span class="ssl-spinner" aria-hidden="true"></span>
                    </button>
                    <button type="button" class="ssl-link ssl-link--change" data-action="registration-back"><?php echo esc_html( $labels['password_reset_back'] ); ?></button>
                    <p class="ssl-status" aria-live="polite"></p>
                </div>

                <!-- مرحلهٔ بازیابی رمز عبور با ایمیل -->
                <div class="ssl-stage" id="<?php echo esc_attr( $form_id . '-password-reset' ); ?>" data-stage="password-reset" hidden>
                    <p class="ssl-help" data-password-reset-hint><?php echo esc_html( $labels['password_reset_hint'] ); ?></p>
                    <div class="ssl-field">
                        <label class="ssl-field__label" for="<?php echo esc_attr( $form_id . '-password-reset-email' ); ?>"><?php echo esc_html( $labels['password_reset_email'] ); ?></label>
                        <input class="ssl-input" id="<?php echo esc_attr( $form_id . '-password-reset-email' ); ?>" type="email" name="password_reset_email" autocomplete="email" dir="ltr" placeholder="<?php echo esc_attr( $labels['password_reset_email_ph'] ); ?>">
                    </div>
                    <button type="submit" class="ssl-btn ssl-btn--primary" data-action="primary">
                        <span class="ssl-btn__label"><?php echo esc_html( $labels['password_reset_submit'] ); ?></span>
                        <span class="ssl-spinner" aria-hidden="true"></span>
                    </button>
                    <button type="button" class="ssl-link ssl-link--change" data-action="password-reset-back"><?php echo esc_html( $labels['password_reset_back'] ); ?></button>
                    <p class="ssl-status" aria-live="polite"></p>
                </div>

                <!-- مرحله ۲: کد تأیید -->
                <div class="ssl-stage" data-stage="otp" hidden>
                    <p class="ssl-help" data-otp-hint></p>
                    <div class="ssl-field">
                        <label class="ssl-field__label"><?php echo esc_html( $labels['otp'] ); ?></label>
                        <?php
                        $otp_len = 6;
                        ?>
                        <div class="ssl-otp-boxes" dir="ltr" data-otp-boxes>
                            <?php for ( $i = 0; $i < $otp_len; $i++ ) : ?>
                            <input class="ssl-otp-box" type="text" inputmode="numeric" maxlength="<?php echo $i === 0 ? '6' : '1'; ?>" autocomplete="<?php echo $i === 0 ? 'one-time-code' : 'off'; ?>">
                            <?php endfor; ?>
                        </div>
                        <input type="hidden" name="code">
                        <button type="button" class="ssl-link ssl-link--resend" data-action="resend"><?php echo esc_html( $labels['resend'] ); ?></button>
                    </div>
                    <button type="submit" class="ssl-btn ssl-btn--primary" data-action="primary">
                        <span class="ssl-btn__label"><?php echo esc_html( $labels['verify'] ); ?></span>
                        <span class="ssl-spinner" aria-hidden="true"></span>
                    </button>
                    <button type="button" class="ssl-link ssl-link--change" data-action="change-mobile"><?php echo esc_html( $labels['change_mobile'] ); ?></button>
                    <p class="ssl-status" aria-live="polite"></p>
                </div>

                <?php if ( $register_open ) : ?>
                <!-- مرحله ۳: تکمیل اطلاعات کاربر جدید یا فیلدهای خالی کاربر موجود -->
            <div class="ssl-stage" data-stage="register" hidden>
                    <p class="ssl-help" data-completion-hint><?php echo esc_html( $labels['register_hint'] ); ?></p>
                    <?php foreach ( $render_fields as $rf ) :
                        if ( ! isset( $field_meta[ $rf ] ) ) continue;
                        $m = $field_meta[ $rf ];
                    ?>
                        <div class="ssl-field" data-profile-field="<?php echo esc_attr( $rf ); ?>">
                            <label class="ssl-field__label" for="<?php echo esc_attr( $form_id . '-reg-' . $rf ); ?>"><?php echo esc_html( $m['label'] ); ?><?php if ( ! empty( $m['required'] ) ) : ?> <span class="ssl-field__required" aria-hidden="true">*</span><span class="screen-reader-text"> (الزامی)</span><?php endif; ?></label>
                            <?php if ( $m['type'] === 'select' ) : ?>
                                <select class="ssl-input" id="<?php echo esc_attr( $form_id . '-reg-' . $rf ); ?>" name="reg_<?php echo esc_attr( $rf ); ?>"<?php echo ! empty( $m['required'] ) ? ' required aria-required="true"' : ''; ?>>
                                    <option value="">انتخاب کنید</option>
                                    <?php foreach ( (array) $m['options'] as $option ) : ?>
                                        <option value="<?php echo esc_attr( (string) $option ); ?>"><?php echo esc_html( (string) $option ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php else : ?>
                                <input class="ssl-input" id="<?php echo esc_attr( $form_id . '-reg-' . $rf ); ?>" type="<?php echo esc_attr( $m['type'] ); ?>" name="reg_<?php echo esc_attr( $rf ); ?>" autocomplete="<?php echo esc_attr( $m['autocomplete'] ); ?>"<?php echo ! empty( $m['required'] ) ? ' required aria-required="true"' : ''; ?>>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <?php if ( $needs_password ) : ?>
                        <div class="ssl-field ssl-field--reg-password" data-register-password>
                            <label class="ssl-field__label" for="<?php echo esc_attr( $form_id . '-reg-password' ); ?>"><?php echo esc_html( $labels['password'] ); ?> <span class="ssl-field__optional">(اختیاری)</span></label>
                            <input class="ssl-input" id="<?php echo esc_attr( $form_id . '-reg-password' ); ?>" type="password" name="reg_password" autocomplete="new-password" minlength="8">
                            <div class="ssl-strength" hidden>
                                <div class="ssl-strength__bar"><span class="ssl-strength__fill" style="width:0%"></span></div>
                                <p class="ssl-strength__text"></p>
                            </div>
                            <p class="ssl-field__hint"><?php echo esc_html( $labels['pw_hint'] ); ?></p>
                        </div>
                    <?php endif; ?>
                    <button type="submit" class="ssl-btn ssl-btn--primary" data-action="primary">
                        <span class="ssl-btn__label" data-completion-label><?php echo esc_html( $labels['complete'] ); ?></span>
                        <span class="ssl-spinner" aria-hidden="true"></span>
                    </button>
                    <p class="ssl-status" aria-live="polite"></p>
                </div>
                <?php endif; ?>

            </form>
        </div>
        <?php
    }
}
