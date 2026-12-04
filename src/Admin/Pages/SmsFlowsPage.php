<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use Nabz\Api\Client;
use Nabz\Cashback\Service as Cashback;
use Nabz\Container;
use Nabz\Jobs\JobManager;
use Nabz\Messengers\Channels;
use Nabz\Settings\CartRecovery;
use Nabz\Settings\Options;
use Nabz\Sms\CustomerFlows;
use Nabz\Sms\ExternalOtp;
use Nabz\Sms\GatewaySettings;
use Nabz\Support\Dates;
use Nabz\Support\Icons;
use Nabz\Support\LogFormatter;
use Nabz\Support\Logger;
use Nabz\Support\MessageText;

final class SmsFlowsPage {
    public const SLUG = 'nabz-sms-flows';
    public const TITLE = 'مسیرهای پیامک';
    public const TEXT_ACTION = 'nabz_sms_flow_text';
    private const PAGE_SIZE = 20;
    private const SEND_STATES = [
        'delivered'      => [ 'تحویل شد', 'green' ],
        'sent'           => [ 'ارسال شد', 'green' ],
        'accepted'       => [ 'پذیرفته شد', 'blue' ],
        'completed'      => [ 'صف تکمیل شد', 'blue' ],
        'running'        => [ 'در حال ارسال', 'blue' ],
        'sending'        => [ 'در حال ارسال', 'blue' ],
        'pending'        => [ 'در انتظار', 'amber' ],
        'reserved'       => [ 'در انتظار', 'amber' ],
        'queued'         => [ 'در صف', 'amber' ],
        'retry'          => [ 'در انتظار تلاش مجدد', 'amber' ],
        'reconciliation' => [ 'در حال بررسی', 'amber' ],
        'dead'           => [ 'ناموفق نهایی', 'red' ],
        'failed_final'   => [ 'ناموفق نهایی', 'red' ],
        'failed'         => [ 'ناموفق', 'red' ],
        'simulated'      => [ 'شبیه‌سازی', 'gray' ],
    ];

    private Container $c;

    public function __construct( Container $c ) {
        $this->c = $c;
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $groups = CustomerFlows::groups();
        $view = self::query( 'view' );
        $view = in_array( $view, [ 'activity', 'otp' ], true ) ? $view : 'map';
        $active = $view === 'map'
            ? CustomerFlows::active_groups( $groups, $this->channels(), $this->c->get( Cashback::class ) )
            : [];
        $active_count = array_sum( array_map( 'count', array_column( $active, 'flows' ) ) );
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <main class="nabz-wrap nbz-flows" dir="rtl">
                <header class="nbz-flows__hero">
                    <div>
                        <span class="nbz-flows__hero-icon"><?php self::icon( 'message' ); ?></span>
                        <h1><?php echo esc_html( self::TITLE ); ?></h1>
                        <p>ببینید چه اتفاقی برای مشتری پیامک می‌فرستد و نتیجهٔ ارسال چه بوده است.</p>
                    </div>
                    <?php if ( $view === 'map' ) : ?>
                        <p class="nbz-flows__active-count">
                            <strong><?php echo esc_html( (string) $active_count ); ?></strong>
                            مسیر فعال
                        </p>
                    <?php endif; ?>
                </header>
                <nav class="nbz-flows__nav" aria-label="نماهای مسیر پیامک">
                    <?php self::nav_link( 'نقشهٔ ارسال', 'layout', self::url(), $view === 'map' ); ?>
                    <?php self::nav_link( 'سابقهٔ ارسال', 'clock', self::url( [ 'view' => 'activity' ] ), $view !== 'map' ); ?>
                </nav>
                <?php if ( $view === 'map' ) : ?>
                    <?php $this->render_map( $groups, $active ); ?>
                <?php else : ?>
                    <?php $this->render_activity( $view, $groups ); ?>
                <?php endif; ?>
            </main>
        </div>
        <?php
    }

    private function channels(): ?Channels {
        // Older Premium add-ons may not register the messenger service.
        if ( has_filter( 'nabz_delivery_route' ) ) {
            try {
                return $this->c->get( Channels::class );
            } catch ( \RuntimeException $e ) {
                return null;
            }
        }
        return null;
    }

