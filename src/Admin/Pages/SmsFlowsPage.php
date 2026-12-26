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
use Nabz\Support\MessengerBrands;

final class SmsFlowsPage {
    public const LEGACY_SLUG = 'nabz-sms-flows';
    public const TITLE = 'مسیرهای ارسال';
    private const MESSAGES_SLUG = 'nabz-messages';
    private const OVERVIEW = 'sms-flows';
    private const HISTORY = 'sms-history';
    private const OTP_HISTORY = 'sms-otp-history';
    public const TEXT_ACTION = 'nabz_sms_flow_text';
    private const PAGE_SIZE = 20;
    private const SEND_STATES = [
        'delivered'      => [ 'تحویل شد', 'success' ],
        'sent'           => [ 'ارسال شد', 'success' ],
        'accepted'       => [ 'پذیرفته شد', 'info' ],
        'completed'      => [ 'صف تکمیل شد', 'info' ],
        'running'        => [ 'در حال ارسال', 'info' ],
        'sending'        => [ 'در حال ارسال', 'info' ],
        'pending'        => [ 'در انتظار', 'warning' ],
        'reserved'       => [ 'در انتظار', 'warning' ],
        'queued'         => [ 'در صف', 'warning' ],
        'retry'          => [ 'در انتظار تلاش مجدد', 'warning' ],
        'reconciliation' => [ 'در حال بررسی', 'warning' ],
        'dead'           => [ 'ناموفق نهایی', 'danger' ],
        'failed_final'   => [ 'ناموفق نهایی', 'danger' ],
        'failed'         => [ 'ناموفق', 'danger' ],
        'simulated'      => [ 'شبیه‌سازی', '' ],
    ];

    private Container $c;

    public function __construct( Container $c ) {
        $this->c = $c;
    }

    public static function is_current_view(): bool {
        return in_array( self::query( 'view' ), [ self::OVERVIEW, self::HISTORY, self::OTP_HISTORY ], true );
    }

    public static function overview_url(): string {
        return self::url();
    }

    public static function render_button(): void {
        ?>
        <a class="button button-secondary" href="<?php echo esc_url( self::overview_url() ); ?>"><?php echo esc_html( self::TITLE ); ?></a>
        <?php
    }

