<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use Nabz\Api\Client;
use Nabz\Container;
use Nabz\Crm\BusinessCategories;
use Nabz\Crm\StoreIndustry;
use Nabz\Product\Features;
use Nabz\Settings\CartRecovery;
use Nabz\Settings\Options;
use Nabz\Sms\GatewaySettings;
use Nabz\Sms\SuggestedJourneys;
use Nabz\Support\Icons;

final class JourneysPage {
    public const ACTION = 'nabz_save_suggested_journey';
    public const VIEW = 'suggested-journeys';
    private const TITLE = 'مسیرهای پیشنهادی';

    private Container $container;

    public function __construct( Container $container ) {
        $this->container = $container;
    }

    public static function is_current_view(): bool {
        return ( $_GET['view'] ?? '' ) === self::VIEW;
    }

    private static function url( array $args = [] ): string {
        return add_query_arg( $args + [ 'page' => 'nabz-messages', 'view' => self::VIEW ], admin_url( 'admin.php' ) );
    }

    public static function render_button(): void {
        ?>
        <a class="button button-primary" href="<?php echo esc_url( self::url() ); ?>"><?php echo esc_html( self::TITLE ); ?></a>
        <?php
    }

    public static function render_message_navigation(): void {
        ?>
        <nav class="nbz-journeys__navigation" aria-label="نماهای مدیریت پیام‌ها">
            <?php self::render_button(); ?>
            <?php SmsFlowsPage::render_button(); ?>
        </nav>
        <?php
    }

    /** Show why a message can run even when its individual switch is off. */
    public static function render_event_source( string $type ): void {
        if ( SuggestedJourneys::active_generation( $type ) === '' ) {
            return;
        }
        ?>
        <a class="nbz-journey-source" href="<?php echo esc_url( self::url() . '#nbz-journey-' . SuggestedJourneys::key_for_event( $type ) ); ?>">مسیر پیشنهادی فعال</a>
        <?php
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $choices = BusinessCategories::choices();
        $manual_category = (string) Options::get( 'business_category', '' );
        if ( ! isset( $choices[ $manual_category ] ) ) {
            $manual_category = '';
        }
        $category = $manual_category !== '' ? $manual_category : StoreIndustry::detect();
        $selected_label = $choices[ $category ] ?? '';
        $connected = Options::delivery_connected();
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <main class="nabz-wrap nbz-journeys">
                <header class="ss-header nbz-flows__header">
                    <div>
                        <h1 class="ss-header__title"><?php self::icon( 'layout' ); ?> <?php echo esc_html( self::TITLE ); ?></h1>
                        <p class="ss-header__subtitle">برای اتفاق‌های مهم فروشگاه، پیام خودکار انتخاب کنید.</p>
                    </div>
                    <nav class="nbz-flows__actions" aria-label="نماهای مدیریت پیام‌ها">
                        <a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=nabz-messages' ) ); ?>">مدیریت پیام‌ها</a>
                        <?php SmsFlowsPage::render_button(); ?>
                    </nav>
                </header>

                <section class="ss-card nbz-journeys__context" aria-labelledby="nbz-journey-recommendations">
                    <div>
                        <h2 class="nbz-journeys__title" id="nbz-journey-recommendations">
                            <?php echo esc_html( $selected_label === '' ? 'پیشنهادهای عمومی' : 'پیشنهادها برای ' . $selected_label ); ?>
                        </h2>
                        <?php if ( $manual_category === '' ) : ?>
                            <p><?php echo $selected_label === '' ? 'نبض هنوز صنف فروشگاه را تشخیص نداده است.' : 'صنف فروشگاه را نبض تشخیص داده است.'; ?></p>
                        <?php endif; ?>
                    </div>
                    <button type="button" class="button button-secondary" id="nbz-journey-industry-open" aria-haspopup="dialog" hidden>
                        <?php echo $selected_label === '' ? 'تعیین صنف' : 'اصلاح صنف'; ?>
                    </button>
                    <details class="nbz-journeys__category" id="nbz-journey-industry-inline">
                        <summary><?php echo $selected_label === '' ? 'تعیین صنف' : 'اصلاح صنف'; ?></summary>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <?php $this->form_fields(); ?>
                            <label for="nbz-journey-category">صنف فروشگاه</label>
                            <select id="nbz-journey-category" name="business_category"<?php echo $manual_category === '' ? ' required' : ''; ?>>
                                <?php if ( $manual_category !== '' ) : ?>
                                    <option value="">تشخیص خودکار نبض</option>
                                <?php elseif ( $selected_label === '' ) : ?>
                                    <option value="" selected disabled>انتخاب صنف</option>
                                <?php endif; ?>
                                <?php foreach ( $choices as $key => $label ) : ?>
                                    <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $category, $key ); ?>><?php echo esc_html( $label ); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <div class="nbz-journeys__industry-actions">
                                <button type="submit" class="button button-primary"><?php echo $manual_category === '' ? 'تأیید صنف' : 'ذخیره صنف'; ?></button>
                                <button type="button" class="button button-secondary" data-nbz-industry-dismiss hidden><?php echo $manual_category === '' ? 'بعداً' : 'انصراف'; ?></button>
                            </div>
                        </form>
                    </details>
                </section>

