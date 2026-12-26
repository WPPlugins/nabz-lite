<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use Nabz\Admin\AccountGate;
use Nabz\Admin\Views\CampaignView;
use Nabz\Auth\BusinessAccount;
use Nabz\Crm\CampaignAudiences;
use Nabz\Crm\CampaignInput;
use Nabz\Crm\CampaignContactPolicy;
use Nabz\Settings\Options;
use Nabz\Crm\CampaignIntelligence;
use Nabz\Crm\CampaignSignup;
use Nabz\Events\Helpers;
use Nabz\Product\Features;
use Nabz\Sms\GatewaySettings;

final class CampaignsPage {
    public const SLUG = 'nabz-campaigns';
    private const SHOW_AUDIENCE_MANAGEMENT = false;
    private const ACTION = 'nabz_manage_campaign_audience';

    private ?MessagesPage $messages;

    public function __construct( ?MessagesPage $messages ) {
        $this->messages = $messages;
    }

    public static function url( array $args = [] ): string {
        return add_query_arg( [ 'page' => self::SLUG ] + $args, admin_url( 'admin.php' ) );
    }

    public function redirect_hidden_audiences(): void {
        if ( ! self::SHOW_AUDIENCE_MANAGEMENT && ( $_GET['view'] ?? '' ) === 'audiences' ) {
            wp_safe_redirect( self::url() );
            exit;
        }
    }

    private static function preview_key( string $ticket ): string {
        return 'nabz_audience_' . get_current_user_id() . '_' . $ticket;
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $premium = Features::available( Features::SMART_CAMPAIGNS );
        $connected = BusinessAccount::is_authenticated() || GatewaySettings::ready();
        $show_audiences = self::SHOW_AUDIENCE_MANAGEMENT && ( $_GET['view'] ?? '' ) === 'audiences';
        ?>
        <div class="wrap"><hr class="wp-header-end"><div class="nabz-wrap">
            <div class="ss-header"><div>
                <h1 class="ss-header__title">کمپین‌ساز نبض</h1>
            </div></div>
            <nav class="ss-tabs" aria-label="کمپین‌ساز نبض">
                <a class="ss-tab<?php echo $show_audiences ? '' : ' is-active'; ?>" href="<?php echo esc_url( self::url() ); ?>">ساخت کمپین</a>
                <?php if ( self::SHOW_AUDIENCE_MANAGEMENT ) : ?>
                    <a class="ss-tab<?php echo $show_audiences ? ' is-active' : ''; ?>" href="<?php echo esc_url( self::url( [ 'view' => 'audiences' ] ) ); ?>">مخاطبان و گروه‌ها</a>
                <?php endif; ?>
                <a class="ss-tab" href="<?php echo esc_url( admin_url( 'admin.php?page=nabz-analytics' ) ); ?>">نتیجهٔ ارسال‌ها</a>
            </nav>
            <?php if ( $show_audiences ) : ?>
                <?php $this->render_audiences(); ?>
            <?php elseif ( $premium && $connected && $this->messages ) : ?>
                <?php $this->messages->render_campaign_section(); ?>
            <?php else : ?>
                <?php $this->render_opportunity(); ?>
                <?php if ( $premium ) { AccountGate::render( true ); } ?>
            <?php endif; ?>
        </div></div>
        <?php
    }

    private function render_opportunity(): void {
        $group_id = isset( $_GET['group'] ) ? absint( $_GET['group'] ) : 0;
        $group = $group_id ? CampaignAudiences::group( $group_id ) : null;
        if ( $group ) {
            $recipients = CampaignAudiences::recipients( $group );
            $hours = (int) Options::get( 'campaign_frequency_cap_hours', 72 );
            $count = ( new CampaignContactPolicy() )->apply( $recipients, $hours )['eligible_count'];
            $over_limit = count( $recipients ) > CampaignInput::MAX_RECIPIENTS;
            $opportunity = $count ? [
                'title' => $group['name'],
                'audience' => [ 'reachable' => $count ],
                'why' => $over_limit ? 'این گروه بیش از ۵٬۰۰۰ نفر دارد. فیلتر محدودتری بسازید.' : 'انتخاب‌شده از گروه ذخیره‌شدهٔ فروشگاه.',
                'message' => '{customer_name} عزیز، از دیدن دوبارهٔ شما خوشحال می‌شویم. به فروشگاه {site_name} سر بزنید: {link}',
            ] : null;
            $this->opportunity_card( $opportunity, ! $over_limit );
            return;
        }
        if ( ! $this->messages ) {
            $this->opportunity_card( null, true );
            return;
        }
        $analysis = ( new CampaignIntelligence() )->analyze();
        $ready = array_values( array_filter( $analysis['opportunities'], static fn( array $item ): bool => $item['available'] ) );
        $this->opportunity_card( $ready[0] ?? null, true );
    }

