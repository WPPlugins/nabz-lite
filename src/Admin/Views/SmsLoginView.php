<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;


/** Shared presentation only; actions and paid data providers stay in the add-on. */
class SmsLoginView {
    private function field_labels(): array {
        return [
            'first_name' => 'نام',
            'last_name'  => 'نام خانوادگی',
            'email'      => 'ایمیل',
        ];
    }

    /** @param int|string $index */
    private function render_custom_field_row( $index, array $field ): void {
        $name    = 'sms_login_custom_fields[' . $index . ']';
        $options = implode( "\n", array_map( 'strval', (array) ( $field['options'] ?? [] ) ) );
        $required = ! empty( $field['required'] );
        ?>
        <div class="nbz-custom-field-row" data-nbz-custom-field-row>
            <div class="nbz-custom-field-row__copy">
                <strong data-nbz-custom-summary-label><?php echo esc_html( (string) ( $field['label'] ?? '' ) ); ?></strong>
                <span><code dir="auto" data-nbz-custom-summary-key><?php echo esc_html( (string) ( $field['key'] ?? '' ) ); ?></code> · <b data-nbz-custom-summary-count><?php echo esc_html( number_format_i18n( count( (array) ( $field['options'] ?? [] ) ) ) ); ?></b> گزینه · <b class="nbz-custom-field-row__requirement<?php echo $required ? ' is-required' : ''; ?>" data-nbz-custom-summary-required><?php echo $required ? 'اجباری' : 'اختیاری'; ?></b></span>
            </div>
            <div class="nbz-custom-field-row__actions">
                <button type="button" class="nbz-custom-icon-btn" data-nbz-custom-field-edit aria-label="ویرایش فیلد" title="ویرایش فیلد"><?php echo wp_kses( \Nabz\Support\Icons::get( 'edit' ), \Nabz\Support\Icons::allowed_html() ); ?></button>
                <button type="button" class="nbz-custom-icon-btn nbz-custom-icon-btn--danger" data-nbz-custom-field-remove data-nbz-confirm="این فیلد سفارشی از فرم ثبت‌نام حذف شود؟" data-nbz-confirm-title="حذف فیلد سفارشی" data-nbz-confirm-button="حذف فیلد" data-nbz-confirm-danger="true" aria-label="حذف فیلد" title="حذف فیلد"><?php echo wp_kses( \Nabz\Support\Icons::get( 'trash' ), \Nabz\Support\Icons::allowed_html() ); ?></button>
            </div>
            <input type="hidden" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( (string) ( $field['label'] ?? '' ) ); ?>" data-nbz-custom-value="label">
            <input type="hidden" name="<?php echo esc_attr( $name ); ?>[key]" value="<?php echo esc_attr( (string) ( $field['key'] ?? '' ) ); ?>" data-nbz-custom-value="key">
            <input type="hidden" name="<?php echo esc_attr( $name ); ?>[required]" value="<?php echo $required ? '1' : '0'; ?>" data-nbz-custom-value="required">
            <textarea hidden name="<?php echo esc_attr( $name ); ?>[options]" data-nbz-custom-value="options"><?php echo esc_textarea( $options ); ?></textarea>
        </div>
        <?php
    }

    /** Return a verified Media Library image URL, including SVG when enabled in WordPress. */
    public function attachment_image_url( int $attachment_id ): string {
        if ( $attachment_id < 1 || get_post_type( $attachment_id ) !== 'attachment' ) {
            return '';
        }
        $mime = (string) get_post_mime_type( $attachment_id );
        if ( strpos( $mime, 'image/' ) !== 0 ) {
            return '';
        }
        $url = wp_get_attachment_url( $attachment_id );
        return is_string( $url ) ? esc_url_raw( $url ) : '';
    }

    /** Resolve the attachment-backed setting while retaining legacy URL values. */
    private function image_setting( array $settings, string $url_key, string $id_key ): array {
        $url = esc_url_raw( (string) ( $settings[ $url_key ] ?? '' ) );
        $id  = absint( $settings[ $id_key ] ?? 0 );
        if ( $id < 1 && $url !== '' ) {
            $id = attachment_url_to_postid( $url );
        }
        $attachment_url = $this->attachment_image_url( $id );
        if ( $attachment_url !== '' ) {
            $url = $attachment_url;
        }
        return [ $url, $id ];
    }

    /**
     * Render a native WordPress media picker. The URL input remains hidden for
     * compatibility with the existing preview/runtime contract.
     */
    private function render_media_picker(
        string $url_name,
        string $id_name,
        string $url,
        int $attachment_id,
        string $title,
        string $description,
        ?string $default_url = null
    ): void {
        $path     = (string) wp_parse_url( $url, PHP_URL_PATH );
        $filename = $path !== '' ? wp_basename( $path ) : '';
        $preview_url = $url !== '' ? $url : ( $default_url ?? '' );
        $default_label = 'لوگوی پیش‌فرض سایت';
        $remove_label = $default_url !== null ? 'بازگشت به لوگوی سایت' : 'حذف تصویر';
        $confirmation = $default_url !== null
            ? 'لوگوی انتخابی کنار گذاشته شود و لوگوی سایت به‌صورت خودکار نمایش داده شود؟ فایل در کتابخانهٔ رسانه باقی می‌ماند.'
            : 'این تصویر از تنظیمات ورود حذف شود؟ فایل در کتابخانهٔ رسانه باقی می‌ماند.';
        ?>
        <div
            class="nbz-media-picker<?php echo $preview_url !== '' ? ' has-image' : ''; ?>"
            data-nbz-media-field
            data-media-title="<?php echo esc_attr( $title ); ?>"
            data-media-button="انتخاب این تصویر"
            <?php if ( $default_url !== null ) : ?>
                data-nbz-media-default-url="<?php echo esc_url( $default_url ); ?>"
                data-nbz-media-default-label="<?php echo esc_attr( $default_label ); ?>"
            <?php endif; ?>
        >
            <input type="hidden" id="<?php echo esc_attr( $url_name ); ?>" name="<?php echo esc_attr( $url_name ); ?>" value="<?php echo esc_attr( $url ); ?>" data-nbz-media-url>
            <input type="hidden" name="<?php echo esc_attr( $id_name ); ?>" value="<?php echo esc_attr( $attachment_id ); ?>" data-nbz-media-id>

            <div class="nbz-media-picker__preview" data-nbz-media-preview aria-hidden="true">
                <img<?php echo $preview_url !== '' ? ' src="' . esc_url( $preview_url ) . '"' : ''; ?> alt="" data-nbz-media-image>
                <span data-nbz-media-placeholder>تصویری انتخاب نشده</span>
            </div>
            <div class="nbz-media-picker__content">
                <strong data-nbz-media-name><?php echo esc_html( $filename !== '' ? $filename : ( $preview_url !== '' ? $default_label : 'انتخاب از رسانه‌های وردپرس' ) ); ?></strong>
                <span>فایل را از کتابخانه انتخاب کنید یا همان‌جا بارگذاری کنید.</span>
                <div class="nbz-media-picker__actions">
                    <button type="button" class="button nbz-media-picker__select" data-nbz-media-select>انتخاب فایل</button>
                    <button type="button" class="button nbz-media-picker__remove" data-nbz-media-remove data-nbz-confirm="<?php echo esc_attr( $confirmation ); ?>" data-nbz-confirm-title="<?php echo esc_attr( $remove_label ); ?>" data-nbz-confirm-button="<?php echo esc_attr( $remove_label ); ?>" data-nbz-confirm-danger="true" <?php disabled( $url === '' ); ?>><?php echo esc_html( $remove_label ); ?></button>
                </div>
            </div>
        </div>
        <p class="description"><?php echo esc_html( $description ); ?></p>
        <?php
    }

    public function render( array $s, array $reg_flds, array $custom_flds, string $login_url, bool $preview = false ): void {
        $on = ! empty( $s['sms_login_enabled'] );
        $show_settings = $on || $preview;
        ?>
        <div class="wrap">

            <hr class="wp-header-end">

            <div class="nabz-wrap">

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get('smartphone'), \Nabz\Support\Icons::allowed_html() ); ?>
                        ورود با پیامک (OTP)
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'ورود با پیامک' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h1>
                    <?php if ( $show_settings ) : ?>
                        <p class="ss-header__subtitle">شخصی‌سازی کامل تجربه ورود کاربران: روش احراز، حالت نمایش، برند و فیلدها</p>
                    <?php endif; ?>
                </div>
                <?php if ( $show_settings ) : ?>
                    <span class="ss-header__badge"><?php echo $preview ? 'پیش‌نمایش پریمیوم' : 'سرویس فعال است'; ?></span>
                <?php endif; ?>
            </div>