                <dialog class="nbz-journeys__industry" id="nbz-journey-industry-dialog"
                    aria-labelledby="nbz-journey-industry-title" aria-describedby="nbz-journey-industry-description"
                    <?php echo $manual_category === '' ? 'data-nbz-industry-prompt' : ''; ?>>
                    <span class="nbz-journey__icon" aria-hidden="true"><?php self::icon( 'tag' ); ?></span>
                    <h2 id="nbz-journey-industry-title">صنف فروشگاه شما چیست؟</h2>
                    <p id="nbz-journey-industry-description">
                        <?php echo $manual_category === '' && $selected_label !== ''
                            ? 'نبض این صنف را برای فروشگاه شما تشخیص داده است.'
                            : 'برای دیدن مسیرهای پیشنهادی، صنف فروشگاه را انتخاب کنید.'; ?>
                    </p>
                </dialog>

                <?php if ( isset( $_GET['journey_saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
                    <p class="nbz-journeys__saved" role="status">وضعیت مسیر ذخیره شد.</p>
                <?php endif; ?>

                <?php if ( ! $connected ) : ?>
                    <p class="nbz-journeys__help">برای فعال‌سازی مسیرها، <a href="<?php echo esc_url( admin_url( 'admin.php?page=nabz' ) ); ?>">ارسال پیام فروشگاه را راه‌اندازی کنید.</a></p>
                <?php else : ?>
                    <p class="nbz-journeys__help">روش ارسال و پیام‌های مستقل را می‌توانید در «مدیریت پیام‌ها» تنظیم کنید.</p>
                <?php endif; ?>

                <div class="nbz-journeys__grid">
                    <?php foreach ( SuggestedJourneys::recommendations( $category ) as $key => $journey ) : ?>
                        <?php $this->render_card( $key, $journey, $connected ); ?>
                    <?php endforeach; ?>
                </div>
            </main>
        </div>
        <?php
    }

    private function render_card( string $key, array $journey, bool $connected ): void {
        $on = SuggestedJourneys::generation( $key ) !== '';
        $requirement = SuggestedJourneys::requirement( $key );
        $ready = $connected && $requirement === '';
        $state = $on ? ( $ready ? 'فعال' : 'متوقف' ) : 'غیرفعال';
        $badge = $on ? ( $ready ? ' ss-badge--success' : ' ss-badge--warning' ) : ' ss-badge--dark';
        $steps = $journey['steps'];
        if ( $key === 'cart-recovery' && CartRecovery::message_type() === 'cart_recovery_followup' ) {
            $steps['abandoned_cart'][1] = 'پیشنهاد تخفیف همراه با لینک ادامهٔ خرید';
        }
        ?>
        <article id="nbz-journey-<?php echo esc_attr( $key ); ?>" class="ss-card nbz-journey<?php echo $on && $ready ? ' is-active' : ''; ?>">
            <header class="nbz-journey__header">
                <span class="nbz-journey__icon"><?php self::icon( $journey['icon'] ); ?></span>
                <h3><?php echo esc_html( $journey['title'] ); ?></h3>
                <span class="ss-badge<?php echo esc_attr( $badge ); ?>"><?php echo esc_html( $state ); ?></span>
            </header>
            <ol class="nbz-journey__steps">
                <?php foreach ( $steps as $type => [ $trigger, $message ] ) : ?>
                    <li>
                        <div class="nbz-journey__step">
                            <span><?php echo esc_html( $trigger ); ?></span>
                            <strong><?php echo esc_html( $message ); ?></strong>
                            <?php if ( $type === 'abandoned_cart' ) : ?>
                                <?php $minutes = max( 0, (int) Options::get( 'abandoned_cart_delay_min', 420 ) ); ?>
                                <small><?php echo esc_html( $minutes >= 60 && $minutes % 60 === 0
                                    ? 'پس از ' . number_format_i18n( $minutes / 60 ) . ' ساعت بی‌فعالیتی'
                                    : 'پس از ' . number_format_i18n( $minutes ) . ' دقیقه بی‌فعالیتی' ); ?></small>
                            <?php elseif ( $type === 'post_purchase_discount' ) : ?>
                                <small><?php echo esc_html( number_format_i18n( max( 1, (int) Options::get( 'post_purchase_delay_days', 7 ) ) ) . ' روز بعد' ); ?></small>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>
            <?php if ( $requirement !== '' || $on || $ready ) : ?>
                <footer class="nbz-journey__footer">
                    <?php $this->render_requirement( $requirement ); ?>
                    <?php if ( $on || $ready ) : ?>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <?php $this->form_fields(); ?>
                            <input type="hidden" name="journey" value="<?php echo esc_attr( $key ); ?>">
                            <button type="submit" class="button <?php echo $on ? 'button-secondary' : 'button-primary'; ?>"
                                name="enabled" value="<?php echo $on ? '0' : '1'; ?>"
                                aria-label="<?php echo esc_attr( ( $on ? 'غیرفعال‌کردن ' : 'فعال‌کردن ' ) . $journey['title'] ); ?>">
                                <?php echo $on ? 'غیرفعال‌کردن' : 'فعال‌کردن'; ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </footer>
            <?php endif; ?>
        </article>
        <?php
    }

    private function render_requirement( string $requirement ): void {
        switch ( $requirement ) {
            case 'premium':
                echo '<a href="' . esc_url( Features::upgrade_url() ) . '">نیاز به نبض پریمیوم</a>';
                break;
            case 'cashback':
                echo '<a href="' . esc_url( admin_url( 'admin.php?page=nabz-cashback' ) ) . '">ابتدا کش‌بک را فعال کنید</a>';
                break;
            case 'woocommerce':
                echo '<span>نیاز به ووکامرس</span>';
                break;
            case 'event':
                echo '<span>برخی پیام‌ها در سرویس فعلی در دسترس نیستند.</span>';
                break;
        }
    }

    private function form_fields(): void {
        echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( self::ACTION ) ) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
    }

    private static function icon( string $name ): void {
        echo wp_kses( Icons::get( $name ), Icons::allowed_html() );
    }

    public function save(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'دسترسی کافی ندارید.', '', [ 'response' => 403 ] );
        }
        check_admin_referer( self::ACTION );