    private function render_map( array $groups, array $active ): void {
        $category = self::query( 'category' );
        $category = isset( $groups[ $category ] ) ? $category : '';
        $visible = $category === '' ? $active : array_intersect_key( $active, [ $category => true ] );
        ?>
        <div class="nbz-flows__layout">
            <?php if ( $active || $category !== '' ) : ?>
                <nav class="nbz-flows__categories" aria-label="دسته‌های مسیر ارسال">
                    <h2>دسته‌بندی</h2>
                    <?php self::nav_link( 'همهٔ مسیرهای فعال', 'list', self::url(), $category === '' ); ?>
                    <?php foreach ( $active as $key => $group ) : ?>
                        <?php self::nav_link( $group['label'], $group['icon'], self::url( [ 'category' => $key ] ), $key === $category ); ?>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
            <div class="nbz-flows__groups">
                <?php if ( ! $visible ) : ?>
                    <?php $this->render_empty_map( $groups[ $category ] ?? [] ); ?>
                <?php endif; ?>
                <?php foreach ( $visible as $group ) : ?>
                    <section class="nbz-flows__panel">
                        <h2 class="nbz-flows__group-title"><span><?php self::icon( $group['icon'] ); ?></span><?php echo esc_html( $group['label'] ); ?></h2>
                        <ul class="nbz-flows__roadmap">
                            <?php foreach ( $group['flows'] as $type => $flow ) : ?>
                                <li class="nbz-flows__flow">
                                    <div class="nbz-flows__step">
                                        <span class="nbz-flows__step-icon"><?php self::icon( 'play' ); ?></span>
                                        <div>
                                            <span class="nbz-flows__step-label">رویداد</span>
                                            <p><?php echo esc_html( $flow['trigger'] ); ?></p>
                                        </div>
                                    </div>
                                    <span class="nbz-flows__connector" aria-hidden="true"></span>
                                    <div class="nbz-flows__step nbz-flows__step--message">
                                        <span class="nbz-flows__step-icon"><?php self::icon( 'message' ); ?></span>
                                        <div>
                                            <span class="nbz-flows__step-label">پیامک به مشتری</span>
                                            <h3><?php echo esc_html( $flow['label'] ); ?></h3>
                                            <?php if ( $flow['timing'] !== '' ) : ?>
                                                <p class="nbz-flows__timing"><?php self::icon( 'clock' ); ?><?php echo esc_html( $flow['timing'] ); ?></p>
                                            <?php endif; ?>
                                            <button type="button" class="nbz-flows__text-button" aria-haspopup="dialog" aria-controls="nbz-sms-flow-text"
                                                aria-label="<?php echo esc_attr( 'متن ارسالی ' . $flow['label'] ); ?>"
                                                data-nbz-flow-text="<?php echo esc_attr( $type ); ?>" data-flow-label="<?php echo esc_attr( $flow['label'] ); ?>">
                                                <?php self::icon( 'eye' ); ?>متن ارسالی
                                            </button>
                                        </div>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if ( $visible ) : ?>
            <?php self::render_text_dialog(); ?>
        <?php endif; ?>
        <?php
    }

    private static function render_text_dialog(): void {
        ?>
        <dialog id="nbz-sms-flow-text" class="nbz-flows__text-dialog" aria-labelledby="nbz-sms-flow-text-title"
            data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
            data-action="<?php echo esc_attr( self::TEXT_ACTION ); ?>"
            data-nonce="<?php echo esc_attr( wp_create_nonce( self::TEXT_ACTION ) ); ?>">
            <div class="nbz-flows__text-head">
                <div>
                    <span>متن ارسالی</span>
                    <h2 id="nbz-sms-flow-text-title"></h2>
                </div>
                <form method="dialog">
                    <button type="submit" aria-label="بستن" autofocus><?php self::icon( 'x-circle' ); ?></button>
                </form>
            </div>
            <div class="nbz-flows__text-body">
                <p data-flow-text-status role="status"></p>
                <pre data-flow-text-content dir="auto" hidden></pre>
            </div>
        </dialog>
        <?php
    }