    private function opportunity_card( ?array $opportunity, bool $can_upgrade ): void {
        ?>
        <section class="ss-card nbz-campaign-guide" aria-labelledby="nbz-campaign-guide-title">
            <?php CampaignView::render_companion_header(); ?>
            <div class="ss-card__body">
            <h3 class="nbz-campaign-guide__prompt">فرصت اولین کمپین</h3>
            <?php if ( $opportunity ) : ?>
                <h4><?php echo esc_html( $opportunity['title'] ); ?></h4>
                <p><strong><?php echo esc_html( number_format_i18n( $opportunity['audience']['reachable'] ) ); ?></strong> مشتری با شمارهٔ قابل‌ارسال در این گروه</p>
                <p><?php echo esc_html( $opportunity['why'] ); ?></p>
                <label for="nabz-first-campaign-text">پیش‌نویس پیام</label>
                <textarea id="nabz-first-campaign-text" class="large-text" rows="3" readonly><?php echo esc_textarea( $opportunity['message'] ); ?></textarea>
                <?php if ( $can_upgrade && ! Features::premium_active() ) : ?>
                    <a class="button button-primary" href="<?php echo esc_url( Features::upgrade_url( Features::SMART_CAMPAIGNS ) ); ?>">فعال‌سازی برای اجرای کمپین</a>
                <?php endif; ?>
            <?php else : ?>
                <?php if ( ! self::SHOW_AUDIENCE_MANAGEMENT ) : ?>
                    <p>فعلاً پیش‌نویس آماده‌ای برای اولین کمپین در دسترس نیست.</p>
                <?php elseif ( $this->messages ) : ?>
                    <p>هنوز گروه آمادهٔ ارسال از سفارش‌های این فروشگاه پیدا نشد. داده‌های خرید را در بخش مشتریان بررسی کنید یا مخاطبان خودتان را اضافه کنید.</p>
                <?php else : ?>
                    <p>برای دیدن پیش‌نویس کمپین، از میان مخاطبان فروشگاه یک گروه بسازید.</p>
                <?php endif; ?>
                <?php if ( self::SHOW_AUDIENCE_MANAGEMENT ) : ?>
                    <a class="button" href="<?php echo esc_url( self::url( [ 'view' => 'audiences' ] ) ); ?>">افزودن مخاطب</a>
                <?php endif; ?>
            <?php endif; ?>
        </div></section>
        <?php
    }

    private function fields( string $operation ): void {
        wp_nonce_field( self::ACTION );
        echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
        echo '<input type="hidden" name="operation" value="' . esc_attr( $operation ) . '">';
    }