        $category = $_POST['business_category'] ?? null;
        if ( is_string( $category ) ) {
            $category = sanitize_key( wp_unslash( $category ) );
            if ( $category !== '' && ! isset( BusinessCategories::choices()[ $category ] ) ) {
                wp_die( 'صنف فروشگاه معتبر نیست.', '', [ 'response' => 422, 'back_link' => true ] );
            }
            Options::set( 'business_category', $category );
            delete_transient( 'nabz_campaign_store_analysis_v2' );
            wp_safe_redirect( self::url() );
            exit;
        }

        $key = $_POST['journey'] ?? '';
        $key = is_string( $key ) ? sanitize_key( wp_unslash( $key ) ) : '';
        $value = $_POST['enabled'] ?? '';
        if ( ! SuggestedJourneys::has( $key ) || ! in_array( $value, [ '0', '1' ], true ) ) {
            wp_die( 'مسیر پیشنهادی معتبر نیست.', '', [ 'response' => 422, 'back_link' => true ] );
        }
        if ( $value === '1' && ( ! Options::delivery_connected() || SuggestedJourneys::requirement( $key ) !== '' ) ) {
            wp_die( 'پیش‌نیازهای این مسیر را بررسی کنید.', '', [ 'response' => 422, 'back_link' => true ] );
        }

        $enabled = $value === '1';
        SuggestedJourneys::set_enabled( $key, $enabled );
        if ( $enabled !== ( SuggestedJourneys::generation( $key ) !== '' ) ) {
            wp_die( 'ذخیره وضعیت مسیر ممکن نشد. دوباره تلاش کنید.', '', [ 'response' => 500, 'back_link' => true ] );
        }
        if ( Options::delivery_connected() && ! GatewaySettings::external() ) {
            Options::set( 'last_heartbeat_attempt', 0 );
            $this->container->get( Client::class )->announce();
        }
        wp_safe_redirect( self::url( [ 'journey_saved' => 1 ] ) . '#nbz-journey-' . $key );
        exit;
    }
}