    public function ajax_message_text(): void {
        if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( self::TEXT_ACTION, '_ajax_nonce', false ) ) {
            wp_send_json_error( [ 'message' => 'برای دیدن متن، صفحه را دوباره باز کنید.' ], 403 );
        }
        $value = $_POST['flow'] ?? '';
        $type = is_string( $value ) ? sanitize_key( wp_unslash( $value ) ) : '';
        $flows = array_merge( ...array_column( CustomerFlows::groups(), 'flows' ) );
        if ( ! isset( $flows[ $type ] ) ) {
            wp_send_json_error( [ 'message' => 'مسیر پیامک پیدا نشد.' ], 404 );
        }

        $client = $this->c->get( Client::class );
        $otp = in_array( $type, [ 'otp_login', 'otp_checkout' ], true );
        $message_type = $otp ? 'otp_login' : $type;
        if ( $type === 'abandoned_cart' ) {
            $message_type = CartRecovery::message_type() ?: $type;
        }
        // OTP is a credential. Only its current template is eligible for display.
        if ( ! $otp ) {
            $sent = $this->latest_sent_text( $client, $message_type );
            if ( $sent !== '' ) {
                wp_send_json_success( [ 'message' => $sent, 'label' => 'آخرین پیامک ارسال‌شده' ] );
            }
        }