    private function render_audiences(): void {
        $action = admin_url( 'admin-post.php' );
        $ticket = isset( $_GET['preview'] ) ? sanitize_key( wp_unslash( $_GET['preview'] ) ) : '';
        $preview = $ticket !== '' ? get_transient( self::preview_key( $ticket ) ) : false;
        $notice = isset( $_GET['audience_notice'] ) ? sanitize_key( wp_unslash( $_GET['audience_notice'] ) ) : '';
        $messages = [
            'saved' => 'مخاطبان ذخیره شدند.',
            'group' => 'گروه مخاطبان ذخیره شد.',
            'deleted' => 'گروه حذف شد.',
            'permission' => 'وضعیت اجازهٔ ارسال ذخیره شد.',
            'empty' => 'شمارهٔ معتبر پیدا نشد. شماره باید در ستون اول باشد.',
            'invalid' => 'ورودی کامل یا معتبر نیست. تاریخ یا شماره را بررسی کنید.',
            'expired' => 'پیش‌نمایش منقضی شده است. دوباره فایل یا شماره‌ها را وارد کنید.',
            'database' => 'ذخیره انجام نشد. دوباره تلاش کنید.',
        ];
        if ( isset( $messages[ $notice ] ) ) {
            printf( '<p role="status" class="notice inline"><span>%s</span></p>', esc_html( $messages[ $notice ] ) );
        }
        ?>
        <section class="ss-card"><div class="ss-card__body">
            <h2>افزودن مخاطب</h2>
            <?php if ( is_array( $preview ) ) : ?>
                <p>معتبر <?php echo esc_html( number_format_i18n( $preview['accepted'] ) ); ?> · تکراری <?php echo esc_html( number_format_i18n( $preview['duplicates'] ) ); ?> · از قبل ذخیره‌شده <?php echo esc_html( number_format_i18n( $preview['existing'] ) ); ?> · نامعتبر <?php echo esc_html( number_format_i18n( $preview['invalid'] ) ); ?>
                <?php if ( $preview['truncated'] ) : ?> · خارج از سقف <?php echo esc_html( number_format_i18n( $preview['truncated'] ) ); ?><?php endif; ?></p>
                <form method="post" action="<?php echo esc_url( $action ); ?>">
                    <?php $this->fields( 'save' ); ?>
                    <input type="hidden" name="ticket" value="<?php echo esc_attr( $ticket ); ?>">
                    <p><label><input type="checkbox" name="allowed" value="1"> اجازهٔ پیام تبلیغاتی برای این مخاطبان ثبت شده است</label></p>
                    <button type="submit" class="button button-primary">ذخیرهٔ مخاطبان</button>
                    <a class="button" href="<?php echo esc_url( self::url( [ 'view' => 'audiences' ] ) ); ?>">ورودی دیگر</a>
                </form>
            <?php else : ?>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( $action ); ?>">
                    <?php $this->fields( 'preview' ); ?>
                    <p><label for="nabz-audience-numbers">شماره‌ها و نام اختیاری</label></p>
                    <textarea id="nabz-audience-numbers" name="numbers" class="large-text" rows="3" dir="ltr"></textarea>
                    <p><label for="nabz-audience-csv">یا فایل CSV</label> <input type="file" id="nabz-audience-csv" name="contacts_csv" accept=".csv,text/csv"></p>
                    <p>در هر سطر یا ردیف فایل، ستون اول شماره و ستون دوم نام است. سقف هر ورود ۵٬۰۰۰ شماره یا ۲ مگابایت است.</p>
                    <p><label for="nabz-audience-label">برچسب اختیاری</label> <input id="nabz-audience-label" name="label" maxlength="80" placeholder="نمایشگاه"></p>
                    <button type="submit" class="button button-primary">بررسی شماره‌ها</button>
                </form>
            <?php endif; ?>
        </div></section>
        <section class="ss-card"><div class="ss-card__body">
            <h2>گروه‌های ذخیره‌شده</h2>
            <form method="post" action="<?php echo esc_url( $action ); ?>">
                <?php $this->fields( 'group' ); ?>
                <p><label>نام گروه <input name="name" maxlength="80" required></label>
                <label>منبع <select name="source">
                    <?php foreach ( CampaignAudiences::SOURCES as $key => $label ) : ?>
                        <option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
                    <?php endforeach; ?>
                </select></label>
                <label>برچسب <input name="label" maxlength="80"></label></p>
                <p><label>رفتار خرید <select name="frequency"><option value="any">همه</option><option value="first">فقط یک خرید</option><option value="repeat">دو خرید یا بیشتر</option><option value="lead">بدون خرید</option></select></label>
                <label>از آخرین خرید حداقل <input name="min_days" type="number" min="0" max="3650" value="0" size="4"> روز گذشته</label>
                <label>حداکثر <input name="max_days" type="number" min="0" max="3650" value="0" size="4"> روز (۰ یعنی بدون سقف)</label></p>
                <button type="submit" class="button button-primary">ذخیرهٔ گروه</button>
            </form>
            <?php foreach ( CampaignAudiences::groups() as $group ) : ?>
                <div class="nbz-audience-row">
                    <strong><?php echo esc_html( $group['name'] ); ?></strong>
                    <a class="button" href="<?php echo esc_url( self::url( [ 'group' => (int) $group['id'] ] ) ); ?>">پیش‌نمایش کمپین</a>
                    <form method="post" class="nbz-audience-inline-form" action="<?php echo esc_url( $action ); ?>">
                        <?php $this->fields( 'delete_group' ); ?>
                        <input type="hidden" name="group_id" value="<?php echo (int) $group['id']; ?>">
                        <button type="submit" class="button" data-nbz-confirm="گروه حذف شود؟ مخاطبان گروه در فهرست می‌مانند.">حذف گروه</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div></section>
        <section class="ss-card"><div class="ss-card__body">
            <h2>فرم عضویت فروشگاه</h2>
            <p>لینک یا QR را در بیو، غرفه یا نمایشگاه قرار دهید. درخواست‌ها تا بررسی فروشنده در انتظار تأیید می‌مانند.</p>
            <p><a id="nabz-signup-link" href="<?php echo esc_url( CampaignSignup::url() ); ?>">باز کردن فرم عضویت</a>
                <a class="button" id="nabz-signup-qr" download="nabz-membership-qr.png" hidden>دانلود QR فرم</a></p>
            <h3>آخرین مخاطبان ذخیره‌شده</h3>
            <?php $contacts = CampaignAudiences::recent_contacts(); if ( $contacts ) : ?>
                <div class="nbz-audience-table"><table class="widefat striped">
                    <thead><tr><th>شماره</th><th>نام</th><th>منبع</th><th>برچسب</th><th>اجازهٔ ارسال</th></tr></thead>
                    <tbody>
                        <?php foreach ( $contacts as $contact ) : ?>
                            <tr><td><bdi dir="ltr"><?php echo esc_html( $contact['phone'] ); ?></bdi></td>
                                <td><?php echo esc_html( $contact['name'] ); ?></td>
                                <td><?php echo esc_html( CampaignAudiences::SOURCES[ $contact['source'] ] ?? '' ); ?></td>
                                <td><?php echo esc_html( $contact['label'] ); ?></td>
                                <td><?php echo esc_html( [ 'pending' => 'در انتظار تأیید', 'allowed' => 'مجاز', 'blocked' => 'لغو شده' ][ $contact['permission'] ] ?? '' ); ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table></div>
            <?php else : ?><p>هنوز مخاطبی ذخیره نشده است.</p><?php endif; ?>
        </div></section>
        <section class="ss-card"><div class="ss-card__body">
            <h2>اجازهٔ ارسال تبلیغاتی</h2>
            <p>برای شماره‌ای که انصراف داده، ارسال تبلیغاتی را مسدود کنید. ورود دوبارهٔ فایل وضعیت مسدود را حفظ می‌کند.</p>
            <form method="post" action="<?php echo esc_url( $action ); ?>">
                <?php $this->fields( 'permission' ); ?>
                <label>شمارهٔ موبایل <input name="phone" type="tel" dir="ltr" required></label>
                <label>وضعیت <select name="permission"><option value="blocked">لغو ارسال</option><option value="allowed">اجازهٔ جدید ثبت شده</option></select></label>
                <button type="submit" class="button">ذخیرهٔ وضعیت</button>
            </form>
        </div></section>
        <?php
    }