    public static function redirect_legacy(): void {
        $view = self::query( 'view' );
        $args = [];
        if ( $view === 'activity' ) {
            $args = [ 'view' => self::HISTORY, 'flow' => self::query( 'flow' ), 'before' => absint( self::query( 'before' ) ) ];
        } elseif ( $view === 'otp' ) {
            $args['view'] = self::OTP_HISTORY;
        }
        $category = $view === '' || $view === 'map' ? self::query( 'category' ) : '';
        wp_safe_redirect( self::url( $args ) . ( $category !== '' ? '#nbz-flow-' . $category : '' ) );
        exit;
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $view = self::query( 'view' );
        $overview = ! in_array( $view, [ self::HISTORY, self::OTP_HISTORY ], true );
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <main class="nabz-wrap nbz-flows">
                <header class="ss-header nbz-flows__header">
                    <div>
                        <h1 class="ss-header__title">
                            <?php self::icon( 'format-chat' ); ?>
                            <?php echo esc_html( $overview ? self::TITLE : 'سابقهٔ پیامک' ); ?>
                        </h1>
                        <?php if ( $overview ) : ?>
                            <p class="ss-header__subtitle">از اتفاقی که برای مشتری می‌افتد تا پیامی که دریافت می‌کند.</p>
                        <?php endif; ?>
                    </div>
                    <nav class="nbz-flows__actions" aria-label="نماهای مدیریت پیام‌ها">
                        <a class="button button-secondary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::MESSAGES_SLUG ) ); ?>">بازگشت به مدیریت پیام‌ها</a>
                        <?php if ( $overview ) : ?>
                            <?php JourneysPage::render_button(); ?>
                            <a class="button button-secondary" href="<?php echo esc_url( self::url( [ 'view' => self::HISTORY ] ) ); ?>">سابقهٔ پیامک</a>
                        <?php else : ?>
                            <a class="button button-secondary" href="<?php echo esc_url( self::overview_url() ); ?>"><?php echo esc_html( self::TITLE ); ?></a>
                        <?php endif; ?>
                    </nav>
                </header>
                <?php if ( $overview ) : ?>
                    <?php $this->render_overview( CustomerFlows::overview_groups( $this->channels(), $this->c->get( Cashback::class ) ) ); ?>
                <?php else : ?>
                    <?php $this->render_activity( $view, CustomerFlows::groups() ); ?>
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

    private function render_overview( array $groups ): void {
        ?>
        <div class="ss-card nbz-flows__overview">
            <?php foreach ( $groups as $key => $group ) : ?>
                <section id="nbz-flow-<?php echo esc_attr( $key ); ?>">
                    <h2 class="nbz-flows__category"><?php echo esc_html( $group['label'] ); ?></h2>
                    <ul class="nbz-flows__list">
                        <?php foreach ( $group['flows'] as $type => $flow ) :
                            $channel = $flow['channel'];
                            $timed = $flow['timing'] !== '';
                            $status = $channel === '' ? 'غیرفعال' : ( $channel === 'sms' ? 'ارسال با پیامک' : 'ارسال با ' . MessengerBrands::label( $channel ) );
                            ?>
                            <li class="nbz-flows__row" data-message-type="<?php echo esc_attr( $type ); ?>">
                                <ol class="nbz-flows__steps<?php echo $timed ? ' nbz-flows__steps--timed' : ''; ?>" role="list" aria-label="<?php echo esc_attr( 'مسیر «' . $flow['label'] . '»' ); ?>">
                                    <li class="nbz-flows__step nbz-flows__step--trigger">
                                        <strong><?php echo esc_html( $flow['trigger'] ); ?></strong>
                                    </li>
                                    <?php if ( $timed ) : ?>
                                        <li class="nbz-flows__step nbz-flows__step--time">
                                            <span class="nbz-flows__arrow" aria-hidden="true"></span>
                                            <?php echo esc_html( $flow['timing'] ); ?>
                                        </li>
                                    <?php endif; ?>
                                    <li class="nbz-flows__step nbz-flows__step--message">
                                        <span class="nbz-flows__arrow" aria-hidden="true"></span>
                                        <h3 class="ss-msg-item__title"><?php echo esc_html( 'پیام ' . $flow['label'] ); ?></h3>
                                        <div>
                                            <?php self::badge( [ $status, $channel === '' ? '' : 'success' ] ); ?>
                                        </div>
                                    </li>
                                </ol>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </section>
            <?php endforeach; ?>
        </div>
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

    private function render_activity( string $view, array $groups ): void {
        ?>
        <section class="ss-card">
            <div class="ss-card__header">
                <nav class="nbz-flows__actions" aria-label="نوع سابقه">
                    <?php self::nav_link( 'پیامک‌های فروشگاه', self::url( [ 'view' => self::HISTORY ] ), $view === self::HISTORY ); ?>
                    <?php self::nav_link( 'کدهای تأیید', self::url( [ 'view' => self::OTP_HISTORY ] ), $view === self::OTP_HISTORY ); ?>
                </nav>
            </div>
            <div class="ss-card__body">
                <?php if ( $view === self::OTP_HISTORY ) : ?>
                    <?php $this->render_otp_activity(); ?>
                <?php else : ?>
                    <?php unset( $groups['security'] ); ?>
                    <?php $this->render_queue_activity( $groups ); ?>
                <?php endif; ?>
            </div>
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
            <input type="hidden" name="page" value="<?php echo esc_attr( self::MESSAGES_SLUG ); ?>">
            <input type="hidden" name="view" value="<?php echo esc_attr( self::HISTORY ); ?>">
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
            <button type="submit" class="button button-secondary">نمایش</button>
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
            $args = [ 'view' => self::HISTORY, 'flow' => $type ];
            ?>
            <nav class="nbz-flows__actions nbz-flows__pagination" aria-label="صفحه‌بندی سابقه">
                <?php if ( $has_more ) : ?>
                    <a class="button button-secondary" href="<?php echo esc_url( self::url( $args + [ 'before' => (int) end( $jobs )['id'] ] ) ); ?>">پیامک‌های قدیمی‌تر</a>
                <?php endif; ?>
                <?php if ( $before > 0 ) : ?>
                    <a class="button button-secondary" href="<?php echo esc_url( self::url( $args ) ); ?>">بازگشت به تازه‌ترین‌ها</a>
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
                $state = self::SEND_STATES[ $row['state'] ] ?? [ 'نامشخص', '' ];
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
        return add_query_arg( [ 'page' => self::MESSAGES_SLUG ] + $args + [ 'view' => self::OVERVIEW ], admin_url( 'admin.php' ) );
    }

    private static function nav_link( string $label, string $url, bool $current ): void {
        ?>
        <a class="button <?php echo $current ? 'button-primary' : 'button-secondary'; ?>" href="<?php echo esc_url( $url ); ?>" <?php if ( $current ) { echo 'aria-current="page"'; } ?>>
            <?php echo esc_html( $label ); ?>
        </a>
        <?php
    }

    private static function badge( array $state ): void {
        ?>
        <span class="ss-badge<?php echo $state[1] !== '' ? ' ss-badge--' . esc_attr( $state[1] ) : ''; ?>"><?php echo esc_html( $state[0] ); ?></span>
        <?php
    }

    private static function notice( string $label, string $icon ): void {
        ?>
        <p class="ss-help nbz-flows__notice"><?php self::icon( $icon ); ?><?php echo esc_html( $label ); ?></p>
        <?php
    }

    private static function icon( string $icon ): void {
        echo wp_kses( Icons::get( $icon ), Icons::allowed_html() );
    }
}
