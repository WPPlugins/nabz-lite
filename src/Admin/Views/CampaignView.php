<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;

use Nabz\Crm\BusinessCategories;
use Nabz\Crm\Money;
use Nabz\Crm\Segments;
use Nabz\Settings\Options;

/** Shared presentation only; actions and paid data providers stay in the add-on. */
class CampaignView {
    public static function render_companion_header(): void {
        ?>
        <header class="nbz-campaign-guide__header">
            <img src="<?php echo esc_url( NABZ_URL . 'assets/img/nabzak.svg' ); ?>" alt="" width="48" height="48">
            <div>
                <h2 id="nbz-campaign-guide-title">کمپین با نبضک</h2>
                <p>دستیار کمپین فروشگاه شما</p>
            </div>
        </header>
        <?php
    }

    private function render_guide_controls( bool $has_templates ): void {
        ?>
        <div class="nbz-campaign-guide__conversation" data-campaign-conversation hidden>
            <div class="nbz-campaign-guide__thread">
                <p class="nbz-campaign-guide__answer" data-campaign-answer hidden></p>
                <h3 class="nbz-campaign-guide__prompt" data-campaign-prompt tabindex="-1"></h3>
            </div>
            <div class="nbz-campaign-guide__actions" data-campaign-step="home">
                <button type="button" class="button button-primary" data-campaign-go="audience">ساخت کمپین جدید</button>
                <button type="button" class="button" data-campaign-go="ideas">پیشنهادهای فروشگاه</button>
                <?php if ( $has_templates ) : ?><button type="button" class="button" data-campaign-go="templates">قالب‌های ذخیره‌شده</button><?php endif; ?>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=nabz-messengers' ) ); ?>">کانال‌های ارسال</a>
                <a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=nabz#nabz-message-credit' ) ); ?>">اعتبار کیف پول</a>
            </div>
        </div>
        <?php
    }