    private static function input( string $key ): string {
        return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
    }

    public function handle(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'denied', '', [ 'response' => 403 ] );
        }
        check_admin_referer( self::ACTION );
        switch ( self::input( 'operation' ) ) {
            case 'preview':
                $has_file = isset( $_FILES['contacts_csv']['error'] ) && $_FILES['contacts_csv']['error'] !== UPLOAD_ERR_NO_FILE;
                $source = $has_file ? 'csv' : 'manual';
                $data = isset( $_POST['numbers'] ) && is_string( $_POST['numbers'] ) ? wp_unslash( $_POST['numbers'] ) : '';
                if ( $has_file ) {
                    $file = $_FILES['contacts_csv'];
                    if ( $file['error'] !== UPLOAD_ERR_OK || $file['size'] > CampaignInput::MAX_CSV_BYTES
                        || strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) !== 'csv' || ! is_uploaded_file( $file['tmp_name'] ) ) {
                        $this->redirect( 'invalid' );
                    }
                    $data = file_get_contents( $file['tmp_name'] );
                }
                if ( ! is_string( $data ) || strlen( $data ) > CampaignInput::MAX_CSV_BYTES ) {
                    $this->redirect( 'invalid' );
                }
                $stats = CampaignInput::parse_contacts( $data );
                if ( ! $stats['accepted'] ) {
                    $this->redirect( 'empty' );
                }
                $existing = CampaignAudiences::contact_rules( array_column( $stats['recipients'], 'phone' ) );
                $stats['existing'] = count( $existing );
                $ticket = strtolower( wp_generate_password( 28, false, false ) );
                $stats['source'] = $source;
                $stats['label'] = mb_substr( self::input( 'label' ), 0, 80 );
                if ( ! set_transient( self::preview_key( $ticket ), $stats, 10 * MINUTE_IN_SECONDS ) ) {
                    $this->redirect( 'database' );
                }
                $this->redirect( '', [ 'preview' => $ticket ] );
                break;
            case 'save':
                $ticket = sanitize_key( self::input( 'ticket' ) );
                $key = self::preview_key( $ticket );
                $preview = get_transient( $key );
                if ( ! is_array( $preview ) ) {
                    $this->redirect( 'expired' );
                }
                if ( ! CampaignAudiences::import( $preview['recipients'], $preview['source'], $preview['label'], self::input( 'allowed' ) === '1' ? 'allowed' : 'pending' ) ) {
                    $this->redirect( 'database', [ 'preview' => $ticket ] );
                }
                delete_transient( $key );
                $this->redirect( 'saved' );
                break;
            case 'group':
                $this->save_group();
                break;
            case 'delete_group':
                global $wpdb;
                $deleted = $wpdb->delete( CampaignAudiences::groups_table(), [ 'id' => absint( self::input( 'group_id' ) ) ], [ '%d' ] );
                $this->redirect( $deleted === false ? 'database' : 'deleted' );
                break;
            case 'permission':
                $phone = Helpers::normalize_phone( self::input( 'phone' ) );
                $permission = self::input( 'permission' );
                if ( $phone === '' || ! in_array( $permission, [ 'allowed', 'blocked' ], true ) ) {
                    $this->redirect( 'invalid' );
                }
                $created = CampaignAudiences::import( [ [ 'phone' => $phone, 'name' => '' ] ], 'manual', '', 'pending' );
                $this->redirect( $created && CampaignAudiences::change_permission( $phone, $permission ) ? 'permission' : 'database' );
                break;
        }
        $this->redirect( 'invalid' );
    }

    private function save_group(): void {
        global $wpdb;
        $name = mb_substr( self::input( 'name' ), 0, 80 );
        $source = self::input( 'source' );
        $frequency = self::input( 'frequency' );
        $min = absint( self::input( 'min_days' ) );
        $max = absint( self::input( 'max_days' ) );
        if ( $name === '' || ! isset( CampaignAudiences::SOURCES[ $source ] )
            || ! in_array( $frequency, [ 'any', 'first', 'repeat', 'lead' ], true )
            || $min > 3650 || $max > 3650 || ( $max && $max < $min ) || ( $frequency === 'lead' && ( $min || $max ) ) ) {
            $this->redirect( 'invalid' );
        }
        $saved = $wpdb->insert( CampaignAudiences::groups_table(), [
            'name' => $name, 'source' => $source, 'label' => mb_substr( self::input( 'label' ), 0, 80 ),
            'frequency' => $frequency, 'min_days' => $min, 'max_days' => $max,
        ], [ '%s', '%s', '%s', '%s', '%d', '%d' ] );
        $this->redirect( $saved === false ? 'database' : 'group' );
    }

    private function redirect( string $notice, array $extra = [] ): void {
        wp_safe_redirect( self::url( [ 'view' => 'audiences', 'audience_notice' => $notice ] + $extra ) );
        exit;
    }
}