            <?php if ( ! $show_settings ) : ?>
                <div class="ss-stat ss-stat--activation">
                    <div>
                        <p class="ss-stat__label">وضعیت ورود با پیامک</p>
                        <div class="ss-stat__value">غیرفعال</div>
                    </div>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'nabz_save_login' ); ?>
                        <input type="hidden" name="action" value="nabz_save_login">
                        <input type="hidden" name="activate_sms_login" value="1">
                        <button type="submit" class="button button-primary">فعال‌سازی ورود با پیامک</button>
                    </form>
                </div>
            <?php else :
                $password_strength = ! empty( $s['sms_login_password_strength_enabled'] );
                $method    = (string) ( $s['sms_login_auth_method']  ?? 'otp' );
                $display   = (string) ( $s['sms_login_display_mode'] ?? 'popup' );
                $display   = in_array( $display, [ 'page', 'popup' ], true ) ? $display : 'popup';
                $layout    = (string) ( $s['sms_login_layout']       ?? 'card' );
                $unique    = ! empty( $s['sms_login_unique_phone'] );
                $username_src  = (string) ( $s['sms_login_username_source'] ?? 'phone' );
                $login_flds= (array) ( $s['sms_login_login_fields']    ?? [] );
                $otp_len   = 4;
                $accent    = (string) ( $s['sms_login_accent_color']   ?? '#0a0a0a' );
                [ $custom_logo, $logo_id ] = $this->image_setting( $s, 'sms_login_logo_url', 'sms_login_logo_id' );
                $default_logo = \Nabz\Support\LoginLogo::site_url();
                $logo = \Nabz\Support\LoginLogo::url( $s );
                [ $bg, $bg_id ]     = $this->image_setting( $s, 'sms_login_bg_image_url', 'sms_login_bg_image_id' );
                $title     = (string) ( $s['sms_login_brand_title']    ?? '' );
                $subtitle  = (string) ( $s['sms_login_brand_subtitle'] ?? '' );
                $slug      = (string) ( $s['sms_login_page_slug']      ?? 'login' );
                $cta_on    = ! empty( $s['product_login_cta_enabled'] );
                $cta_pos   = (string) ( $s['product_login_cta_position'] ?? 'right' );
                $cta_icon  = (string) ( $s['product_login_cta_icon']     ?? 'tag' );
                $cta_disc  = (int)    ( $s['product_login_cta_discount'] ?? 10 );
                $cta_text  = (string) ( $s['product_login_cta_text']     ?? '' );
                $cta_btn   = (string) ( $s['product_login_cta_button']   ?? '' );
                $field_lbl = $this->field_labels();
            ?>

            <?php if ( ! empty( $_GET['updated'] ) ) : ?>
                <div class="notice notice-success"><p>تنظیمات ورود پیامکی با موفقیت ذخیره شد.</p></div>
            <?php endif; ?>

            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'nabz_save_login' ); ?>
                <input type="hidden" name="action" value="nabz_save_login">

                <div class="ss-tabs-wrap nbz-page-tabs">
                    <div class="ss-tabs" role="tablist">
                        <button type="button" class="ss-tab is-active" data-tab-target="login" role="tab" aria-selected="true">
                            <?php echo wp_kses( \Nabz\Support\Icons::get('smartphone'), \Nabz\Support\Icons::allowed_html() ); ?>
                            تنظیمات ورود
                        </button>
                        <button type="button" class="ss-tab" data-tab-target="cta" role="tab" aria-selected="false">
                            <?php echo wp_kses( \Nabz\Support\Icons::get('tag'), \Nabz\Support\Icons::allowed_html() ); ?>
                            ترغیب به ورود
                        </button>
                        <button type="button" class="ss-tab" data-tab-target="checkout" role="tab" aria-selected="false">
                            <?php echo wp_kses( \Nabz\Support\Icons::get('cart'), \Nabz\Support\Icons::allowed_html() ); ?>
                            ورود در پرداخت
                        </button>
                    </div>

                    <div class="ss-tab-panel is-active" data-tab-panel="login" role="tabpanel">

                <!-- ============== کارت کلی ============== -->
                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('admin-users'), \Nabz\Support\Icons::allowed_html() ); ?>
                                وضعیت کلی سرویس
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'وضعیت کلی سرویس ورود پیامکی' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">فعال‌سازی سرویس ورود با موبایل و رفتار ثبت‌نام کاربران جدید.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <table class="form-table">
                            <tr>
                                <th>فعال‌سازی ورود با پیامک</th>
                                <td>
                                    <label class="ss-switch">
                                        <input type="checkbox" name="sms_login_enabled" value="1" data-switch-label-on="فعال" data-switch-label-off="غیرفعال"<?php if ( ! $preview ) : ?> aria-describedby="nbz-otp-credit-help"<?php endif; ?> <?php checked( $on ); ?>>
                                        <span class="ss-switch__label" aria-live="polite"><?php echo $on ? 'فعال' : 'غیرفعال'; ?></span>
                                    </label>
                                    <?php if ( ! $preview ) : ?>
                                        <p class="description" id="nbz-otp-credit-help">
                                            ارسال کد ورود به مشتری به اعتبار پیامک نبض نیاز دارد. اگر اعتبار کافی نباشد، کد ارسال نمی‌شود.
                                            <a href="<?php echo esc_url( admin_url( 'admin.php?page=nabz#nabz-message-credit' ) ); ?>">بررسی و شارژ اعتبار</a>
                                        </p>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr>
                                <th>یک حساب به ازای هر شماره</th>
                                <td>
                                    <label class="ss-switch">
                                        <input type="checkbox" name="sms_login_unique_phone" value="1" data-switch-label-on="الزامی" data-switch-label-off="اختیاری" <?php checked( $unique ); ?>>
                                        <span class="ss-switch__label" aria-live="polite"><?php echo $unique ? 'الزامی' : 'اختیاری'; ?></span>
                                    </label>
                                    <p class="description">شماره موبایل به‌عنوان شناسه یکتا برای جست‌وجوی کاربر استفاده می‌شود.</p>
                                </td>
                            </tr>
                        </table>

                        <hr style="margin:8px 0 14px;border:none;border-top:1px solid var(--ss-border)">
                        <p class="description">ساختار پیامک OTP به‌صورت متمرکز توسط سرور نبض مدیریت می‌شود؛ افزونه فقط کد یکبارمصرف را ارسال می‌کند.</p>
                    </div>
                </div>

                <!-- ============== روش احراز هویت ============== -->
                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('lock'), \Nabz\Support\Icons::allowed_html() ); ?>
                                روش احراز هویت
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'روش احراز هویت' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">روش ورود را انتخاب کنید. ثبت‌نام جدید با تأیید موبایل انجام می‌شود و ایمیل و رمز عبور اختیاری‌اند.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <div class="ss-grid-2">
                            <label class="ss-card ss-pick" style="margin:0; padding:16px; cursor:pointer; <?php echo $method === 'otp' ? 'border-color:#0a0a0a;' : ''; ?>">
                                <input type="radio" name="sms_login_auth_method" value="otp" <?php checked( $method, 'otp' ); ?> class="ss-pick__choice">
                                <button type="button" class="ss-pick__preview" data-ss-preview="auth-otp" title="پیش‌نمایش" aria-label="پیش‌نمایش"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                <strong>فقط کد یکبارمصرف (OTP)</strong>
                                <p class="description" style="margin:6px 0 0">کاربر شماره موبایل خود را وارد می‌کند و با کد پیامکی وارد می‌شود.</p>
                            </label>
                            <label class="ss-card ss-pick" style="margin:0; padding:16px; cursor:pointer; <?php echo $method === 'password' ? 'border-color:#0a0a0a;' : ''; ?>">
                                <input type="radio" name="sms_login_auth_method" value="password" <?php checked( $method, 'password' ); ?> class="ss-pick__choice">
                                <button type="button" class="ss-pick__preview" data-ss-preview="auth-password" title="پیش‌نمایش" aria-label="پیش‌نمایش"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                <strong>فقط رمز عبور</strong>
                                <p class="description" style="margin:6px 0 0">ورود با ایمیل یا شماره موبایل و رمز عبور؛ ثبت‌نام با تأیید پیامکی موبایل.</p>
                            </label>
                            <label class="ss-card ss-pick" style="margin:0; padding:16px; cursor:pointer; <?php echo $method === 'both' ? 'border-color:#0a0a0a;' : ''; ?>">
                                <input type="radio" name="sms_login_auth_method" value="both" <?php checked( $method, 'both' ); ?> class="ss-pick__choice">
                                <button type="button" class="ss-pick__preview" data-ss-preview="auth-both" title="پیش‌نمایش" aria-label="پیش‌نمایش"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                <strong>هر دو روش (پیشنهادی)</strong>
                                <p class="description" style="margin:6px 0 0">ورود با کد پیامکی یا ایمیل/موبایل و رمز عبور.</p>
                            </label>
                        </div>
                    </div>
                </div>

                <!-- ============== حالت نمایش فرم ============== -->
                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('layout'), \Nabz\Support\Icons::allowed_html() ); ?>
                                حالت نمایش فرم لاگین
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'حالت نمایش فرم لاگین' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">انتخاب کنید فرم ورود اصلی چطور به کاربر نمایش داده شود.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <div class="ss-grid-2">
                            <label class="ss-card ss-pick" style="margin:0; padding:16px; cursor:pointer; <?php echo $display === 'popup' ? 'border-color:#0a0a0a;' : ''; ?>">
                                <input type="radio" name="sms_login_display_mode" value="popup" <?php checked( $display, 'popup' ); ?> class="ss-pick__choice">
                                <button type="button" class="ss-pick__preview" data-ss-preview="display-popup" title="پیش‌نمایش" aria-label="پیش‌نمایش"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                <strong>مدال (پنجره)</strong>
                                <p class="description" style="margin:6px 0 0">مودال زیبا روی هر صفحه. کلیک روی «حساب کاربری» ووکامرس مودال را باز می‌کند.</p>
                            </label>
                            <label class="ss-card ss-pick" style="margin:0; padding:16px; cursor:pointer; <?php echo $display === 'page' ? 'border-color:#0a0a0a;' : ''; ?>">
                                <input type="radio" name="sms_login_display_mode" value="page" <?php checked( $display, 'page' ); ?> class="ss-pick__choice">
                                <button type="button" class="ss-pick__preview" data-ss-preview="display-page" title="پیش‌نمایش" aria-label="پیش‌نمایش"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                <strong>صفحه اختصاصی</strong>
                                <p class="description" style="margin:6px 0 0">صفحه کامل با آدرس <code dir="ltr"><?php echo esc_html( $login_url ); ?></code>. کلیک روی «حساب کاربری» به این صفحه هدایت می‌شود.</p>
                            </label>
                        </div>

                        <table class="form-table">
                            <tr class="nbz-slug-row" data-show-when-display="page"<?php echo ! $preview && $display !== 'page' ? ' style="display:none"' : ''; ?>>
                                <th><label for="sms_login_page_slug">اسلاگ صفحه ورود</label></th>
                                <td>
                                    <input id="sms_login_page_slug" type="text" name="sms_login_page_slug" dir="ltr" value="<?php echo esc_attr( $slug ); ?>" placeholder="login">
                                    <p class="description">پس از تغییر، یکبار به <a href="<?php echo esc_url( admin_url( 'options-permalink.php' ) ); ?>">تنظیمات پیوندهای یکتا</a> مراجعه کنید.</p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>

                <!-- ============== فیلدهای ورود و ثبت‌نام ============== -->
                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('feedback'), \Nabz\Support\Icons::allowed_html() ); ?>
                                فیلدهای ثبت‌نام
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'فیلدهای ثبت‌نام' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">موبایل و تأیید پیامکی برای حساب جدید الزامی‌اند؛ ایمیل، رمز عبور و اطلاعات تکمیلی اختیاری هستند.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <div class="nbz-custom-fields" data-nbz-custom-fields>
                        <div class="ss-grid-2 nbz-register-fields-grid">
                            <?php foreach ( $field_lbl as $key => $lbl ) : ?>
                                <label class="ss-msg-item" style="display:flex; align-items:center; justify-content:space-between; cursor:pointer; margin:0;">
                                    <div>
                                        <strong><?php echo esc_html( $lbl ); ?></strong>
                                        <code style="margin-top:4px; display:inline-block"><?php echo esc_html( $key ); ?></code>
                                    </div>
                                    <span class="ss-switch">
                                        <input type="checkbox" name="sms_login_register_fields[]" value="<?php echo esc_attr( $key ); ?>" data-switch-label-on="فعال" data-switch-label-off="غیرفعال" <?php checked( in_array( $key, $reg_flds, true ) ); ?>>
                                        <span class="ss-switch__label" aria-live="polite"><?php echo in_array( $key, $reg_flds, true ) ? 'فعال' : 'غیرفعال'; ?></span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                            <button type="button" class="nbz-custom-add-card" data-nbz-custom-field-add aria-label="ساخت فیلد سفارشی">
                                <span class="nbz-custom-add-card__icon"><?php echo wp_kses( \Nabz\Support\Icons::get( 'plus' ), \Nabz\Support\Icons::allowed_html() ); ?></span>
                                <strong>سفارشی</strong>
                            </button>
                        </div>
                        <p class="description" style="margin-top:14px">فقط موبایل و تأیید پیامکی لازم است. هر فیلد فعال‌شده در فرم نمایش داده می‌شود و می‌تواند خالی بماند، مگر فیلد سفارشی‌ای که خودتان اجباری کرده باشید.</p>

                        <table class="form-table" style="margin-top:14px">
                            <tr>
                                <th>قوی‌سنجی رمز عبور</th>
                                <td>
                                    <label class="ss-switch">
                                        <input type="checkbox" name="sms_login_password_strength_enabled" value="1" data-switch-label-on="فعال" data-switch-label-off="غیرفعال" <?php checked( $password_strength ); ?>>
                                        <span class="ss-switch__label" aria-live="polite"><?php echo $password_strength ? 'فعال' : 'غیرفعال'; ?></span>
                                    </label>
                                    <p class="description">در حالت فعال، رمزهای با امتیاز «متوسط» یا بالاتر پذیرفته می‌شوند. با خاموش‌کردن آن، برای رمز اختیاری این فرم بررسی قدرت انجام نمی‌شود.</p>
                                </td>
                            </tr>
                        </table>

                            <div class="nbz-custom-fields__saved" data-nbz-custom-fields-saved<?php echo $custom_flds ? '' : ' hidden'; ?>>
                                <div class="nbz-custom-fields__saved-head">
                                    <strong>فیلدهای سفارشی ساخته‌شده</strong>
                                    <span>برای ویرایش یا حذف از آیکون‌های هر فیلد استفاده کنید.</span>
                                </div>
                            <div class="nbz-custom-fields__list" data-nbz-custom-field-list>
                                <?php foreach ( $custom_flds as $i => $custom_field ) : ?>
                                    <?php $this->render_custom_field_row( (int) $i, $custom_field ); ?>
                                <?php endforeach; ?>
                            </div>
                            </div>
                            <template data-nbz-custom-field-template>
                                <?php $this->render_custom_field_row( '__INDEX__', [ 'key' => '', 'label' => '', 'options' => [], 'required' => false ] ); ?>
                            </template>

                            <div class="nbz-custom-modal" data-nbz-custom-modal<?php echo $preview ? ' data-nbz-preview-fields' : ' hidden'; ?>>
                                <div class="nbz-custom-modal__backdrop" data-nbz-custom-modal-close></div>
                                <section class="nbz-custom-modal__dialog" role="<?php echo $preview ? 'group' : 'dialog'; ?>"<?php echo $preview ? '' : ' aria-modal="true"'; ?> aria-labelledby="nbz-custom-modal-title">
                                    <header class="nbz-custom-modal__header">
                                        <div>
                                            <h3 id="nbz-custom-modal-title" data-nbz-custom-modal-title>ساخت فیلد سفارشی</h3>
                                            <p>یک فیلد انتخابی ساده برای دسته‌بندی مشتریان بسازید.</p>
                                        </div>
                                        <button type="button" class="nbz-custom-modal__close" data-nbz-custom-modal-close aria-label="بستن">×</button>
                                    </header>
                                    <div class="nbz-custom-modal__body">
                                        <div class="nbz-custom-modal__grid">
                                            <label class="nbz-custom-modal__field">
                                                <span>عنوان فیلد</span>
                                                <input type="text" data-nbz-custom-modal-label placeholder="مثلاً عنوان شغلی" maxlength="60">
                                            </label>
                                            <label class="nbz-custom-modal__field">
                                                <span>کلید ذخیره‌سازی</span>
                                                <input type="text" dir="auto" data-nbz-custom-modal-key placeholder="job_line" maxlength="64">
                                                <small>اگر Digits دارید، Meta Key همان فیلد را عیناً وارد کنید؛ تغییر کلید داده‌های قبلی را منتقل نمی‌کند.</small>
                                            </label>
                                        </div>
                                        <fieldset class="nbz-custom-requirement">
                                            <legend>وضعیت تکمیل فیلد</legend>
                                            <div class="nbz-custom-requirement__options">
                                                <label>
                                                    <input type="radio" name="nabz_custom_requirement" value="0" data-nbz-custom-modal-required checked>
                                                    <span><strong>اختیاری</strong><small>کاربر می‌تواند بدون انتخاب این فیلد ثبت‌نام کند.</small></span>
                                                </label>
                                                <label>
                                                    <input type="radio" name="nabz_custom_requirement" value="1" data-nbz-custom-modal-required>
                                                    <span><strong>اجباری</strong><small>تا زمانی که گزینه‌ای انتخاب نشود ثبت‌نام انجام نمی‌شود.</small></span>
                                                </label>
                                            </div>
                                        </fieldset>

                                        <div class="nbz-custom-meta-import" data-nbz-custom-meta-import>
                                            <div class="nbz-custom-meta-import__head">
                                                <div>
                                                    <strong>ایمپورت از مقادیر موجود Meta</strong>
                                                    <span>مقادیر یکتای همین Meta Key را پیدا و موارد دلخواه را انتخاب کنید.</span>
                                                </div>
                                                <button type="button" class="button" data-nbz-custom-meta-refresh disabled>جست‌وجوی دوباره</button>
                                            </div>
                                            <div class="nbz-custom-meta-import__status" data-nbz-custom-meta-status aria-live="polite">
                                                ابتدا Meta Key را وارد کنید تا مقادیر ذخیره‌شده نمایش داده شوند.
                                            </div>
                                            <div class="nbz-custom-meta-import__list" data-nbz-custom-meta-list hidden></div>
                                            <div class="nbz-custom-meta-import__actions" data-nbz-custom-meta-actions hidden>
                                                <span data-nbz-custom-meta-selected>موردی انتخاب نشده است.</span>
                                                <button type="button" class="button button-primary" data-nbz-custom-meta-import disabled>ایمپورت انتخاب‌شده‌ها</button>
                                            </div>
                                        </div>

                                        <div class="nbz-custom-options-editor">
                                            <label for="nbz-custom-option-input">افزودن دستی گزینه</label>
                                            <div class="nbz-custom-options-editor__input">
                                                <input id="nbz-custom-option-input" type="text" data-nbz-custom-option-input placeholder="گزینه را بنویسید و Enter بزنید" maxlength="100">
                                                <button type="button" data-nbz-custom-option-add>افزودن</button>
                                            </div>
                                            <p>هر گزینه را جداگانه وارد کنید؛ گزینه‌های ثبت‌شده پایین نمایش داده می‌شوند.</p>
                                            <div class="nbz-custom-options-list" data-nbz-custom-options-list></div>
                                            <div class="nbz-custom-options-empty" data-nbz-custom-options-empty>هنوز گزینه‌ای ثبت نشده است.</div>
                                        </div>
                                        <p class="nbz-custom-modal__error" data-nbz-custom-modal-error role="alert" hidden></p>
                                    </div>
                                    <footer class="nbz-custom-modal__footer">
                                        <button type="button" class="button" data-nbz-custom-modal-close>انصراف</button>
                                        <button type="button" class="button button-primary" data-nbz-custom-modal-save>ذخیره فیلد</button>
                                    </footer>
                                </section>
                            </div>
                        </div>

                        <?php
                        $username_opts = [
                            'phone' => [ 'label' => 'شماره موبایل', 'hint' => 'همیشه در دسترس و شناسه اصلی حساب', 'requires' => [] ],
                            'email' => [ 'label' => 'ایمیل', 'hint' => 'در صورت خالی‌بودن به شماره موبایل برمی‌گردد', 'requires' => ['email'] ],
                        ];
                        $active_src = isset( $username_opts[ $username_src ] ) ? $username_src : 'phone';
                        $sel_opt    = $username_opts[ $active_src ];
                        ?>
                        <table class="form-table" style="margin-top:14px">
                            <tr>
                                <th style="width:180px">نام کاربری (user_login)</th>
                                <td>
                                    <div class="ss-cust-sel" id="username-src-picker" style="max-width:340px">
                                        <?php foreach ( $username_opts as $uval => $uopt ) :
                                            $requires = $uopt['requires'];
                                            $inactive = ! empty( $requires ) && ! array_reduce( $requires, fn( $ok, $f ) => $ok && in_array( $f, $reg_flds, true ), true );
                                        ?>
                                        <input type="radio" name="sms_login_username_source" value="<?php echo esc_attr( $uval ); ?>"
                                               <?php checked( $active_src, $uval ); ?>
                                               <?php echo $inactive ? 'disabled' : ''; ?>
                                               style="display:none">
                                        <?php endforeach; ?>

                                        <button type="button" class="ss-cust-sel__trigger" aria-haspopup="listbox" aria-expanded="false">
                                            <span class="ss-cust-sel__val">
                                                <strong><?php echo esc_html( $sel_opt['label'] ); ?></strong>
                                                <span class="ss-cust-sel__hint"><?php echo esc_html( $sel_opt['hint'] ); ?></span>
                                            </span>
                                            <svg class="ss-cust-sel__chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"/></svg>
                                        </button>

                                        <div class="ss-cust-sel__panel" role="listbox"<?php echo $preview ? ' data-nbz-preview-options' : ' hidden'; ?>>
                                            <?php foreach ( $username_opts as $uval => $uopt ) :
                                                $requires = $uopt['requires'];
                                                $inactive = ! empty( $requires ) && ! array_reduce( $requires, fn( $ok, $f ) => $ok && in_array( $f, $reg_flds, true ), true );
                                                $is_sel   = ( $active_src === $uval );
                                            ?>
                                            <button type="button" class="ss-cust-sel__item<?php echo $is_sel ? ' is-selected' : ''; ?><?php echo $inactive ? ' is-locked' : ''; ?>"
                                                    role="option" aria-selected="<?php echo $is_sel ? 'true' : 'false'; ?>"
                                                    data-value="<?php echo esc_attr( $uval ); ?>"<?php if ( $requires ) : ?> data-requires-fields="<?php echo esc_attr( implode( ' ', $requires ) ); ?>"<?php endif; ?>
                                                    <?php echo $inactive ? 'disabled' : ''; ?>>
                                                <span class="ss-cust-sel__item-body">
                                                    <strong><?php echo esc_html( $uopt['label'] ); ?></strong>
                                                    <span class="ss-cust-sel__item-hint"><?php echo esc_html( $uopt['hint'] ); ?></span>
                                                </span>
                                                <?php if ( $inactive ) : ?>
                                                <span class="ss-cust-sel__item-lock" aria-hidden="true"><?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?></span>
                                                <?php elseif ( $is_sel ) : ?>
                                                <svg class="ss-cust-sel__check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>
                                                <?php endif; ?>
                                            </button>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                    <p class="description" style="margin-top:8px">اگر فیلد ایمیل غیرفعال باشد یا ایمیل وارد نشده باشد، به‌صورت خودکار به شماره موبایل برمی‌گردد.</p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>

                <!-- ============== برندینگ ============== -->
                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('art'), \Nabz\Support\Icons::allowed_html() ); ?>
                                ظاهر و برندینگ
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'ظاهر و برندینگ فرم ورود' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">شخصی‌سازی لوگو، تصویر، عنوان و رنگ شاخص فرم لاگین.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <table class="form-table">
                            <tr>
                                <th><label for="sms_login_brand_title">عنوان فرم</label></th>
                                <td>
                                    <input id="sms_login_brand_title" type="text" name="sms_login_brand_title" value="<?php echo esc_attr( $title ); ?>" placeholder="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
                                    <p class="description">در صورت خالی بودن، نام سایت نمایش داده می‌شود.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="sms_login_brand_subtitle">زیرعنوان</label></th>
                                <td>
                                    <input id="sms_login_brand_subtitle" type="text" name="sms_login_brand_subtitle" value="<?php echo esc_attr( $subtitle ); ?>" placeholder="برای ورود یا ثبت‌نام شماره موبایل خود را وارد کنید">
                                </td>
                            </tr>
                            <tr>
                                <th>لوگوی فرم</th>
                                <td>
                                    <?php $this->render_media_picker(
                                        'sms_login_logo_url',
                                        'sms_login_logo_id',
                                        $custom_logo,
                                        $logo_id,
                                        'انتخاب لوگوی فرم ورود',
                                        'به‌صورت پیش‌فرض لوگوی اصلی سایت نمایش داده می‌شود؛ اگر موجود نباشد، از آیکون سایت (فاوآیکون) استفاده می‌شود. می‌توانید تصویر دلخواه خود را انتخاب کنید.',
                                        $default_logo
                                    ); ?>
                                </td>
                            </tr>
                            <tr>
                                <th>تصویر پس‌زمینه (صفحه/Split)</th>
                                <td>
                                    <?php $this->render_media_picker(
                                        'sms_login_bg_image_url',
                                        'sms_login_bg_image_id',
                                        $bg,
                                        $bg_id,
                                        'انتخاب تصویر پس‌زمینهٔ فرم ورود',
                                        'در حالت «صفحه اختصاصی» در پس‌زمینه نمایش داده می‌شود.'
                                    ); ?>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="sms_login_accent_color">رنگ شاخص</label></th>
                                <td>
                                    <input id="sms_login_accent_color" type="color" name="sms_login_accent_color" value="<?php echo esc_attr( $accent ); ?>" style="width:60px; height:42px; padding:4px; border-radius:8px;">
                                    <span style="margin-right:10px; color:var(--ss-text-3);">پیشنهاد: سیاه (#0a0a0a) یا رنگ برند شما</span>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>

                <!-- ============== چیدمان صفحه ورود (فقط حالت «صفحه اختصاصی») ============== -->
                <div class="ss-card ss-card--lockable<?php echo $display !== 'page' ? ' is-locked' : ''; ?>" data-show-when-display="page">
                    <div class="ss-card__lock" aria-hidden="true">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        <span>با انتخاب حالت نمایش «صفحه اختصاصی» این بخش فعال می‌شود.</span>
                    </div>
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('layout'), \Nabz\Support\Icons::allowed_html() ); ?>
                                چیدمان صفحه ورود
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'چیدمان صفحه ورود' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">ظاهر صفحهٔ اختصاصی ورود را انتخاب کنید.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <div class="ss-grid-2 ss-layout-picker">
                            <label class="ss-card" style="margin:0; padding:14px; cursor:pointer; <?php echo $layout === 'card' ? 'border-color:#0a0a0a;' : ''; ?>">
                                <input type="radio" name="sms_login_layout" value="card" <?php checked( $layout, 'card' ); ?> style="display:none">
                                <strong>کارت مرکزی</strong>
                                <p class="description" style="margin:4px 0 0">کارت ساده در وسط صفحه</p>
                            </label>
                            <label class="ss-card" style="margin:0; padding:14px; cursor:pointer; <?php echo $layout === 'split' ? 'border-color:#0a0a0a;' : ''; ?>">
                                <input type="radio" name="sms_login_layout" value="split" <?php checked( $layout, 'split' ); ?> style="display:none">
                                <strong>دو ستونه (Split)</strong>
                                <p class="description" style="margin:4px 0 0">تصویر در یک سمت، فرم در سمت دیگر</p>
                            </label>
                            <label class="ss-card" style="margin:0; padding:14px; cursor:pointer; <?php echo $layout === 'minimal' ? 'border-color:#0a0a0a;' : ''; ?>">
                                <input type="radio" name="sms_login_layout" value="minimal" <?php checked( $layout, 'minimal' ); ?> style="display:none">
                                <strong>مینیمال</strong>
                                <p class="description" style="margin:4px 0 0">بدون کارت و سایه، تمام‌سفید</p>
                            </label>
                        </div>
                    </div>
                </div>

                <?php
                $two_col_side     = (string) ( $s['sms_login_two_col_form_side'] ?? 'right' );
                $two_col_bg       = sanitize_hex_color( (string) ( $s['sms_login_two_col_bg_color'] ?? '' ) ) ?: '#0a0a0a';
                [ $two_col_image, $two_col_image_id ] = $this->image_setting( $s, 'sms_login_two_col_image_url', 'sms_login_two_col_image_id' );
                $two_col_heading  = (string) ( $s['sms_login_two_col_heading'] ?? '' );
                $two_col_subtext  = (string) ( $s['sms_login_two_col_subtext'] ?? '' );
                $two_col_benefits = (array)  ( $s['sms_login_two_col_benefits'] ?? [] );
                $two_col_benefits = array_pad( array_slice( $two_col_benefits, 0, 5 ), 5, '' );
                ?>
                <!-- ============== تنظیمات دو ستونه ============== -->
                <div class="ss-card ss-card--lockable ss-two-col-card<?php echo ( $display !== 'page' || $layout !== 'split' ) ? ' is-locked' : ''; ?>" data-show-when-display="page" data-show-when-layout="split">
                    <div class="ss-card__lock" aria-hidden="true">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        <span>با انتخاب حالت نمایش «صفحه اختصاصی» و چیدمان «دو ستونه» این بخش فعال می‌شود.</span>
                    </div>
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('align-pull-left'), \Nabz\Support\Icons::allowed_html() ); ?>
                                تنظیمات حالت دو ستونه
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'تنظیمات حالت دو ستونه' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                            <p class="ss-card__desc">سمت فرم، تصویر، عنوان، توضیح و فهرست مزایا که در ستون دیگر نمایش داده می‌شود.</p>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <table class="form-table">
                            <tr>
                                <th>سمت فرم</th>
                                <td>
                                    <div class="ss-grid-2 nbz-pair">
                                        <label class="ss-card" style="margin:0; padding:14px; cursor:pointer; <?php echo $two_col_side === 'right' ? 'border-color:#0a0a0a;' : ''; ?>">
                                            <input type="radio" name="sms_login_two_col_form_side" value="right" <?php checked( $two_col_side, 'right' ); ?> style="display:none">
                                            <strong>فرم سمت راست</strong>
                                            <p class="description" style="margin:4px 0 0">تصویر و محتوا سمت چپ</p>
                                        </label>
                                        <label class="ss-card" style="margin:0; padding:14px; cursor:pointer; <?php echo $two_col_side === 'left' ? 'border-color:#0a0a0a;' : ''; ?>">
                                            <input type="radio" name="sms_login_two_col_form_side" value="left" <?php checked( $two_col_side, 'left' ); ?> style="display:none">
                                            <strong>فرم سمت چپ</strong>
                                            <p class="description" style="margin:4px 0 0">تصویر و محتوا سمت راست</p>
                                        </label>
                                    </div>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="sms_login_two_col_bg_color">رنگ ستون مکمل</label></th>
                                <td>
                                    <?php $two_col_swatches = [ '#0a0a0a', '#1e293b', '#0f766e', '#1d4ed8', '#7c3aed', '#be123c', '#b45309', '#15803d' ]; ?>
                                    <div class="nbz-color-row">
                                        <input id="sms_login_two_col_bg_color" type="color" name="sms_login_two_col_bg_color" value="<?php echo esc_attr( $two_col_bg ); ?>" style="width:60px; height:42px; padding:4px; border-radius:8px;" data-color-target>
                                        <span class="nbz-swatches">
                                            <?php foreach ( $two_col_swatches as $sw ) : ?>
                                                <button type="button" class="nbz-swatch" style="background:<?php echo esc_attr( $sw ); ?>" data-color="<?php echo esc_attr( $sw ); ?>" data-color-for="sms_login_two_col_bg_color" title="<?php echo esc_attr( $sw ); ?>" aria-label="<?php echo esc_attr( $sw ); ?>"></button>
                                            <?php endforeach; ?>
                                        </span>
                                    </div>
                                    <p class="description">رنگ پس‌زمینهٔ ستونی که تصویر/محتوا در آن نمایش داده می‌شود. اگر تصویر تنظیم شود، روی این رنگ قرار می‌گیرد.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>تصویر ستون مکمل</th>
                                <td>
                                    <?php $this->render_media_picker(
                                        'sms_login_two_col_image_url',
                                        'sms_login_two_col_image_id',
                                        $two_col_image,
                                        $two_col_image_id,
                                        'انتخاب تصویر ستون مکمل',
                                        'در صورت انتخاب‌نکردن تصویر، فقط رنگ پس‌زمینه نمایش داده می‌شود.'
                                    ); ?>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="sms_login_two_col_heading">عنوان</label></th>
                                <td>
                                    <input id="sms_login_two_col_heading" type="text" name="sms_login_two_col_heading" value="<?php echo esc_attr( $two_col_heading ); ?>" class="regular-text" dir="rtl">
                                    <p class="description">می‌توانید از <code>{site_name}</code> استفاده کنید.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="sms_login_two_col_subtext">توضیح</label></th>
                                <td>
                                    <textarea id="sms_login_two_col_subtext" name="sms_login_two_col_subtext" rows="3" class="large-text" dir="rtl"><?php echo esc_textarea( $two_col_subtext ); ?></textarea>
                                </td>
                            </tr>
                            <tr>
                                <th>مزایا (حداکثر ۵ مورد)</th>
                                <td>
                                    <?php for ( $i = 0; $i < 5; $i++ ) : ?>
                                        <p style="margin:0 0 8px">
                                            <input type="text" name="sms_login_two_col_benefits[]" value="<?php echo esc_attr( $two_col_benefits[ $i ] ?? '' ); ?>" class="regular-text" dir="rtl" placeholder="مثلاً: تحویل سریع و رایگان">
                                        </p>
                                    <?php endfor; ?>
                                    <p class="description">موارد خالی نادیده گرفته می‌شوند. هر مورد یک خط جداگانه با علامت ✓ نمایش داده می‌شود.</p>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>

                    </div><!-- /.ss-tab-panel[login] -->

                    <!-- ============== تب: ترغیب به ورود ============== -->
                    <?php
                    $cta_icons = [
                        'tag'       => 'برچسب',
                        'gift'      => 'هدیه',
                        'percent'   => 'درصد',
                        'megaphone' => 'بلندگو',
                        'heart'     => 'قلب',
                        'cart'      => 'سبد خرید',
                    ];
                    $cta_pages_list = [
                        'everywhere' => 'همه صفحات',
                        'product'    => 'صفحه محصول',
                        'shop'       => 'صفحه فروشگاه',
                        'cart'       => 'سبد خرید',
                        'checkout'   => 'تسویه‌حساب',
                        'home'       => 'صفحه اصلی',
                        'blog'       => 'نوشته‌ها / وبلاگ',
                    ];
                    $cta_trigger = (string) ( $s['product_login_cta_trigger'] ?? 'immediate' );
                    $cta_trigval = (int) ( $s['product_login_cta_trigger_value'] ?? 0 );
                    $cta_text_user = (string) ( $s['product_login_cta_text_user'] ?? '' );
                    $cta_show_guest = ! empty( $s['product_login_cta_show_guest'] );
                    $cta_show_user  = ! empty( $s['product_login_cta_show_user'] );
                    ?>
                    <div class="ss-tab-panel" data-tab-panel="cta" role="tabpanel">
                        <div class="ss-card ss-card--lockable<?php echo $on ? '' : ' is-locked'; ?>" data-locked-by="sms_login">
                            <div class="ss-card__lock" aria-hidden="true">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                <span>برای استفاده از این بخش، «ورود با پیامک» را فعال کنید.</span>
                            </div>
                            <div class="ss-card__header">
                                <div>
                                    <h2 class="ss-card__title">
                                        <?php echo wp_kses( \Nabz\Support\Icons::get('tag'), \Nabz\Support\Icons::allowed_html() ); ?>
                                        باکس ترغیب به ورود
                                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'باکس ترغیب به ورود' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                                    </h2>
                                    <p class="ss-card__desc">یک باکس شناور که کاربر را به ورود/ثبت‌نام برای دریافت کد تخفیف ترغیب می‌کند. صفحات نمایش، وضعیت ورود و زمان نمایش قابل تنظیم است.</p>
                                </div>
                            </div>
                            <div class="ss-card__body">
                                <table class="form-table">
                                    <tr>
                                        <th>فعال‌سازی باکس</th>
                                        <td>
                                            <label class="ss-switch">
                                                <input type="checkbox" name="product_login_cta_enabled" value="1" data-switch-label-on="فعال" data-switch-label-off="غیرفعال" <?php checked( $cta_on ); ?>>
                                                <span class="ss-switch__label" aria-live="polite"><?php echo $cta_on ? 'فعال' : 'غیرفعال'; ?></span>
                                            </label>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>صفحات نمایش</th>
                                        <td>
                                            <div class="ss-grid-2 nbz-cta-pages" style="max-width:560px">
                                                <?php
                                                $cta_pages = (array) ( $s['product_login_cta_pages'] ?? [ 'product' ] );
                                                foreach ( $cta_pages_list as $pk => $plbl ) :
                                                    $pon = in_array( $pk, $cta_pages, true );
                                                ?>
                                                    <label class="ss-msg-item<?php echo $pk === 'everywhere' ? ' nbz-cta-page--all' : ' nbz-cta-page--single'; ?>" style="display:flex; align-items:center; justify-content:space-between; cursor:pointer; margin:0;">
                                                        <strong><?php echo esc_html( $plbl ); ?></strong>
                                                        <span class="ss-switch">
                                                            <input type="checkbox" name="product_login_cta_pages[]" value="<?php echo esc_attr( $pk ); ?>" data-switch-label-on="فعال" data-switch-label-off="غیرفعال" <?php checked( $pon ); ?><?php echo $pk === 'everywhere' ? ' data-cta-all' : ' data-cta-single'; ?>>
                                                            <span class="ss-switch__label" aria-live="polite"><?php echo $pon ? 'فعال' : 'غیرفعال'; ?></span>
                                                        </span>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                            <p class="description">گزینه‌های فروشگاه/سبد/تسویه به ووکامرس نیاز دارند. با انتخاب «همه صفحات»، بقیه گزینه‌ها غیرفعال می‌شوند و باکس در همهٔ صفحات نمایش داده می‌شود.</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>محل نمایش</th>
                                        <td>
                                            <div class="ss-grid-2 nbz-pair">
                                                <label class="ss-card ss-pick" style="margin:0; padding:14px; cursor:pointer; <?php echo $cta_pos === 'right' ? 'border-color:#0a0a0a;' : ''; ?>">
                                                    <input type="radio" name="product_login_cta_position" value="right" <?php checked( $cta_pos, 'right' ); ?> style="display:none">
                                                    <button type="button" class="ss-pick__preview" data-ss-preview="cta-position-right" title="پیش‌نمایش" aria-label="پیش‌نمایش باکس در پایین سمت راست"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                                    <strong>پایین سمت راست</strong>
                                                </label>
                                                <label class="ss-card ss-pick" style="margin:0; padding:14px; cursor:pointer; <?php echo $cta_pos === 'left' ? 'border-color:#0a0a0a;' : ''; ?>">
                                                    <input type="radio" name="product_login_cta_position" value="left" <?php checked( $cta_pos, 'left' ); ?> style="display:none">
                                                    <button type="button" class="ss-pick__preview" data-ss-preview="cta-position-left" title="پیش‌نمایش" aria-label="پیش‌نمایش باکس در پایین سمت چپ"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                                    <strong>پایین سمت چپ</strong>
                                                </label>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>آیکون</th>
                                        <td>
                                            <div class="nbz-icon-picker">
                                                <?php foreach ( $cta_icons as $key => $lbl ) : ?>
                                                    <label class="nbz-icon-picker__item" title="<?php echo esc_attr( $lbl ); ?>">
                                                        <input type="radio" name="product_login_cta_icon" value="<?php echo esc_attr( $key ); ?>" <?php checked( $cta_icon, $key ); ?> style="display:none">
                                                        <?php echo wp_kses( \Nabz\Support\Icons::get( $key ), \Nabz\Support\Icons::allowed_html() ); ?>
                                                    </label>
                                                <?php endforeach; ?>
                                            </div>
                                            <p class="description">آیکون موردنظر را انتخاب کنید.</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="product_login_cta_discount">درصد تخفیف (n)</label></th>
                                        <td>
                                            <input id="product_login_cta_discount" type="number" min="0" max="100" name="product_login_cta_discount" value="<?php echo esc_attr( (string) $cta_disc ); ?>" style="width:90px" dir="ltr">
                                            <p class="description">در متن‌ها، عبارت <code dir="ltr">{discount}</code> با این عدد جایگزین می‌شود.</p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        <!-- حالت ورود کاربر + متن‌ها -->
                        <div class="ss-card ss-card--lockable<?php echo $on ? '' : ' is-locked'; ?>" data-locked-by="sms_login">
                            <div class="ss-card__lock" aria-hidden="true">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                <span>برای استفاده از این بخش، «ورود با پیامک» را فعال کنید.</span>
                            </div>
                            <div class="ss-card__header">
                                <div>
                                    <h2 class="ss-card__title">
                                        <?php echo wp_kses( \Nabz\Support\Icons::get('admin-users'), \Nabz\Support\Icons::allowed_html() ); ?>
                                        نمایش بر اساس وضعیت ورود
                                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'نمایش بر اساس وضعیت ورود' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                                    </h2>
                                    <p class="ss-card__desc">مشخص کنید باکس به کاربران مهمان، واردشده یا هر دو نمایش داده شود — هر کدام با متن مخصوص خود.</p>
                                </div>
                            </div>
                            <div class="ss-card__body">
                                <table class="form-table">
                                    <tr>
                                        <th>
                                            <span class="nbz-setting-heading">
                                                <span>نمایش به کاربران مهمان</span>
                                                <button type="button" class="ss-pick__preview ss-pick__preview--inline" data-ss-preview="cta-guest" title="پیش‌نمایش" aria-label="پیش‌نمایش باکس برای کاربر مهمان"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                            </span>
                                        </th>
                                        <td>
                                            <label class="ss-switch">
                                                <input type="checkbox" name="product_login_cta_show_guest" value="1" data-switch-label-on="فعال" data-switch-label-off="غیرفعال" <?php checked( $cta_show_guest ); ?>>
                                                <span class="ss-switch__label" aria-live="polite"><?php echo $cta_show_guest ? 'فعال' : 'غیرفعال'; ?></span>
                                            </label>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="product_login_cta_text">متن برای مهمان</label></th>
                                        <td>
                                            <textarea id="product_login_cta_text" name="product_login_cta_text" rows="2" class="large-text" dir="rtl" placeholder="برای دریافت کد تخفیف {discount}٪ کافیست وارد شوید"><?php echo esc_textarea( $cta_text ); ?></textarea>
                                            <p class="description">برای کاربران واردنشده. دکمهٔ ورود طبق «حالت نمایش فرم لاگین» عمل می‌کند (صفحه یا مودال).</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="product_login_cta_button">متن دکمهٔ ورود</label></th>
                                        <td>
                                            <input id="product_login_cta_button" type="text" name="product_login_cta_button" value="<?php echo esc_attr( $cta_btn ); ?>" placeholder="ورود و دریافت تخفیف">
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>
                                            <span class="nbz-setting-heading">
                                                <span>نمایش به کاربران واردشده</span>
                                                <button type="button" class="ss-pick__preview ss-pick__preview--inline" data-ss-preview="cta-user" title="پیش‌نمایش" aria-label="پیش‌نمایش باکس برای کاربر واردشده"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                            </span>
                                        </th>
                                        <td>
                                            <label class="ss-switch">
                                                <input type="checkbox" name="product_login_cta_show_user" value="1" data-switch-label-on="فعال" data-switch-label-off="غیرفعال" <?php checked( $cta_show_user ); ?>>
                                                <span class="ss-switch__label" aria-live="polite"><?php echo $cta_show_user ? 'فعال' : 'غیرفعال'; ?></span>
                                            </label>
                                            <p class="description">برای کاربران واردشده دکمهٔ ورود نمایش داده نمی‌شود؛ فقط متن.</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="product_login_cta_text_user">متن برای کاربر واردشده</label></th>
                                        <td>
                                            <textarea id="product_login_cta_text_user" name="product_login_cta_text_user" rows="2" class="large-text" dir="rtl" placeholder="به جمع ما خوش آمدید! کد تخفیف {discount}٪ ویژه‌ی شماست:"><?php echo esc_textarea( $cta_text_user ); ?></textarea>
                                            <p class="description">برای کاربر واردشده یک کد تخفیف یک‌بارمصرف مخصوص خودش ساخته می‌شود. کد همیشه در یک باکس جدا همراه دکمه کپی زیر متن نمایش داده می‌شود.</p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        <!-- زمان نمایش -->
                        <div class="ss-card ss-card--lockable<?php echo $on ? '' : ' is-locked'; ?>" data-locked-by="sms_login">
                            <div class="ss-card__lock" aria-hidden="true">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                <span>برای استفاده از این بخش، «ورود با پیامک» را فعال کنید.</span>
                            </div>
                            <div class="ss-card__header">
                                <div>
                                    <h2 class="ss-card__title">
                                        <?php echo wp_kses( \Nabz\Support\Icons::get('clock'), \Nabz\Support\Icons::allowed_html() ); ?>
                                        زمان نمایش
                                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'زمان نمایش فرم ورود' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                                    </h2>
                                    <p class="ss-card__desc">انتخاب کنید باکس بلافاصله، پس از مقداری پیمایش (پیکسل) یا پس از گذشت زمان (ثانیه) نمایش داده شود.</p>
                                </div>
                            </div>
                            <div class="ss-card__body">
                                <table class="form-table">
                                    <tr>
                                        <th>نوع شرط نمایش</th>
                                        <td>
                                            <div class="ss-grid-2 nbz-cta-trigger">
                                                <label class="ss-card" style="margin:0; padding:14px; cursor:pointer; <?php echo $cta_trigger === 'immediate' ? 'border-color:#0a0a0a;' : ''; ?>">
                                                    <input type="radio" name="product_login_cta_trigger" value="immediate" <?php checked( $cta_trigger, 'immediate' ); ?> style="display:none">
                                                    <strong>بلافاصله</strong>
                                                    <p class="description" style="margin:4px 0 0">به‌محض بارگذاری صفحه</p>
                                                </label>
                                                <label class="ss-card" style="margin:0; padding:14px; cursor:pointer; <?php echo $cta_trigger === 'scroll' ? 'border-color:#0a0a0a;' : ''; ?>">
                                                    <input type="radio" name="product_login_cta_trigger" value="scroll" <?php checked( $cta_trigger, 'scroll' ); ?> style="display:none">
                                                    <strong>پس از پیمایش</strong>
                                                    <p class="description" style="margin:4px 0 0">پس از n پیکسل اسکرول</p>
                                                </label>
                                                <label class="ss-card" style="margin:0; padding:14px; cursor:pointer; <?php echo $cta_trigger === 'time' ? 'border-color:#0a0a0a;' : ''; ?>">
                                                    <input type="radio" name="product_login_cta_trigger" value="time" <?php checked( $cta_trigger, 'time' ); ?> style="display:none">
                                                    <strong>پس از زمان</strong>
                                                    <p class="description" style="margin:4px 0 0">پس از n ثانیه</p>
                                                </label>
                                            </div>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="product_login_cta_trigger_value">مقدار (n)</label></th>
                                        <td>
                                            <input id="product_login_cta_trigger_value" type="number" min="0" name="product_login_cta_trigger_value" value="<?php echo esc_attr( (string) $cta_trigval ); ?>" style="width:120px" dir="ltr">
                                            <p class="description">در حالت «پیمایش» برحسب پیکسل و در حالت «زمان» برحسب ثانیه. در حالت «بلافاصله» نادیده گرفته می‌شود.</p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>
                    </div><!-- /.ss-tab-panel[cta] -->

                    <!-- ============== تب: ورود در پرداخت ============== -->
                    <?php
                    $chk_on       = ! empty( $s['checkout_otp_enabled'] );
                    $chk_timing   = (string) ( $s['checkout_otp_login_timing'] ?? 'place_order' );
                    $chk_timing   = in_array( $chk_timing, [ 'place_order', 'cart_entry', 'checkout_entry', 'page_entry' ], true ) ? $chk_timing : 'place_order';
                    // The pre-split entry mode gated both pages. Surface it as
                    // the cart-entry choice so the new UI always presents one
                    // unambiguous location; saving migrates it automatically.
                    $chk_timing   = $chk_timing === 'page_entry' ? 'cart_entry' : $chk_timing;
                    $chk_blockui  = ! empty( $s['checkout_otp_hide_blockui'] );
                    $chk_overlay  = (string) ( $s['checkout_otp_overlay_text'] ?? '' );
                    ?>
                    <div class="ss-tab-panel" data-tab-panel="checkout" role="tabpanel">
                        <div class="ss-card ss-card--lockable<?php echo $on ? '' : ' is-locked'; ?>" data-locked-by="sms_login">
                            <div class="ss-card__lock" aria-hidden="true">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                <span>برای استفاده از این بخش، «ورود با پیامک» را فعال کنید.</span>
                            </div>
                            <div class="ss-card__header">
                                <div>
                                    <h2 class="ss-card__title">
                                        <?php echo wp_kses( \Nabz\Support\Icons::get('cart'), \Nabz\Support\Icons::allowed_html() ); ?>
                                        ورود هنگام پرداخت
                                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'ورود هنگام پرداخت' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                                    </h2>
                                    <p class="ss-card__desc">روش نمایش ورود کاربر مهمان را برای سبد خرید و پرداخت انتخاب کنید.</p>
                                </div>
                            </div>
                            <div class="ss-card__body">
                                <div class="nbz-checkout-settings">
                                    <div class="nbz-checkout-activation">
                                        <div class="nbz-checkout-activation__copy">
                                            <strong>فعال‌سازی ورود در پرداخت</strong>
                                            <p class="description">به ووکامرس نیاز دارد. فیلدهای ساخت حساب و گذرواژهٔ ووکامرس حذف می‌شوند؛ در حالت ورود از سبد یا پرداخت، ایمیل و گذرواژه فقط طبق تنظیمات فرم ورود نبض دریافت می‌شوند.</p>
                                        </div>
                                        <label class="ss-switch">
                                            <input type="checkbox" name="checkout_otp_enabled" value="1" data-switch-label-on="فعال" data-switch-label-off="غیرفعال" <?php checked( $chk_on ); ?>>
                                            <span class="ss-switch__label" aria-live="polite"><?php echo $chk_on ? 'فعال' : 'غیرفعال'; ?></span>
                                        </label>
                                    </div>

                                    <div class="ss-card nbz-checkout-timing">
                                        <strong class="nbz-checkout-timing__heading">زمان نمایش فرم ورود</strong>
                                        <p class="description">مشخص کنید ورود در چه مرحله‌ای اجباری شود.</p>
                                        <div class="nbz-checkout-timing__choices">
                                            <label class="nbz-checkout-timing__choice<?php echo $chk_timing === 'place_order' ? ' is-selected' : ''; ?>">
                                                <input type="radio" name="checkout_otp_login_timing" value="place_order" <?php checked( $chk_timing, 'place_order' ); ?>>
                                                <span>
                                                    <strong>هنگام زدن دکمه پرداخت</strong>
                                                    <small>رفتار فعلی: فرم OTP بعد از تکمیل اطلاعات و با زدن «ثبت سفارش» باز می‌شود.</small>
                                                </span>
                                            </label>
                                            <label class="nbz-checkout-timing__choice<?php echo $chk_timing === 'cart_entry' ? ' is-selected' : ''; ?>">
                                                <input type="radio" name="checkout_otp_login_timing" value="cart_entry" <?php checked( $chk_timing, 'cart_entry' ); ?>>
                                                <span>
                                                    <strong>هنگام ورود به سبد خرید</strong>
                                                    <small>فرم ورود در سبد خرید نمایش داده می‌شود و مهمان تا ورود نمی‌تواند ادامه دهد.</small>
                                                </span>
                                            </label>
                                            <label class="nbz-checkout-timing__choice<?php echo $chk_timing === 'checkout_entry' ? ' is-selected' : ''; ?>">
                                                <input type="radio" name="checkout_otp_login_timing" value="checkout_entry" <?php checked( $chk_timing, 'checkout_entry' ); ?>>
                                                <span>
                                                    <strong>هنگام ورود به صفحه پرداخت</strong>
                                                    <small>سبد برای مهمان باز می‌ماند؛ فرم ورود با ورود به صفحه پرداخت نمایش داده می‌شود.</small>
                                                </span>
                                            </label>
                                        </div>
                                    </div>

                                    <div class="nbz-checkout-options">
                                        <div class="ss-card ss-pick nbz-checkout-option">
                                            <button type="button" class="ss-pick__preview" data-ss-preview="checkout-loader" title="پیش‌نمایش" aria-label="پیش‌نمایش مخفی‌کردن لودر ووکامرس"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                            <label class="nbz-checkout-option__title" for="checkout_otp_hide_blockui">
                                                <input id="checkout_otp_hide_blockui" type="checkbox" name="checkout_otp_hide_blockui" value="1" <?php checked( $chk_blockui ); ?>>
                                                <strong>مخفی‌کردن لودر ووکامرس</strong>
                                            </label>
                                            <p class="description">لودر سفید پیش‌فرض پنهان می‌شود و هنگام ثبت نهایی، اورلی برندشده نبض نمایش داده می‌شود.</p>
                                        </div>

                                        <div class="ss-card ss-pick nbz-checkout-option nbz-checkout-option--text<?php echo $chk_blockui ? '' : ' is-locked'; ?>" data-checkout-overlay-card aria-disabled="<?php echo $chk_blockui ? 'false' : 'true'; ?>">
                                            <div class="nbz-checkout-option__lock" aria-hidden="<?php echo $chk_blockui ? 'true' : 'false'; ?>">
                                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                                <span>ابتدا «مخفی‌کردن لودر ووکامرس» را فعال کنید.</span>
                                            </div>
                                            <div class="nbz-checkout-option__content" data-checkout-overlay-content<?php echo $chk_blockui ? '' : ' inert'; ?>>
                                                <button type="button" class="ss-pick__preview" data-ss-preview="checkout-overlay" title="پیش‌نمایش" aria-label="پیش‌نمایش متن اورلی انتقال"><svg class="ss-icon-eye" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg></button>
                                                <div class="nbz-checkout-option__field">
                                                    <label class="nbz-checkout-option__title" for="checkout_otp_overlay_text"><strong>متن اورلی انتقال</strong></label>
                                                    <input id="checkout_otp_overlay_text" type="text" name="checkout_otp_overlay_text" class="regular-text" dir="rtl" value="<?php echo esc_attr( $chk_overlay ); ?>" placeholder="در حال انتقال به درگاه پرداخت…">
                                                </div>
                                                <p class="description">پس از تأیید شماره و هنگام انتقال به درگاه، تمام‌صفحه نمایش داده می‌شود.</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div><!-- /.ss-tab-panel[checkout] -->
                </div><!-- /.ss-tabs-wrap -->

                <!-- ============== شورت‌کد + ذخیره ============== -->
                <div class="ss-card">
                    <div class="ss-card__header">
                        <div>
                            <h2 class="ss-card__title">
                                <?php echo wp_kses( \Nabz\Support\Icons::get('shortcode'), \Nabz\Support\Icons::allowed_html() ); ?>
                                ابزارهای استفاده
                                <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'otp-login', 'ابزارهای استفاده از فرم ورود' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                            </h2>
                        </div>
                    </div>
                    <div class="ss-card__body">
                        <div class="ss-kv">
                            <div class="ss-kv__row">
                                <span class="ss-kv__key">شورت‌کد فرم</span>
                                <span class="ss-kv__val"><span class="ss-shortcode">[nabz_login]</span></span>
                            </div>
                            <div class="ss-kv__row">
                                <span class="ss-kv__key">باز کردن مودال (پاپ‌آپ)</span>
                                <span class="ss-kv__val"><span class="ss-shortcode">&lt;a href="#" data-nabz-login&gt;ورود&lt;/a&gt;</span></span>
                            </div>
                            <div class="ss-kv__row">
                                <span class="ss-kv__key">آدرس صفحه اختصاصی</span>
                                <span class="ss-kv__val"><a href="<?php echo esc_url( $login_url ); ?>" target="_blank"><?php echo esc_html( $login_url ); ?></a></span>
                            </div>
                        </div>
                    </div>
                    <div class="ss-card__footer">
                        <button type="submit" class="button button-primary">
                            <?php echo wp_kses( \Nabz\Support\Icons::get('yes'), \Nabz\Support\Icons::allowed_html() ); ?>
                            ذخیره همه تنظیمات
                        </button>
                        <a href="<?php echo esc_url( $login_url ); ?>" target="_blank" class="button">
                            <?php echo wp_kses( \Nabz\Support\Icons::get('external'), \Nabz\Support\Icons::allowed_html() ); ?>
                            پیش‌نمایش صفحه ورود
                        </a>
                    </div>
                </div>
            </form>

            <?php if ( $preview ) :
                $sample_labels = \Nabz\Auth\LoginFormView::labels();
                $sample_fields = [];
                foreach ( $field_lbl as $field_key => $field_label ) {
                    $sample_fields[ $field_key ] = [ 'label' => $field_label, 'type' => $field_key === 'email' ? 'email' : 'text', 'autocomplete' => 'off', 'required' => false ];
                }
                foreach ( [ 'otp', 'password', 'both' ] as $sample_method ) : ?>
                    <template data-nbz-login-sample="<?php echo esc_attr( $sample_method ); ?>">
                        <?php \Nabz\Auth\LoginFormView::render( $logo, $sample_labels, $sample_method, $reg_flds, $sample_fields, true ); ?>
                    </template>
                <?php endforeach;
            endif; ?>

            <!-- ============== مودال پیش‌نمایش گزینه‌ها ============== -->
            <div class="ss-preview" hidden>
                <div class="ss-preview__backdrop" data-ss-close></div>
                <div class="ss-preview__box" role="dialog" aria-modal="true">
                    <button type="button" class="ss-preview__close" data-ss-close aria-label="بستن">×</button>
                    <h3 class="ss-preview__title"></h3>
                    <div class="ss-preview__body"></div>
                </div>
            </div>

            <?php endif; ?>

            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->
        <?php
    }


}