        $response = $client->message_previews();
        if ( empty( $response['ok'] ) ) {
            wp_send_json_error( [ 'message' => 'خواندن متن پیامک ممکن نشد. دوباره تلاش کنید.' ], 502 );
        }
        $template = $response['body']['previews'][ $message_type ]['text'] ?? '';
        if ( ! is_string( $template ) || trim( $template ) === '' ) {
            wp_send_json_success( [ 'message' => '', 'label' => 'متنی برای این مسیر در دسترس نیست.' ] );
        }
        $samples = [
            'site_name'    => Options::site_display_name(),
            'product_name' => 'قهوه عربیکا ۲۵۰ گرمی',
            'product_url'  => 'https://example.com/product/arabica',
        ];
        $text = preg_replace_callback( '/\{\{\s*([a-z0-9_]+)\s*\}\}/i', static function ( array $match ) use ( $samples ): string {
            return $samples[ $match[1] ] ?? '«' . LogFormatter::parameter_label( $match[1] ) . '»';
        }, $template );
        wp_send_json_success( [
            'message' => $text,
            'label'   => $otp ? 'پیش‌نمایش قالب کد تأیید' : 'پیش‌نمایش قالب · متنِ ارسال‌شده در دسترس نیست.',
        ] );
    }

    private function latest_sent_text( Client $client, string $type ): string {
        $jobs = $this->c->get( JobManager::class )->customer_sms_jobs( [ $type ], 1, 0, true );
        $job = $jobs[0] ?? [];
        $payload = json_decode( $job['payload'] ?? '', true );
        if ( ! is_array( $payload ) ) {
            return '';
        }
        $text = MessageText::resolve( $payload );
        if ( $text['source'] === 'delivery' ) {
            return $text['message'];
        }
        $key = $payload['idempotency_key'] ?? '';
        if ( ! is_string( $key ) || $key === '' || ( $payload['sms_provider'] ?? 'nabz' ) !== 'nabz' || ! Options::account_connected() ) {
            return '';
        }
        $response = $client->message_texts( [ [
            'correlation_id' => (string) $job['id'],
            'idempotency_key' => $key,
            'message_type' => $type,
            'parameters' => (object) [], // Only read the stored body; never send customer data to render a sample.
        ] ] );
        $entry = $response['body']['entries'][0] ?? [];
        $message = $entry['message'] ?? '';
        return ! empty( $response['ok'] ) && ( $entry['idempotency_key'] ?? '' ) === $key
            && ( $entry['source'] ?? '' ) === 'delivery' && is_string( $message ) && trim( $message ) !== ''
            ? $message : '';
    }

    private function render_empty_map( array $group ): void {
        $title = $group ? sprintf( 'برای «%s» پیامک فعالی ندارید.', $group['label'] ) : 'هنوز مسیر پیامک فعالی ندارید.';
        $first_flow = $group ? reset( $group['flows'] ) : [];
        $settings = $first_flow['settings'] ?? 'nabz-messages';
        if ( ! Options::delivery_connected() ) {
            $settings = GatewaySettings::external() ? 'nabz-messengers' : 'nabz';
        }
        ?>
        <section class="nbz-flows__panel nbz-flows__empty">
            <span><?php self::icon( 'message' ); ?></span>
            <h2><?php echo esc_html( $title ); ?></h2>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $settings ) ); ?>">بازکردن تنظیمات پیامک</a>
        </section>
        <?php
    }

    private function render_activity( string $view, array $groups ): void {
        ?>
        <section class="nbz-flows__panel nbz-flows__activity">
            <header>
                <h2>سابقهٔ ارسال</h2>
                <p>وضعیت ثبت‌شدهٔ پیامک‌ها، شمارهٔ خلاصه‌شده و زمان ارسال یا تلاش بعدی.</p>
            </header>
            <nav class="nbz-flows__segments" aria-label="نوع سابقه">
                <?php self::nav_link( 'پیامک‌های صف فروشگاه', 'list', self::url( [ 'view' => 'activity' ] ), $view === 'activity' ); ?>
                <?php self::nav_link( 'کدهای تأیید', 'shield', self::url( [ 'view' => 'otp' ] ), $view === 'otp' ); ?>
            </nav>
            <?php if ( $view === 'otp' ) : ?>
                <?php $this->render_otp_activity(); ?>
            <?php else : ?>
                <?php unset( $groups['security'] ); ?>
                <?php $this->render_queue_activity( $groups ); ?>
            <?php endif; ?>
        </section>
        <?php
    }

    private function render_queue_activity( array $groups ): void {
        $flows = array_merge( ...array_column( $groups, 'flows' ) );
        $type = self::query( 'flow' );
        $type = isset( $flows[ $type ] ) ? $type : '';
        $types = $type === 'abandoned_cart' ? CartRecovery::TYPES : ( $type !== '' ? [ $type ] : [] );
        $before = absint( self::query( 'before' ) );
        $jobs = $this->c->get( JobManager::class )->customer_sms_jobs( $types, self::PAGE_SIZE + 1, $before );
        $has_more = is_array( $jobs ) && count( $jobs ) > self::PAGE_SIZE;
        $jobs = $jobs === null ? null : array_slice( $jobs, 0, self::PAGE_SIZE );
        ?>
        <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="nbz-flows__filter">
            <input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
            <input type="hidden" name="view" value="activity">
            <label for="nbz-flow-filter">مسیر ارسال</label>
            <select id="nbz-flow-filter" name="flow">
                <option value="">همهٔ مسیرها</option>
                <?php foreach ( $groups as $group ) : ?>
                    <optgroup label="<?php echo esc_attr( $group['label'] ); ?>">
                        <?php foreach ( $group['flows'] as $key => $flow ) : ?>
                            <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $key, $type ); ?>><?php echo esc_html( $flow['label'] ); ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
            <button type="submit">نمایش</button>
        </form>
        <?php
        if ( $jobs === null ) {
            self::notice( 'خواندن صف پیامک از وردپرس ممکن نشد. صفحه را دوباره باز کنید.', 'warning' );
            return;
        }
        $rows = [];
        $reported = [];
        if ( $jobs && Options::account_connected() ) {
            $response = $this->c->get( Client::class )->messages_list( [ 'limit' => 200, 'q' => count( $types ) === 1 ? $type : '' ] );
            if ( empty( $response['ok'] ) || ! is_array( $response['body']['entries'] ?? null ) ) {
                self::notice( 'گزارش نبض در دسترس نیست. وضعیت ثبت‌شده در صف وردپرس را می‌بینید.', 'warning' );
            } else {
                foreach ( $response['body']['entries'] as $entry ) {
                    if ( is_string( $entry['idempotency_key'] ?? null ) && $entry['idempotency_key'] !== '' ) {
                        $reported[ $entry['idempotency_key'] ] = $entry;
                    }
                }
            }
        }
        foreach ( $jobs as $job ) {
            $payload = json_decode( $job['payload'], true );
            $latest = $reported[ $payload['idempotency_key'] ?? '' ] ?? [];
            $rows[] = $this->queue_row( $job, $payload, $latest );
        }
        $this->render_rows( $rows );
        if ( $has_more || $before > 0 ) {
            $args = [ 'view' => 'activity', 'flow' => $type ];
            ?>
            <nav class="nbz-flows__pagination" aria-label="صفحه‌بندی سابقه">
                <?php if ( $has_more ) : ?>
                    <a href="<?php echo esc_url( self::url( $args + [ 'before' => (int) end( $jobs )['id'] ] ) ); ?>">پیامک‌های قدیمی‌تر</a>
                <?php endif; ?>
                <?php if ( $before > 0 ) : ?>
                    <a href="<?php echo esc_url( self::url( $args ) ); ?>">بازگشت به تازه‌ترین‌ها</a>
                <?php endif; ?>
            </nav>
            <?php
        }
    }

    private function queue_row( array $job, array $payload, array $latest ): array {
        $state = $job['status'];
        $delivery = $payload['delivery'] ?? [];
        $available = (string) $job['available_at'];
        $time = (string) $job['updated_at'];
        $when = 'آخرین تغییر';
        $note = '';
        if ( ! empty( $delivery['simulated'] ) ) {
            $state = 'simulated';
        } elseif ( $state === 'completed' ) {
            $state = $latest['status'] ?? $delivery['status'] ?? 'completed';
        } elseif ( in_array( $state, [ 'queued', 'failed' ], true ) ) {
            $state = ! empty( $job['last_error'] ) || (int) $job['attempts'] > 0 ? 'retry' : 'queued';
            $note = $state === 'retry' ? (string) $job['last_error'] : '';
            $time = $available;
            $when = $state === 'retry' ? 'تلاش بعدی از' : 'آمادهٔ ارسال از';
        } elseif ( $state === 'dead' ) {
            $note = (string) $job['last_error'];
        }
        if ( $note === '' && in_array( $state, [ 'failed', 'failed_final' ], true ) ) {
            $note = LogFormatter::error_code_message( (string) ( $latest['failure_code'] ?? '' ) );
        }
        return [
            'label'    => CustomerFlows::label( (string) $payload['message_type'] ),
            'phone'    => self::masked_phone( (string) ( $payload['customer_number'] ?? '' ) ),
            'state'    => $state,
            'time'     => $time,
            'when'     => $when,
            'attempts' => (int) $job['attempts'] . ' از ' . (int) $job['max_attempts'],
            'note'     => $note,
        ];
    }

    private function render_otp_activity(): void {
        echo '<p class="nbz-flows__hint">کدهای ورود، ثبت‌نام و خرید در یک سابقه ثبت می‌شوند. در هر منبع حداکثر ۲۰ ارسال اخیر نمایش داده می‌شود.</p>';
        if ( Options::account_connected() ) {
            $response = $this->c->get( Client::class )->messages_list( [ 'limit' => self::PAGE_SIZE, 'q' => 'otp_login' ] );
            echo '<h3 class="nbz-flows__source">پنل پیامکی نبض</h3>';
            if ( empty( $response['ok'] ) || ! is_array( $response['body']['entries'] ?? null ) ) {
                self::notice( 'سابقهٔ کدهای تأیید نبض در دسترس نیست. صفحه را دوباره باز کنید.', 'warning' );
            } else {
                $rows = [];
                foreach ( $response['body']['entries'] as $entry ) {
                    if ( ( $entry['message_type'] ?? '' ) !== 'otp_login' ) {
                        continue;
                    }
                    $state = (string) ( $entry['status'] ?? '' );
                    $rows[] = [
                        'label' => 'کد تأیید مشتری',
                        'phone' => self::masked_phone( (string) ( $entry['customer_number'] ?? '' ) ),
                        'state' => $state,
                        'time'  => (string) ( $entry['created_at'] ?? '' ),
                        'when'  => 'زمان ثبت درخواست',
                        'note'  => in_array( $state, [ 'failed', 'failed_final' ], true )
                            ? LogFormatter::error_code_message( (string) ( $entry['failure_code'] ?? '' ) ) : '',
                    ];
                }
                $this->render_rows( $rows );
            }
        }
        $rows = [];
        foreach ( Logger::recent( self::PAGE_SIZE, ExternalOtp::SEND_EVENT ) as $entry ) {
            $context = json_decode( $entry['context'], true );
            $rows[] = [
                'label' => 'کد تأیید مشتری',
                'phone' => self::masked_phone( (string) ( $context['mobile'] ?? '' ) ),
                'state' => (string) ( $context['send_status'] ?? '' ),
                'time'  => (string) $entry['created_at'],
                'when'  => 'زمان ثبت نتیجه',
            ];
        }
        if ( $rows || GatewaySettings::external() ) {
            echo '<h3 class="nbz-flows__source">پنل پیامکی شخصی</h3>';
            $this->render_rows( $rows );
        } elseif ( ! Options::account_connected() ) {
            self::notice( 'اتصال پیامک نبض برقرار نیست و سابقه‌ای از پنل شخصی ثبت نشده است.', 'info' );
        }
    }

    private function render_rows( array $rows ): void {
        if ( ! $rows ) {
            self::notice( 'پیامکی در این سابقه پیدا نشد.', 'archive' );
            return;
        }
        ?>
        <ul class="nbz-flows__history">
            <?php foreach ( $rows as $row ) :
                $state = self::SEND_STATES[ $row['state'] ] ?? [ 'نامشخص', 'gray' ];
                $time = Dates::jalali( $row['time'] );
                ?>
                <li>
                    <div class="nbz-flows__history-name">
                        <strong><?php echo esc_html( $row['label'] ); ?></strong>
                        <bdi dir="ltr"><?php echo esc_html( $row['phone'] ); ?></bdi>
                    </div>
                    <?php self::badge( $state ); ?>
                    <div class="nbz-flows__history-time">
                        <span><?php echo esc_html( $row['when'] ); ?></span>
                        <bdi dir="ltr"><?php echo esc_html( $time ?: '—' ); ?></bdi>
                    </div>
                    <?php if ( isset( $row['attempts'] ) ) : ?>
                        <span class="nbz-flows__attempts"><?php echo esc_html( 'تلاش ' . $row['attempts'] ); ?></span>
                    <?php endif; ?>
                    <?php if ( ! empty( $row['note'] ) ) : ?>
                        <p class="nbz-flows__note"><?php self::icon( 'info' ); ?><?php echo esc_html( $row['note'] ); ?></p>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php
    }

    private static function masked_phone( string $phone ): string {
        return preg_match( '/[0-9]{2,4}$/', trim( $phone ), $matches ) ? '•••• ' . $matches[0] : '—';
    }

    private static function query( string $key ): string {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
        $value = $_GET[ $key ] ?? '';
        return is_string( $value ) ? sanitize_key( wp_unslash( $value ) ) : '';
    }

    private static function url( array $args = [] ): string {
        return add_query_arg( [ 'page' => self::SLUG ] + $args, admin_url( 'admin.php' ) );
    }

    private static function nav_link( string $label, string $icon, string $url, bool $current ): void {
        ?>
        <a href="<?php echo esc_url( $url ); ?>" <?php if ( $current ) { echo 'aria-current="page"'; } ?>>
            <?php self::icon( $icon ); ?><?php echo esc_html( $label ); ?>
        </a>
        <?php
    }

    private static function badge( array $state ): void {
        ?>
        <span class="nbz-flows__badge nbz-flows__badge--<?php echo esc_attr( $state[1] ); ?>"><?php echo esc_html( $state[0] ); ?></span>
        <?php
    }

    private static function notice( string $label, string $icon ): void {
        ?>
        <p class="nbz-flows__notice"><?php self::icon( $icon ); ?><?php echo esc_html( $label ); ?></p>
        <?php
    }

    private static function icon( string $icon ): void {
        echo wp_kses( Icons::get( $icon ), Icons::allowed_html() );
    }
}