    public function render_business_category(): void {
        $business_category = sanitize_key( (string) Options::get( 'business_category', '' ) );
        $business_choices  = BusinessCategories::choices();
        ?>
        <div class="ss-card nbz-business-category-card" id="nbz-business-category">
            <div class="ss-card__header">
                <div>
                    <h2 class="ss-card__title"><?php echo wp_kses( \Nabz\Support\Icons::get( 'tag' ), \Nabz\Support\Icons::allowed_html() ); ?> دسته‌بندی فروشگاه</h2>
                    <p class="ss-card__desc">حوزهٔ اصلی فروشگاه را مشخص کنید تا پیشنهادهای کمپین بر اساس انتخاب شما تنظیم شوند. اگر خالی بماند، دسته‌های محصولات فروخته‌شده ملاک قرار می‌گیرند.</p>
                </div>
            </div>
            <div class="ss-card__body">
                <?php if ( isset( $_GET['business_category_saved'] ) ) : ?>
                    <div class="notice notice-success inline"><p>دسته‌بندی فروشگاه ذخیره شد و در تحلیل کمپین‌های هوشمند استفاده می‌شود.</p></div>
                <?php endif; ?>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;align-items:end;gap:12px;flex-wrap:wrap;">
                    <?php wp_nonce_field( 'nabz_save_business_category' ); ?>
                    <input type="hidden" name="action" value="nabz_save_business_category">
                    <label style="display:grid;gap:6px;min-width:260px;">
                        <span class="ss-field__label">دسته‌بندی اصلی</span>
                        <select name="business_category">
                            <option value="">تشخیص از دسته‌بندی محصولات</option>
                            <?php foreach ( $business_choices as $choice_key => $choice_label ) : ?>
                                <option value="<?php echo esc_attr( $choice_key ); ?>" <?php selected( $business_category, $choice_key ); ?>><?php echo esc_html( $choice_label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <button type="submit" class="button button-primary">ذخیره دسته‌بندی</button>
                </form>
            </div>
        </div>
        <?php
    }

    /** Render per-event delivery routing beside the event switches it affects. */
    public function render( array $data ): void {
        $preview = (bool) ( $data['preview'] ?? false );
        extract( $data, EXTR_SKIP );
        $pre_group = isset( $_GET['group'] ) ? absint( $_GET['group'] ) : 0;
        $pre_seg = isset( $_GET['campaign_segment'] ) ? sanitize_key( (string) wp_unslash( $_GET['campaign_segment'] ) ) : '';
        $pre_msg = isset( $_GET['campaign_msg'] ) ? sanitize_textarea_field( (string) wp_unslash( $_GET['campaign_msg'] ) ) : '';
        if ( $pre_group && $pre_msg === '' ) {
            $pre_msg = '{customer_name} عزیز، از دیدن دوبارهٔ شما خوشحال می‌شویم. به فروشگاه {site_name} سر بزنید: {link}';
        }
        $pre_template_id = isset( $_GET['template_id'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['template_id'] ) ) : '';
        $pre_template_name = isset( $_GET['template_name'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['template_name'] ) ) : '';
        if ( $pre_template_id !== '' ) {
            $selected_template = null;
            foreach ( $templates as $template ) {
                if ( hash_equals( $template['id'], $pre_template_id ) ) {
                    $selected_template = $template;
                    break;
                }
            }
            if ( $selected_template !== null ) {
                // Redirect sanitization may strip braces from URL query values.
                // Reload an edited template from the trusted option instead.
                $pre_template_name = $selected_template['name'];
                $pre_msg           = $selected_template['message'];
            } else {
                $pre_template_id = '';
            }
        }
        $has_smart_opportunities = $preview || ! empty( $intelligence['opportunities'] );
        // A campaign opened from a CRM recommendation should land directly in
        // the editable manual composer; a fresh visit starts with the simpler
        // smart-opportunity view when one is available.
        $initial_mode = $has_smart_opportunities && ! $pre_group && $pre_seg === '' && $pre_msg === '' && $pre_template_id === ''
            ? 'smart'
            : 'manual';
        $guided = ! $preview && $campaigns_enabled;
        $guide_start = $pre_group || $pre_seg !== '' || $pre_msg !== '' || isset( $_GET['campaign_error'] ) ? 'audience' : 'home';
        if ( isset( $_GET['business_category_saved'] ) ) {
            $guide_start = 'ideas';
        }
        ?>
        <div class="ss-card ss-card--lockable<?php echo $campaigns_enabled ? '' : ' is-locked'; ?>" id="nbz-campaign" aria-disabled="<?php echo $campaigns_enabled ? 'false' : 'true'; ?>"<?php if ( $guided ) : ?> data-campaign-guide="<?php echo esc_attr( $guide_start ); ?>" aria-labelledby="nbz-campaign-guide-title"<?php endif; ?>>
            <?php if ( ! $campaigns_enabled ) : ?>
                <div class="ss-card__lock" role="status">
                    <?php echo wp_kses( \Nabz\Support\Icons::get( 'lock' ), \Nabz\Support\Icons::allowed_html() ); ?>
                    <span>ارسال کمپین فعلاً غیرفعال است و به‌زودی فعال می‌شود.</span>
                </div>
            <?php endif; ?>
            <?php if ( $guided ) : ?>
                <?php self::render_companion_header(); ?>
            <?php else : ?>
            <div class="ss-card__header">
                <div>
                    <h2 class="ss-card__title"><?php echo wp_kses( \Nabz\Support\Icons::get( 'megaphone' ), \Nabz\Support\Icons::allowed_html() ); ?> ارسال پیام و کمپین <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'ارسال پیام و کمپین' ), \Nabz\Support\HelpLink::allowed_html() ); ?></h2>
                    <p class="ss-card__desc">یک مسیر را انتخاب کنید؛ لازم نیست هم‌زمان تنظیمات کمپین هوشمند و ارسال دستی را ببینید.</p>
                </div>
            </div>
            <?php endif; ?>
            <?php if ( isset( $_GET['template_saved'] ) ) : ?>
                <div class="notice notice-success is-dismissible nbz-campaign-notice"><p>قالب کمپین ذخیره شد؛ می‌توانید متنش را ویرایش کنید یا همین حالا برای مخاطب انتخاب‌شده بفرستید.</p></div>
            <?php elseif ( isset( $_GET['template_deleted'] ) ) : ?>
                <div class="notice notice-success is-dismissible nbz-campaign-notice"><p>قالب کمپین حذف شد.</p></div>
            <?php elseif ( isset( $_GET['sent'] ) ) : ?>
                <div class="notice notice-success is-dismissible nbz-campaign-notice"><p>
                    کمپین برای <strong><?php echo esc_html( number_format_i18n( (int) $_GET['sent'] ) ); ?></strong> مخاطب به صف اضافه شد.
                    <?php if ( isset( $_GET['accepted'] ) ) : ?>
                        <span>پذیرفته‌شده: <?php echo esc_html( number_format_i18n( (int) $_GET['accepted'] ) ); ?>، تکراری: <?php echo esc_html( number_format_i18n( (int) ( $_GET['duplicates'] ?? 0 ) ) ); ?>، نامعتبر: <?php echo esc_html( number_format_i18n( (int) ( $_GET['invalid'] ?? 0 ) ) ); ?>، ناقص: <?php echo esc_html( number_format_i18n( (int) ( $_GET['missing'] ?? 0 ) ) ); ?>.</span>
                    <?php endif; ?>
                </p></div>
            <?php elseif ( isset( $_GET['campaign_error'] ) ) : ?>
                <div class="notice notice-error is-dismissible nbz-campaign-notice"><p><?php echo esc_html( sanitize_text_field( (string) wp_unslash( $_GET['campaign_error'] ) ) ); ?></p></div>
            <?php endif; ?>
            <?php if ( $guided ) { $this->render_guide_controls( ! empty( $templates ) ); } ?>
            <?php if ( ! $preview ) : ?>
                <div class="nbz-campaign-guide__ideas" data-campaign-step="ideas">
                    <?php if ( ! $has_smart_opportunities ) : ?><p>هنوز پیشنهاد آماده‌ای برای مشتریان این فروشگاه نداریم.</p><?php endif; ?>
                    <?php $this->render_business_category(); ?>
                </div>
            <?php endif; ?>
            <?php $this->render_campaign_templates( $templates, $initial_mode !== 'manual' ); ?>
            <div class="nbz-campaign-mode-switch" role="tablist" aria-label="نوع ایجاد کمپین">
                <button type="button" class="nbz-campaign-mode<?php echo $initial_mode === 'smart' ? ' is-active' : ''; ?>" data-campaign-mode="smart" role="tab" aria-selected="<?php echo $initial_mode === 'smart' ? 'true' : 'false'; ?>" <?php disabled( ! $has_smart_opportunities ); ?>>
                    <?php echo wp_kses( \Nabz\Support\Icons::get( 'chart-line' ), \Nabz\Support\Icons::allowed_html() ); ?>
                    <span><b>ایجاد کمپین هوشمند</b><small>پیشنهاد آماده بر اساس مشتریان</small></span>
                </button>
                <button type="button" class="nbz-campaign-mode<?php echo $initial_mode === 'manual' ? ' is-active' : ''; ?>" data-campaign-mode="manual" role="tab" aria-selected="<?php echo $initial_mode === 'manual' ? 'true' : 'false'; ?>">
                    <?php echo wp_kses( \Nabz\Support\Icons::get( 'edit' ), \Nabz\Support\Icons::allowed_html() ); ?>
                    <span><b>ارسال پیام دستی</b><small>خودتان مخاطب و متن را انتخاب کنید</small></span>
                </button>
            </div>
            <p class="nbz-campaign-mode-hint">
                <?php echo $preview ? 'تنظیمات کمپین را مرور کنید؛ پیشنهادها، مخاطبان و هزینهٔ ارسال در پیش‌نمایش محاسبه نمی‌شوند.' : ( $has_smart_opportunities ? 'برای شروع سریع، یکی از پیشنهادهای هوشمند را انتخاب کنید؛ برای کنترل کامل، ارسال دستی را باز کنید.' : 'فعلاً پیشنهاد هوشمندی برای مشتریان قابل ارسال وجود ندارد؛ از ارسال دستی استفاده کنید.' ); ?>
            </p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" id="nbz-campaign-form" data-campaign-initial-mode="<?php echo esc_attr( $initial_mode ); ?>" data-smart-total="<?php echo esc_attr( (string) $smart_total ); ?>" data-segment-price="<?php echo esc_attr( (string) $segment_price_toman ); ?>" data-site-url="<?php echo esc_url( home_url( '/' ) ); ?>">
                <?php wp_nonce_field( 'nabz_send_campaign' ); ?>
                <input type="hidden" name="action" value="nabz_send_campaign">
                <input type="hidden" name="campaign_template_id" id="campaign_template_id" value="<?php echo esc_attr( $pre_template_id ); ?>">
                <input type="hidden" name="campaign_opportunity_id" id="campaign_opportunity_id" value="">
                <div class="nbz-campaign-mode-panel" data-campaign-mode-panel="smart" data-campaign-step="ideas"<?php echo $initial_mode === 'smart' ? '' : ' hidden'; ?>>
                    <?php $this->render_smart_campaign_intelligence( $intelligence, $preview, $guided ); ?>
                </div>
                <div class="nbz-campaign-mode-panel nbz-campaign-manual-panel" data-campaign-mode-panel="manual"<?php echo $initial_mode === 'manual' ? '' : ' hidden'; ?>>
                    <div class="nbz-campaign-manual-intro">
                        <div>
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'edit' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            <strong>ارسال پیام دستی</strong>
                            <span>مخاطب، متن و کانال را خودتان تعیین کنید.</span>
                        </div>
                    </div>
                    <div class="ss-card__body">
                    <div class="ss-field nbz-campaign-channel-field" data-campaign-step="channel">
                        <span class="ss-field__label">کانال ارسال</span>
                        <?php if ( $delivery_channels ) : ?>
                            <div class="nbz-campaign-channels" role="radiogroup" aria-label="کانال ارسال کمپین">
                                <?php foreach ( $delivery_channels as $channel ) : ?>
                                    <label class="nbz-campaign-channel">
                                        <input type="radio" name="campaign_channel" value="<?php echo esc_attr( $channel ); ?>" <?php checked( $selected_channel, $channel ); ?> required <?php disabled( ! $campaigns_enabled ); ?>>
                                        <span>
                                            <?php if ( $channel === 'sms' ) : ?>
                                                <i class="nbz-campaign-channel__sms" aria-hidden="true">SMS</i>
                                            <?php else : ?>
                                                <?php echo \Nabz\Support\MessengerBrands::mark( $channel, 30 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                            <?php endif; ?>
                                            <b><?php echo esc_html( $channel === 'sms' ? 'پیامک' : \Nabz\Support\MessengerBrands::label( $channel ) ); ?></b>
                                            <small><?php echo esc_html( $channel === 'sms' ? 'ارسال از خط خدماتی نبض' : 'ارسال از حساب متصل فروشگاه' ); ?></small>
                                            <em>انتخاب شد</em>
                                        </span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <p class="ss-field__hint">فقط کانال‌های متصل و فعال نمایش داده می‌شوند. انتخاب شما برای همین کمپین قطعی است و به کانال دیگری برنمی‌گردد.</p>
                        <?php else : ?>
                            <div class="notice notice-error inline"><p>هیچ کانال ارسال فعالی ندارید؛ پیامک را فعال کنید یا یک پیام‌رسان مجاز وصل کنید.</p></div>
                        <?php endif; ?>
                    </div>
                    <div class="nbz-applied-recommendation" data-applied-recommendation data-campaign-step="audience" hidden>
                        <div><?php echo wp_kses( \Nabz\Support\Icons::get( 'check-circle' ), \Nabz\Support\Icons::allowed_html() ); ?><span><strong data-applied-recommendation-title></strong>مخاطب و متن پیشنهادی در فرم قرار گرفت؛ قبل از ارسال قابل ویرایش است.</span></div>
                        <button type="button" class="button button-small" data-clear-recommendation data-nbz-confirm="پیشنهاد انتخاب‌شده از این کمپین کنار گذاشته شود؟ متن پیام و مخاطبان فعلی حفظ می‌شوند." data-nbz-confirm-title="پاک‌کردن پیشنهاد" data-nbz-confirm-button="پاک‌کردن پیشنهاد" data-nbz-confirm-danger="true">پاک‌کردن پیشنهاد</button>
                    </div>
                    <div class="ss-field" data-campaign-step="audience">
                        <div class="nbz-campaign-step-title"><b>۱</b><span><strong>انتخاب مخاطب</strong><small>مشتری‌های فروشگاه یا شماره‌های آماده</small></span></div>
                        <div class="nbz-campaign-sources" role="radiogroup" aria-label="روش انتخاب مخاطب">
                            <label class="nbz-campaign-source">
                                <input type="radio" name="audience_source" value="smart" checked <?php disabled( ! $campaigns_enabled ); ?>>
                                <span><?php echo wp_kses( \Nabz\Support\Icons::get( 'users' ), \Nabz\Support\Icons::allowed_html() ); ?><b>مشتریان فروشگاه</b><small>انتخاب با سگمنت</small></span>
                            </label>
                            <label class="nbz-campaign-source">
                                <input type="radio" name="audience_source" value="manual" <?php disabled( ! $campaigns_enabled ); ?>>
                                <span><?php echo wp_kses( \Nabz\Support\Icons::get( 'list' ), \Nabz\Support\Icons::allowed_html() ); ?><b>شماره‌های دستی</b><small>هر شماره در یک خط</small></span>
                            </label>
                            <label class="nbz-campaign-source">
                                <input type="radio" name="audience_source" value="csv" <?php disabled( ! $campaigns_enabled ); ?>>
                                <span><?php echo wp_kses( \Nabz\Support\Icons::get( 'archive' ), \Nabz\Support\Icons::allowed_html() ); ?><b>فایل CSV</b><small>خروجی نرم‌افزارها</small></span>
                            </label>
                        </div>
                    </div>

                    <div class="nbz-campaign-source-panel" data-campaign-source-panel="smart" data-campaign-step="audience">
                        <?php if ( ! empty( $saved_groups ) ) : ?>
                            <div class="ss-field">
                                <label class="ss-field__label" for="nabz-saved-audience">گروه ذخیره‌شده</label>
                                <select id="nabz-saved-audience" name="saved_audience">
                                    <option value="">از فیلترهای زیر استفاده شود</option>
                                    <?php foreach ( $saved_groups as $group ) : ?>
                                        <option value="<?php echo (int) $group['id']; ?>" <?php selected( $pre_group, (int) $group['id'] ); ?>><?php echo esc_html( $group['name'] ); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <p class="ss-field__hint">با انتخاب گروه، همین گروه مبنای ارسال می‌شود.</p>
                            </div>
                        <?php endif; ?>
                    <?php if ( $preview || array_sum( $counts ) > 0 ) : ?>
                        <div class="ss-field">
                            <label class="ss-field__label">سگمنت‌های هدف</label>
                            <div class="nbz-aud-grid">
                                <?php foreach ( Segments::catalog() as $key => $meta ) : $count = (int) ( $counts[ $key ] ?? 0 ); ?>
                                    <label class="nbz-aud-chip<?php echo $count === 0 ? ' is-disabled' : ''; ?>" style="--seg:<?php echo esc_attr( $meta['color'] ); ?>">
                                        <input type="checkbox" name="segments[]" value="<?php echo esc_attr( $key ); ?>"<?php if ( ! $preview ) : ?> data-audience-count="<?php echo esc_attr( (string) $count ); ?>"<?php endif; ?> <?php checked( $pre_seg, $key ); ?> <?php disabled( $preview || ! $campaigns_enabled || $count === 0 ); ?>>
                                        <span><?php echo esc_html( $meta['label'] ); ?> <b>(<?php echo $preview ? '—' : esc_html( number_format_i18n( $count ) ); ?>)</b></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ( $preview ) : ?>
                        <p class="ss-field__hint">تگ‌ها، فیلترهای مشتریان و تعداد مخاطبان پس از فعال‌سازی پریمیوم از داده‌های واقعی فروشگاه دریافت می‌شوند.</p>
                    <?php endif; ?>
                    <?php if ( ! empty( $tags ) ) : ?>
                        <div class="ss-field">
                            <label class="ss-field__label">تگ‌ها</label>
                            <div class="nbz-aud-grid">
                                <?php foreach ( $tags as $tag => $count ) : ?>
                                    <label class="nbz-aud-chip" style="--seg:#64748b">
                                        <input type="checkbox" name="tags[]" value="<?php echo esc_attr( $tag ); ?>" data-audience-count="<?php echo esc_attr( (string) $count ); ?>" <?php disabled( ! $campaigns_enabled ); ?>>
                                        <span><?php echo esc_html( $tag ); ?> <b>(<?php echo (int) $count; ?>)</b></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ( ! empty( $custom_fields ) ) : ?>
                        <div class="ss-field">
                            <label class="ss-field__label">فیلدهای ثبت‌نام</label>
                            <div class="nbz-campaign-custom-grid">
                                <?php foreach ( $custom_fields as $field ) : ?>
                                    <label class="nbz-campaign-custom-field">
                                        <span><?php echo esc_html( $field['label'] ); ?></span>
                                        <select name="custom_filters[<?php echo esc_attr( $field['key'] ); ?>]" data-campaign-custom-filter <?php disabled( ! $campaigns_enabled ); ?>>
                                            <option value="">همه گزینه‌ها</option>
                                            <?php foreach ( $field['options'] as $option ) : ?>
                                                <option value="<?php echo esc_attr( $option['value'] ); ?>" data-audience-count="<?php echo esc_attr( (string) (int) $option['count'] ); ?>" <?php disabled( (int) $option['count'] === 0 ); ?>>
                                                    <?php echo esc_html( $option['value'] ); ?> (<?php echo esc_html( number_format_i18n( (int) $option['count'] ) ); ?>)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                            <p class="ss-field__hint">چند فیلد با رابطه «و» ترکیب می‌شوند؛ مثلاً شهر تهران و لاین مژه و ابرو. سگمنت‌ها و تگ‌ها ابتدا با رابطه «یا» انتخاب و سپس با این فیلترها محدود می‌شوند.</p>
                        </div>
                    <?php endif; ?>
                    <p class="ss-field__hint nbz-campaign-all-hint">اگر فیلتری انتخاب نشود، همه مشتریان دارای شماره معتبر انتخاب می‌شوند.</p>
                    </div>

                    <div class="nbz-campaign-source-panel" data-campaign-source-panel="manual" data-campaign-step="audience"<?php echo $preview ? '' : ' hidden'; ?>>
                        <div class="ss-field">
                            <label class="ss-field__label" for="campaign_numbers">داده‌های گیرندگان</label>
                            <textarea id="campaign_numbers" name="campaign_numbers" rows="7" dir="ltr" inputmode="text" placeholder="09121234567&#9;علی&#9;TRK-123&#10;۰۹۱۲۱۲۳۴۵۶۸&#9;سارا&#9;TRK-456" <?php disabled( ! $campaigns_enabled ); ?>></textarea>
                            <p class="ss-field__hint">هر ردیف یک گیرنده است. ستون اول شماره و ستون‌های بعدی به‌ترتیب متغیرهای متن هستند؛ برای جداکردن ستون‌ها Tab، کاما یا سمی‌کالن بزنید.</p>
                        </div>
                        <div class="nbz-recipient-stats" data-recipient-stats aria-live="polite">
                            <span>پذیرفته‌شده <strong data-stat-accepted><?php echo $preview ? '—' : '۰'; ?></strong></span>
                            <span>تکراری <strong data-stat-duplicates><?php echo $preview ? '—' : '۰'; ?></strong></span>
                            <span>نامعتبر <strong data-stat-invalid><?php echo $preview ? '—' : '۰'; ?></strong></span>
                            <span>ناقص <strong data-stat-missing><?php echo $preview ? '—' : '۰'; ?></strong></span>
                        </div>
                        <small class="nbz-campaign-row-status" data-campaign-row-status aria-live="polite"></small>
                    </div>

                    <div class="nbz-campaign-source-panel" data-campaign-source-panel="csv" data-campaign-step="audience"<?php echo $preview ? '' : ' hidden'; ?>>
                        <div class="ss-field">
                            <label class="ss-field__label" for="campaign_csv">فایل شماره‌ها</label>
                            <label class="nbz-campaign-file" for="campaign_csv">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'archive' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                <span><b data-campaign-file-name>انتخاب فایل CSV</b><small>تا ۲ مگابایت؛ ستون اول شماره و ستون‌های بعدی متغیرها هستند</small></span>
                            </label>
                            <input type="file" id="campaign_csv" name="campaign_csv" accept=".csv,text/csv" <?php disabled( ! $campaigns_enabled ); ?>>
                        </div>
                        <div class="nbz-recipient-stats" data-recipient-stats aria-live="polite">
                            <span>پذیرفته‌شده <strong data-stat-accepted><?php echo $preview ? '—' : '۰'; ?></strong></span>
                            <span>تکراری <strong data-stat-duplicates><?php echo $preview ? '—' : '۰'; ?></strong></span>
                            <span>نامعتبر <strong data-stat-invalid><?php echo $preview ? '—' : '۰'; ?></strong></span>
                            <span>ناقص <strong data-stat-missing><?php echo $preview ? '—' : '۰'; ?></strong></span>
                        </div>
                        <small class="nbz-campaign-row-status" data-campaign-row-status aria-live="polite"></small>
                    </div>

                    <?php if ( $guided ) : ?>
                        <div class="ss-field" data-campaign-step="audience">
                            <?php $this->render_frequency_cap( (int) ( $intelligence['frequency_cap_hours'] ?? 72 ) ); ?>
                        </div>
                    <?php endif; ?>
                    <div class="ss-field" data-campaign-step="message">
                        <div class="nbz-campaign-step-title"><b>۲</b><span><strong>نوشتن پیام</strong><small>یک متن کوتاه بنویسید و در صورت نیاز لینک اضافه کنید</small></span></div>
                        <label class="ss-field__label" for="campaign_message">متن پیام</label>
                        <textarea id="campaign_message" dir="rtl" rows="5" maxlength="500" name="campaign_message" required placeholder="پیام کمپین را بنویسید…" <?php disabled( ! $campaigns_enabled ); ?>><?php echo esc_textarea( $pre_msg ); ?></textarea>
                        <div class="nbz-campaign-variables" aria-label="متغیرهای قابل استفاده">
                            <span>درج متغیر:</span>
                            <button type="button" class="button" data-campaign-token="{customer_name}">{customer_name}</button>
                            <button type="button" class="button" data-campaign-token="{link}">{link}</button>
                            <small>متغیر سفارشی را با نام انگلیسی داخل آکولاد بنویسید؛ مثل <code>{tracking_code}</code>.</small>
                        </div>
                        <div class="nbz-campaign-template-editor" data-campaign-template-editor>
                            <div class="nbz-campaign-template-editor__fields">
                                <label class="ss-field__label" for="campaign_template_name">ذخیره در قالب‌ها</label>
                                <input type="text" id="campaign_template_name" name="campaign_template_name" value="<?php echo esc_attr( $pre_template_name ); ?>" maxlength="80" placeholder="مثلاً تخفیف بازگشت مشتری" autocomplete="off">
                            </div>
                            <div class="nbz-campaign-template-editor__actions">
                                <button type="submit" class="button" name="save_campaign_template" value="1" data-campaign-template-save formnovalidate><?php echo wp_kses( \Nabz\Support\Icons::get( 'saved' ), \Nabz\Support\Icons::allowed_html() ); ?> <span data-campaign-template-save-label><?php echo $pre_template_id !== '' ? 'به‌روزرسانی قالب' : 'ذخیره قالب'; ?></span></button>
                                <button type="button" class="button" data-campaign-template-cancel<?php echo $pre_template_id === '' ? ' hidden' : ''; ?>>لغو ویرایش</button>
                            </div>
                            <p class="ss-field__hint">فقط متن پیام ذخیره می‌شود؛ مخاطب، فیلترها و فایل CSV بخشی از قالب نیستند.</p>
                        </div>
                        <p class="ss-field__hint">نام مشتری هنگام ارسال جایگزین می‌شود. برای شماره‌های دستی بدون نام، عبارت «مشتری عزیز» استفاده می‌شود. متغیرهای سفارشی از ستون‌های بعد از شماره در همان ترتیب متن خوانده می‌شوند.</p>
                    </div>

                    <div class="nbz-campaign-data-guide" data-campaign-data-guide data-campaign-step="message" hidden>
                        <div class="nbz-campaign-data-guide__head">
                            <strong>ترتیب داده‌های شخصی‌سازی</strong>
                            <span>شماره همیشه ستون اول است؛ بقیه ستون‌ها دقیقاً با این ترتیب خوانده می‌شوند.</span>
                        </div>
                        <div class="nbz-campaign-data-guide__tokens" data-campaign-variable-order></div>
                        <div class="nbz-campaign-data-guide__example" dir="ltr" data-campaign-data-example></div>
                        <p class="ss-field__hint" data-campaign-smart-warning hidden>این متغیرها برای هر شماره مقدار جدا می‌خواهند؛ روش «ورود شماره‌ها» یا «فایل CSV» را انتخاب کنید.</p>
                    </div>

                    <div class="ss-field nbz-campaign-link-field" data-campaign-step="destination">
                        <label class="ss-field__label" for="campaign_url">لینک مقصد <span>اختیاری</span></label>
                        <input type="url" id="campaign_url" name="campaign_url" dir="ltr" inputmode="url" value="<?php echo $pre_group ? esc_attr( home_url( '/' ) ) : ''; ?>" placeholder="<?php echo esc_attr( home_url( '/offer/' ) ); ?>" <?php disabled( ! $campaigns_enabled ); ?>>
                        <p class="ss-field__hint">فقط یک صفحه از همین سایت؛ نبض لینک را پیش از ارسال کوتاه می‌کند. اگر {link} را درج نکنید، لینک خودکار به انتهای پیام اضافه می‌شود.</p>
                    </div>

                    <div class="nbz-campaign-guide__review" data-campaign-review hidden>
                        <h4>متن پیام</h4>
                        <p data-campaign-review-text></p>
                        <dl>
                            <div><dt>کانال ارسال</dt><dd data-campaign-review-channel></dd></div>
                            <div data-campaign-review-link-row><dt>لینک مقصد</dt><dd><bdi dir="ltr" data-campaign-review-link></bdi></dd></div>
                        </dl>
                    </div>
                    <div class="nbz-campaign-estimate" data-campaign-step="review" aria-live="polite">
                        <span>مخاطب <strong data-estimate-recipients><?php echo $preview ? '—' : esc_html( number_format_i18n( $smart_total ) ); ?></strong></span>
                        <span>حذف‌شده به‌دلیل فاصلهٔ ارسال <strong data-estimate-suppressed><?php echo $preview ? '—' : '۰'; ?></strong></span>
                        <span data-estimate-sms-only>تعداد بخش هر پیام <strong data-estimate-segments><?php echo $preview ? '—' : '۱'; ?></strong></span>
                        <span><span data-estimate-unit-label>هزینهٔ هر بخش</span> <strong data-estimate-unit-price><?php echo $preview ? '—' : esc_html( number_format_i18n( $segment_price_toman ) ) . ' تومان'; ?></strong></span>
                        <span class="nbz-campaign-estimate__total">هزینه برآوردی <strong data-estimate-cost><?php echo $preview ? '—' : esc_html( number_format_i18n( $smart_total * $segment_price_toman ) ) . ' تومان'; ?></strong></span>
                    </div>
                    <p class="nbz-campaign-preview-status" data-campaign-preview-status data-campaign-step="review" aria-live="polite"></p>
                </div>
                    <div class="ss-card__footer" data-campaign-step="review">
                        <button type="submit" class="button button-primary" <?php disabled( ! $campaigns_enabled || ! $delivery_channels ); ?>><?php echo wp_kses( \Nabz\Support\Icons::get( 'controls-play' ), \Nabz\Support\Icons::allowed_html() ); ?> افزودن کمپین به صف</button>
                    </div>
                </div>
            </form>
            <?php if ( $guided ) : ?>
                <div class="nbz-campaign-guide__actions nbz-campaign-guide__navigation" data-campaign-navigation hidden>
                    <p data-campaign-step-error role="alert" hidden></p>
                    <button type="button" class="button button-primary" data-campaign-next>ادامه</button>
                    <button type="button" class="button" data-campaign-back>بازگشت</button>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_frequency_cap( int $hours ): void {
        ?>
        <label class="nbz-smart-cap">
            <span>حداقل فاصلهٔ پیام تبلیغاتی</span>
            <span><input type="number" name="frequency_cap_hours" id="campaign_frequency_cap_hours" min="0" max="720" value="<?php echo esc_attr( (string) $hours ); ?>"> ساعت</span>
            <small>صفر یعنی بدون محدودیت.</small>
        </label>
        <?php
    }

    /**
     * Basalam-style smart opportunity layer backed by this WooCommerce shop's
     * own order/RFM data. Buttons prepare the real campaign form via JS.
     *
     * @param array<string,mixed> $intelligence
     */
    private function render_smart_campaign_intelligence( array $intelligence, bool $preview, bool $guided ): void {
        if ( $preview ) {
            ?>
            <section class="nbz-smart-campaign">
                <h2>فرصت‌های هوشمند برای فروش بعدی</h2>
                <p>تحلیل سفارش‌ها و پیشنهاد کمپین در پیش‌نمایش اجرا نمی‌شود؛ پس از فعال‌سازی پریمیوم، پیشنهادها و گزارش‌ها بر اساس داده‌های واقعی فروشگاه نمایش داده می‌شوند.</p>
                <?php $this->render_frequency_cap( (int) ( $intelligence['frequency_cap_hours'] ?? 72 ) ); ?>
            </section>
            <?php
            return;
        }
        $profile       = (array) ( $intelligence['profile'] ?? [] );
        $primary       = (array) ( $profile['primary_category'] ?? [] );
        $opportunities = (array) ( $intelligence['opportunities'] ?? [] );
        $objectives    = (array) ( $intelligence['objectives'] ?? [] );
        $methodology   = (array) ( $intelligence['methodology'] ?? [] );
        $cap_hours     = (int) ( $intelligence['frequency_cap_hours'] ?? 72 );
        $profile_label = (string) ( $primary['source'] ?? '' ) === 'admin'
            ? 'دسته‌بندی ثبت‌شده در ادمین'
            : 'حوزهٔ تشخیص‌داده‌شده';
        // If every generated opportunity lacks a valid recipient, do not leave
        // an empty smart-campaign panel on the page. Manual campaigns remain
        // available in the composer below.
        if ( empty( $opportunities ) ) {
            return;
        }
        ?>
        <section class="nbz-smart-campaign" aria-labelledby="nbz-smart-campaign-title">
            <div class="nbz-smart-hero">
                <div>
                    <span class="nbz-smart-badge"><?php echo wp_kses( \Nabz\Support\Icons::get( 'chart-line' ), \Nabz\Support\Icons::allowed_html() ); ?> <?php echo $preview ? 'نمونهٔ تحلیل فروشگاه' : 'تحلیل زندهٔ فروشگاه'; ?></span>
                    <h2 id="nbz-smart-campaign-title">فرصت‌های هوشمند برای فروش بعدی</h2>
                    <p><?php echo $preview ? 'نمونهٔ رابط تحلیل سفارش‌ها، محصولات و رفتار خرید؛ تحلیل واقعی در پریمیوم اجرا می‌شود.' : 'نبض سفارش‌های واقعی، ترکیب محصولات و رفتار خرید مشتریان را بررسی کرده و بهترین اقدام‌های قابل ارسال را آماده کرده است.'; ?></p>
                </div>
                <div class="nbz-smart-profile">
                    <span><?php echo esc_html( $profile_label ); ?></span>
                    <strong><?php echo esc_html( (string) ( $primary['name'] ?? 'فروشگاه عمومی' ) ); ?></strong>
                    <small><?php echo esc_html( number_format_i18n( (int) ( $profile['orders_analyzed'] ?? 0 ) ) ); ?> سفارش و <?php echo esc_html( number_format_i18n( (int) ( $profile['products_analyzed'] ?? 0 ) ) ); ?> محصول بررسی شد</small>
                </div>
            </div>

            <div class="nbz-smart-snapshot">
                <div><span>سفارش پرداخت‌شدهٔ بررسی‌شده</span><strong><?php echo esc_html( number_format_i18n( (int) ( $profile['orders_analyzed'] ?? 0 ) ) ); ?></strong></div>
                <div><span>محصول فروخته‌شدهٔ یکتا</span><strong><?php echo esc_html( number_format_i18n( (int) ( $profile['products_analyzed'] ?? 0 ) ) ); ?></strong></div>
                <div><span>میانگین مبلغ سفارش</span><strong><?php echo esc_html( Money::price( (float) ( $profile['average_order_value'] ?? 0 ) ) ); ?></strong></div>
                <div><span>حداقل فاصلهٔ پیام تبلیغاتی</span><strong><?php echo esc_html( number_format_i18n( $cap_hours ) ); ?> ساعت</strong></div>
            </div>

            <?php if ( ! empty( $profile['category_mix'] ) ) : ?>
                <div class="nbz-smart-category-mix" aria-label="ترکیب دسته‌های فروخته‌شده">
                    <span>ترکیب دسته‌های واقعاً فروخته‌شده</span>
                    <?php foreach ( array_slice( (array) $profile['category_mix'], 0, 4 ) as $category ) : ?>
                        <div><b><?php echo esc_html( (string) $category['name'] ); ?></b><i style="--mix:<?php echo esc_attr( (string) (int) $category['share'] ); ?>%"></i><small><?php echo esc_html( number_format_i18n( (int) $category['share'] ) ); ?>٪</small></div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="nbz-smart-goals">
                <div><span>هدف کمپین</span><h3>الان می‌خواهید چه نتیجه‌ای بگیرید؟</h3><p>انتخاب هدف، فرصت‌های مرتبط را بالاتر می‌آورد.</p></div>
                <div role="list" data-campaign-goals>
                    <button type="button" class="is-active" data-campaign-goal="" aria-pressed="true">بهترین فرصت‌ها</button>
                    <?php foreach ( $objectives as $objective ) : ?>
                        <button type="button" data-campaign-goal="<?php echo esc_attr( (string) $objective['key'] ); ?>" aria-pressed="false" title="<?php echo esc_attr( (string) $objective['description'] ); ?>"><?php echo esc_html( (string) $objective['title'] ); ?></button>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="nbz-recommendation-list" data-recommendation-list>
                <?php foreach ( $opportunities as $index => $item ) :
                    $audience   = (array) $item['audience'];
                    $prediction = (array) $item['prediction'];
                    $available  = ! empty( $item['available'] );
                    $confidence = $prediction['confidence'] === 'medium' ? 'اطمینان متوسط' : 'دادهٔ اولیه';
                ?>
                    <article class="nbz-recommendation-card<?php echo $index === 0 ? ' is-featured' : ''; ?><?php echo ! $available ? ' is-unavailable' : ''; ?>" data-recommendation-card data-objective="<?php echo esc_attr( (string) $item['objective'] ); ?>" data-base-score="<?php echo esc_attr( (string) (int) $item['score'] ); ?>" data-score="<?php echo esc_attr( (string) (int) $item['score'] ); ?>" data-available="<?php echo $available ? '1' : '0'; ?>">
                        <header>
                            <div><span class="nbz-opportunity-score" title="امتیاز اولویت‌بندی این پیشنهاد است، نه احتمال قطعی فروش."><b><?php echo esc_html( number_format_i18n( (int) $item['score'] ) ); ?></b> امتیاز اولویت</span><?php if ( ! empty( $item['category_specific'] ) ) : ?><span class="nbz-smart-category-badge">ویژهٔ صنف شما</span><?php endif; ?></div>
                            <h3><?php echo esc_html( (string) $item['title'] ); ?></h3>
                            <p><?php echo esc_html( (string) $item['why'] ); ?></p>
                            <?php if ( ! $available ) : ?><div class="nbz-opportunity-unavailable"><?php echo wp_kses( \Nabz\Support\Icons::get( 'warning' ), \Nabz\Support\Icons::allowed_html() ); ?><span><?php echo esc_html( (string) $item['availability_note'] ); ?></span></div><?php endif; ?>
                        </header>
                        <div class="nbz-recommendation-metrics">
                            <div><span>مخاطب مطابق</span><strong><?php echo esc_html( number_format_i18n( (int) $audience['matched'] ) ); ?></strong></div>
                            <div><span>قابل ارسال</span><strong><?php echo esc_html( number_format_i18n( (int) $audience['reachable'] ) ); ?></strong><small><?php echo esc_html( number_format_i18n( (int) $audience['suppressed'] ) ); ?> نفر به‌دلیل فاصلهٔ ارسال کنار گذاشته شدند</small></div>
                            <div><span>موفقیت برآوردی</span><strong><?php echo esc_html( number_format_i18n( (float) $prediction['rate_low'], 1 ) ); ?> تا <?php echo esc_html( number_format_i18n( (float) $prediction['rate_high'], 1 ) ); ?>٪</strong><small><?php echo esc_html( $confidence ); ?></small></div>
                            <div><span>درآمد منتسب احتمالی</span><strong><?php echo esc_html( Money::price( (float) $prediction['revenue_low'] ) ); ?><br>تا <?php echo esc_html( Money::price( (float) $prediction['revenue_high'] ) ); ?></strong></div>
                        </div>
                        <div class="nbz-recommendation-context">
                            <div><?php echo wp_kses( \Nabz\Support\Icons::get( 'clock' ), \Nabz\Support\Icons::allowed_html() ); ?><span><b>زمان مناسب</b><?php echo esc_html( (string) $item['timing'] ); ?></span></div>
                            <div><?php echo wp_kses( \Nabz\Support\Icons::get( 'tag' ), \Nabz\Support\Icons::allowed_html() ); ?><span><b>آفر پیشنهادی</b><?php echo esc_html( (string) $item['offer'] ); ?></span></div>
                        </div>
                        <div class="nbz-recommendation-rule"><span><?php echo esc_html( Segments::label( (string) $item['segment'] ) ); ?></span><span><?php echo esc_html( number_format_i18n( (int) $audience['matched'] ) ); ?> مخاطب منطبق</span></div>
                        <details class="nbz-opportunity-why">
                            <summary>چرا این پیشنهاد و چه کسانی حذف می‌شوند؟</summary>
                            <div><p><b>چرا الان:</b> <?php echo esc_html( (string) $item['why_now'] ); ?></p><p><b>چرا این مخاطب:</b> <?php echo esc_html( (string) $item['why_audience'] ); ?></p><p><b>سقف هزینهٔ یک‌بخشی:</b> <?php echo esc_html( number_format_i18n( (int) $item['cost_toman'] ) ); ?> تومان</p><ul><?php foreach ( (array) $item['exclusions'] as $exclusion ) : ?><li><?php echo esc_html( (string) $exclusion ); ?></li><?php endforeach; ?></ul></div>
                        </details>
                        <footer>
                            <span><?php echo esc_html( (string) $prediction['disclaimer'] ); ?></span>
                            <button type="button" class="button button-primary" data-use-recommendation="<?php echo esc_attr( (string) $item['id'] ); ?>" data-recommendation-title="<?php echo esc_attr( (string) $item['title'] ); ?>" data-recommendation-segment="<?php echo esc_attr( (string) $item['segment'] ); ?>" data-recommendation-message="<?php echo esc_attr( (string) $item['message'] ); ?>" data-recommendation-destination="<?php echo esc_url( (string) $item['destination'] ); ?>" <?php disabled( ! $available ); ?>>آماده‌سازی کمپین</button>
                        </footer>
                    </article>
                <?php endforeach; ?>
            </div>

            <details class="nbz-smart-settings">
                <summary><span><?php echo wp_kses( \Nabz\Support\Icons::get( 'shield' ), \Nabz\Support\Icons::allowed_html() ); ?><strong>فاصلهٔ ارسال پیام‌های تبلیغاتی و روش محاسبه</strong></span><span>شفافیت پیشنهادها</span></summary>
                <div>
                    <?php if ( ! $guided ) { $this->render_frequency_cap( $cap_hours ); } ?>
                    <div class="nbz-smart-method"><p><?php echo esc_html( (string) ( $methodology['summary'] ?? '' ) ); ?></p><ul><?php foreach ( (array) ( $methodology['points'] ?? [] ) as $point ) : ?><li><?php echo wp_kses( \Nabz\Support\Icons::get( 'check-circle' ), \Nabz\Support\Icons::allowed_html() ); ?><span><?php echo esc_html( (string) $point ); ?></span></li><?php endforeach; ?></ul></div>
                </div>
            </details>
        </section>
        <?php
    }

    /**
     * Render merchant-authored message templates. A template intentionally
     * contains only copy: audience filters, recipient lists and CSV files are
     * campaign-specific and must never be silently reused.
     *
     * @param array<int,array{id:string,name:string,message:string,created_at:int,updated_at:int}> $templates
     */
    private function render_campaign_templates( array $templates, bool $hidden = false ): void {
        ?>
        <section class="nbz-campaign-templates<?php echo empty( $templates ) ? ' is-empty' : ''; ?>" data-campaign-templates data-campaign-step="templates" aria-labelledby="nbz-campaign-templates-title"<?php echo $hidden ? ' hidden' : ''; ?>>
            <div class="nbz-campaign-templates__head">
                <div>
                    <h3 id="nbz-campaign-templates-title">قالب‌های ذخیره‌شده</h3>
                    <p>روی هر قالب بزنید تا متن آن در ویرایشگر قرار بگیرد و قبل از ارسال تغییرش دهید.</p>
                </div>
                <span class="nbz-campaign-templates__count"><?php echo esc_html( number_format_i18n( count( $templates ) ) ); ?> قالب</span>
            </div>
            <?php if ( empty( $templates ) ) : ?>
                <div class="nbz-campaign-templates__empty">هنوز قالبی ذخیره نشده است. متن کمپین را بنویسید و «ذخیره قالب» را بزنید.</div>
            <?php else : ?>
                <div class="nbz-campaign-templates__list">
                    <?php foreach ( $templates as $template ) : ?>
                        <article class="nbz-campaign-template" data-campaign-template>
                            <button type="button" class="nbz-campaign-template__load" data-campaign-template-load data-template-id="<?php echo esc_attr( $template['id'] ); ?>" data-template-name="<?php echo esc_attr( $template['name'] ); ?>" data-template-message="<?php echo esc_attr( $template['message'] ); ?>">
                                <span class="nbz-campaign-template__identity">
                                    <strong><?php echo esc_html( $template['name'] ); ?></strong>
                                    <small><?php echo esc_html( $template['message'] ); ?></small>
                                </span>
                                <span class="nbz-campaign-template__use">استفاده</span>
                            </button>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="nbz-campaign-template__delete-form" data-nbz-confirm="این قالب حذف شود؟" data-nbz-confirm-title="حذف قالب" data-nbz-confirm-button="حذف قالب" data-nbz-confirm-danger="true">
                                <?php wp_nonce_field( 'nabz_delete_campaign_template_' . $template['id'] ); ?>
                                <input type="hidden" name="action" value="nabz_delete_campaign_template">
                                <input type="hidden" name="campaign_template_id" value="<?php echo esc_attr( $template['id'] ); ?>">
                                <button type="submit" class="button-link-delete" data-campaign-template-delete aria-label="حذف قالب <?php echo esc_attr( $template['name'] ); ?>">حذف</button>
                            </form>
                        </article>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php
    }


}
