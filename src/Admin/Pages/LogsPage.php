<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;


use Nabz\Api\Client;
use Nabz\Container;
use Nabz\Jobs\JobManager;
use Nabz\Support\Dates;
use Nabz\Support\LogFormatter;
use Nabz\Support\Logger;
use Nabz\Support\MessageCost;
use Nabz\Support\MessageText;

class LogsPage {
    private JobManager $jobs;
    private Client $client;

    public function __construct( Container $c ) {
        $this->jobs   = $c->get( JobManager::class );
        $this->client = $c->get( Client::class );
    }

    /** Persian label for a backend message status. */
    private function backend_status_label( string $st ): string {
        return [
            'sent'           => 'پذیرفته‌شده توسط سرویس',
            'delivered'      => 'تحویل شد',
            'accepted'       => 'پذیرفته شد',
            'failed'         => 'ناموفق',
            'failed_final'   => 'ناموفق نهایی',
            'pending'        => 'در انتظار',
            'queued'         => 'در صف',
            'reconciliation' => 'در حال بررسی',
        ][ $st ] ?? 'نامشخص';
    }

    private function backend_status_badge( string $st ): string {
        return [
            'sent'           => 'ss-badge--info',
            'delivered'      => 'ss-badge--success',
            'accepted'       => 'ss-badge--info',
            'failed'         => 'ss-badge--danger',
            'failed_final'   => 'ss-badge--danger',
            'pending'        => 'ss-badge--warning',
            'queued'         => 'ss-badge--warning',
            'reconciliation' => 'ss-badge--info',
        ][ $st ] ?? 'ss-badge--info';
    }

    private function status_label( string $st ): string {
        return [
            'queued'    => 'در صف',
            'running'   => 'در حال اجرا',
            'completed' => 'تکمیل شده',
            'failed'    => 'ناموفق',
            'dead'      => 'ناموفق',
        ][ $st ] ?? $st;
    }

    private function status_class( string $st ): string {
        return [
            'queued'    => 'ss-stat--warning',
            'running'   => '',
            'completed' => 'ss-stat--success',
            'failed'    => 'ss-stat--danger',
            'dead'      => 'ss-stat--danger',
        ][ $st ] ?? '';
    }

    /** Status labels for the SMS list (failed/dead are merged under «ناموفق»). */
    private function sms_status_label( string $st ): string {
        return [
            'all'       => 'همه',
            'queued'    => 'در صف',
            'running'   => 'در حال ارسال',
            'completed' => 'تکمیل شده',
            'failed'    => 'ناموفق',
            'dead'      => 'ناموفق',
        ][ $st ] ?? $st;
    }

    private function sms_badge_class( string $st ): string {
        return [
            'completed' => 'ss-badge--success',
            'queued'    => 'ss-badge--warning',
            'running'   => 'ss-badge--info',
            'failed'    => 'ss-badge--danger',
            'dead'      => 'ss-badge--danger',
        ][ $st ] ?? 'ss-badge--info';
    }

    /** Persian label for an SMS message_type (the "event" each text belongs to). */
    private function event_label( string $type ): string {
        return LogFormatter::message_type_label( $type );
    }

    private function level_class( string $lvl ): string {
        $l = strtolower( $lvl );
        if ( in_array( $l, [ 'error', 'critical', 'alert', 'emergency' ], true ) ) return 'ss-log-level--error';
        if ( in_array( $l, [ 'warning', 'notice' ], true ) )                       return 'ss-log-level--warning';
        if ( $l === 'debug' )                                                      return 'ss-log-level--debug';
        return 'ss-log-level--info';
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        if (
            isset( $_POST['nabz_clear_logs'] ) &&
            check_admin_referer( 'nabz_clear_logs', 'nabz_clear_logs_nonce' )
        ) {
            Logger::clear();
            wp_safe_redirect( add_query_arg( 'nabz_cleared', '1', remove_query_arg( '_wpnonce' ) ) );
            exit;
        }

        $cleared = ! empty( $_GET['nabz_cleared'] );
        $logs   = Logger::recent( 100 );
        $counts = $this->jobs->counts_by_status();

        // ── فیلتر پیامک‌ها بر اساس وضعیت (پیش‌فرض: تکمیل شده) ──
        // «ناموفق» شامل دو وضعیت failed (در حال تلاش مجدد) و dead (تلاش‌های تمام‌شده) است.
        $sms_filters = [ 'all', 'queued', 'running', 'completed', 'failed' ];
        $status_query_map = [
            'all'       => [],
            'queued'    => [ 'queued' ],
            'running'   => [ 'running' ],
            'completed' => [ 'completed' ],
            'failed'    => [ 'failed', 'dead' ],
        ];
        $sms_status  = isset( $_GET['sms_status'] ) ? sanitize_key( (string) $_GET['sms_status'] ) : 'completed';
        if ( ! in_array( $sms_status, $sms_filters, true ) ) {
            $sms_status = 'completed';
        }
        $sms_counts = $this->jobs->counts_by_status_for_type( 'sms_send' );
        $sms_total  = array_sum( $sms_counts );

        // ── صفحه‌بندی پیامک‌ها: ۵۰ ردیف در هر صفحه ──
        $per_page = 50;
        if ( $sms_status === 'all' ) {
            $filtered_total = (int) $sms_total;
        } elseif ( $sms_status === 'failed' ) {
            $filtered_total = (int) ( $sms_counts['failed'] ?? 0 ) + (int) ( $sms_counts['dead'] ?? 0 );
        } else {
            $filtered_total = (int) ( $sms_counts[ $sms_status ] ?? 0 );
        }
        $total_pages = max( 1, (int) ceil( $filtered_total / $per_page ) );
        $sms_page    = isset( $_GET['sms_page'] ) ? max( 1, (int) $_GET['sms_page'] ) : 1;
        $sms_page    = min( $sms_page, $total_pages );
        $sms_offset  = ( $sms_page - 1 ) * $per_page;
        $sms_jobs    = $this->jobs->recent_jobs( 'sms_send', $status_query_map[ $sms_status ], $per_page, $sms_offset );
        $backend_resp = $this->client->messages_list( [ 'limit' => 200 ] );
        $backend_entries = (
            ! empty( $backend_resp['ok'] )
            && is_array( $backend_resp['body'] ?? null )
            && is_array( $backend_resp['body']['entries'] ?? null )
        ) ? $backend_resp['body']['entries'] : [];
        $backend_by_idempotency = [];
        foreach ( $backend_entries as $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }
            $key = (string) ( $entry['idempotency_key'] ?? '' );
            if ( $key !== '' ) {
                $backend_by_idempotency[ $key ] = $entry;
            }
        }
        $text_requests = [];
        $costs_by_job = [];
        foreach ( $sms_jobs as $job ) {
            $payload = json_decode( (string) ( $job['payload'] ?? '' ), true );
            if ( ! is_array( $payload ) || empty( $payload['message_type'] ) ) {
                continue;
            }
            $id = (int) $job['id'];
            $key = (string) ( $payload['idempotency_key'] ?? '' );
            $server_entry = $backend_by_idempotency[ $key ] ?? [];
            $delivery = is_array( $payload['delivery'] ?? null ) ? $payload['delivery'] : [];
            $saved_cost = MessageCost::billed_irr( $delivery );
            $server_cost = MessageCost::billed_irr( $server_entry );
            $cost = $server_cost ?? $saved_cost;
            if ( $cost !== null ) {
                $costs_by_job[ $id ] = $cost;
            }
            if ( $server_cost !== null && $server_cost !== $saved_cost ) {
                $this->jobs->record_message_details( $id, $server_entry + [ 'source' => 'delivery' ] );
            }

            $needs_cost = $cost === null && $key !== ''
                && ( $payload['sms_provider'] ?? 'nabz' ) === 'nabz'
                && empty( $delivery['simulated'] )
                && in_array( $job['status'] ?? '', [ 'completed', 'dead' ], true );
            $needs_text = MessageText::resolve( $payload, $server_entry )['source'] !== 'delivery';
            if ( ! $needs_cost && ! $needs_text ) {
                continue;
            }
            $text_requests[ $id ] = [
                'correlation_id' => (string) $id,
                'idempotency_key' => $key,
                'message_type' => (string) $payload['message_type'],
                'parameters' => $needs_text && is_array( $payload['parameters'] ?? null ) ? $payload['parameters'] : [],
            ];
        }
        $texts_by_job = [];
        if ( $text_requests ) {
            $response = $this->client->message_texts( array_values( $text_requests ) );
            if ( ! empty( $response['ok'] ) && is_array( $response['body']['entries'] ?? null ) ) {
                foreach ( $response['body']['entries'] as $entry ) {
                    if ( ! is_array( $entry ) ) {
                        continue;
                    }
                    $id = (int) ( $entry['correlation_id'] ?? 0 );
                    if ( ! isset( $text_requests[ $id ] ) || $text_requests[ $id ]['idempotency_key'] !== ( $entry['idempotency_key'] ?? null ) ) {
                        continue;
                    }
                    if ( ! empty( $entry['message'] ) && in_array( $entry['source'] ?? '', [ 'delivery', 'preview' ], true ) ) {
                        $texts_by_job[ $id ] = $entry;
                    }
                    $cost = MessageCost::billed_irr( $entry );
                    if ( $cost !== null && $entry['idempotency_key'] !== '' ) {
                        $costs_by_job[ $id ] = $cost;
                    }
                    $this->jobs->record_message_details( $id, $entry );
                }
            }
        }
        ?>
        <div class="wrap">

            <hr class="wp-header-end">

            <div class="nabz-wrap">

            <?php if ( $cleared ) : ?>
            <div class="notice notice-success is-dismissible" style="margin:0 0 16px"><p>همه لاگ‌ها با موفقیت حذف شدند.</p></div>
            <?php endif; ?>

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'list-view' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        گزارش‌ها و وضعیت صف
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'گزارش‌ها و وضعیت صف' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h1>
                    <p class="ss-header__subtitle">نمایش آمار صف ارسال و آخرین رویدادهای ثبت‌شده در سامانه</p>
                </div>
                <div style="display:flex;align-items:center;gap:10px">
                    <form method="post" style="margin:0" data-nbz-confirm="تمام لاگ‌ها حذف شوند؟" data-nbz-confirm-title="حذف لاگ‌ها" data-nbz-confirm-button="حذف لاگ‌ها" data-nbz-confirm-danger="true">
                        <?php wp_nonce_field( 'nabz_clear_logs', 'nabz_clear_logs_nonce' ); ?>
                        <button type="submit" name="nabz_clear_logs" value="1" class="button button-secondary" style="color:#dc2626;border-color:#dc2626">
                            حذف همه لاگ‌ها
                        </button>
                    </form>
                </div>
            </div>

            <div class="ss-stats">
                <?php foreach ( [ 'queued', 'running', 'completed', 'failed' ] as $st ) :
                    // «ناموفق» شامل هر دو وضعیت failed و dead است.
                    $value = $st === 'failed'
                        ? (int) ( $counts['failed'] ?? 0 ) + (int) ( $counts['dead'] ?? 0 )
                        : (int) ( $counts[ $st ] ?? 0 );
                ?>
                    <div class="ss-stat <?php echo esc_attr( $this->status_class( $st ) ); ?>">
                        <p class="ss-stat__label"><?php echo esc_html( $this->status_label( $st ) ); ?></p>
                        <div class="ss-stat__value"><?php echo esc_html( number_format_i18n( $value  ) ); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="ss-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'format-chat' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            پیامک‌ها
                            <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'گزارش پیامک‌ها' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                        </h2>
                        <p class="ss-card__desc">پیامک‌های صف ارسال به‌همراه شماره مقصد و رویداد مربوطه. برای فیلتر روی وضعیت دلخواه بزنید.</p>
                    </div>
                    <span class="ss-header__badge"><?php echo esc_html( number_format_i18n( (int) $sms_total  ) ); ?> پیامک</span>
                </div>
                <div class="ss-tabs nbz-filter" role="tablist">
                    <?php foreach ( $sms_filters as $st ) :
                        $is_on = ( $st === $sms_status );
                        $url   = add_query_arg( 'sms_status', $st, remove_query_arg( 'sms_page' ) );
                        if ( $st === 'all' ) {
                            $count = (int) $sms_total;
                        } elseif ( $st === 'failed' ) {
                            $count = (int) ( $sms_counts['failed'] ?? 0 ) + (int) ( $sms_counts['dead'] ?? 0 );
                        } else {
                            $count = (int) ( $sms_counts[ $st ] ?? 0 );
                        }
                    ?>
                        <a class="ss-tab<?php echo esc_attr( $is_on ? ' is-active' : '' ); ?>" href="<?php echo esc_url( $url ); ?>" aria-selected="<?php echo esc_attr( $is_on ? 'true' : 'false' ); ?>">
                            <?php echo esc_html( $this->sms_status_label( $st ) ); ?>
                            <span class="ss-tab__count"><?php echo esc_html( number_format_i18n( $count  ) ); ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <div class="ss-card__body" style="padding: 0;">
                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th style="width:160px">زمان</th>
                                <th style="width:110px">وضعیت</th>
                                <th style="width:170px">رویداد</th>
                                <th style="width:140px">شماره مقصد</th>
                                <th>متن پیام</th>
                                <th style="width:120px">هزینه نهایی (تومان)</th>
                                <th style="width:80px">تلاش</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $sms_jobs as $job ) :
                            $payload = json_decode( (string) ( $job['payload'] ?? '' ), true );
                            $payload = is_array( $payload ) ? $payload : [];
                            $st      = (string) ( $job['status'] ?? '' );
                            $mtype   = (string) ( $payload['message_type'] ?? '' );
                            $dest    = (string) ( $payload['customer_number'] ?? '' );
                            $idempotency_key = (string) ( $payload['idempotency_key'] ?? '' );
                            $message_text = MessageText::resolve( $payload, $backend_by_idempotency[ $idempotency_key ] ?? [] );
                            if ( $message_text['source'] !== 'delivery' && isset( $texts_by_job[ (int) $job['id'] ] ) ) {
                                $message_text = $texts_by_job[ (int) $job['id'] ];
                            }
                            $text = (string) $message_text['message'];
                            $err     = (string) ( $job['last_error'] ?? '' );
                            $error_text = $err !== '' ? LogFormatter::error( $err ) : '';
                        ?>
                            <tr>
                                <td><span dir="ltr"><?php echo esc_html( Dates::jalali( (string) ( $job['updated_at'] ?? $job['created_at'] ?? '' ) ) ); ?></span></td>
                                <td><span class="ss-badge <?php echo esc_attr( $this->sms_badge_class( $st ) ); ?>"><?php echo esc_html( $this->sms_status_label( $st ) ); ?></span></td>
                                <td>
                                    <?php echo esc_html( $this->event_label( $mtype ) ); ?>
                                </td>
                                <td><span dir="ltr"><?php echo esc_html( $dest ); ?></span></td>
                                <td>
                                    <div dir="rtl" style="white-space:pre-line"><?php echo esc_html( $text !== '' ? $text : 'متن این رکورد ذخیره نشده است.' ); ?></div>
                                    <?php if ( $message_text['source'] === 'preview' ) : ?>
                                        <div style="margin-top:4px;font-size:11px;color:var(--ss-text-3)">پیش‌نمایش الگوی فعلی سرور</div>
                                    <?php endif; ?>
                                    <?php if ( $error_text !== '' && $st === 'completed' ) : ?>
                                        <div style="margin-top:4px;font-size:11px;color:var(--ss-text-3)" dir="rtl">ارسال پس از تلاش مجدد با موفقیت انجام شد.</div>
                                    <?php elseif ( $error_text !== '' ) : ?>
                                        <div style="margin-top:4px;font-size:11px;color:#b91c1c" dir="rtl"><?php echo esc_html( $error_text ); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td><span dir="ltr"><?php echo esc_html( MessageCost::format_toman( $costs_by_job[ (int) $job['id'] ] ?? null ) ); ?></span></td>
                                <td><span dir="ltr"><?php echo (int) ( $job['attempts'] ?? 0 ); ?>/<?php echo (int) ( $job['max_attempts'] ?? 0 ); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ( empty( $sms_jobs ) ) : ?>
                            <tr><td colspan="7" style="text-align:center; padding: 40px 16px; color: var(--ss-text-3);">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'archive', 'nbz-icon--empty' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                پیامکی با وضعیت «<?php echo esc_html( $this->sms_status_label( $sms_status ) ); ?>» یافت نشد.
                            </td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ( $total_pages > 1 ) :
                    $from = $sms_offset + 1;
                    $to   = $sms_offset + count( $sms_jobs );
                    $page_url = static function ( int $p ) {
                        return esc_url( add_query_arg( 'sms_page', $p ) );
                    };
                ?>
                <div class="ss-card__footer nbz-pagination">
                    <span class="nbz-pagination__info">
                        نمایش <?php echo esc_html( number_format_i18n( $from ) ); ?>–<?php echo esc_html( number_format_i18n( $to ) ); ?>
                        از <?php echo esc_html( number_format_i18n( $filtered_total  ) ); ?>
                    </span>
                    <div class="nbz-pagination__nav">
                        <?php if ( $sms_page > 1 ) : ?>
                            <a class="button button-secondary" href="<?php echo esc_url( $page_url( $sms_page - 1 ) ); ?>">قبلی</a>
                        <?php else : ?>
                            <span class="button button-secondary disabled" aria-disabled="true">قبلی</span>
                        <?php endif; ?>
                        <span class="nbz-pagination__pages">صفحه <?php echo esc_html( number_format_i18n( $sms_page ) ); ?> از <?php echo esc_html( number_format_i18n( $total_pages ) ); ?></span>
                        <?php if ( $sms_page < $total_pages ) : ?>
                            <a class="button button-secondary" href="<?php echo esc_url( $page_url( $sms_page + 1 ) ); ?>">بعدی</a>
                        <?php else : ?>
                            <span class="button button-secondary disabled" aria-disabled="true">بعدی</span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <?php $this->render_backend_logs( $backend_resp ); ?>

            <div class="ss-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title">
                            <?php echo wp_kses( \Nabz\Support\Icons::get( 'warning' ), \Nabz\Support\Icons::allowed_html() ); ?>
                            آخرین رویدادها
                            <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'آخرین رویدادها' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                        </h2>
                        <p class="ss-card__desc">۱۰۰ رویداد اخیر ثبت‌شده در سامانه (شامل خطاها و هشدار ها).</p>
                    </div>
                </div>
                <div class="ss-card__body" style="padding: 0;">
                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th style="width:160px">زمان</th>
                                <th style="width:80px">سطح</th>
                                <th style="width:190px">رویداد</th>
                                <th>پیام</th>
                                <th style="width:340px">جزئیات</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $logs as $row ) :
                            $ctx = [];
                            if ( ! empty( $row['context'] ) ) {
                                $decoded = json_decode( $row['context'], true );
                                if ( is_array( $decoded ) ) {
                                    $ctx = $decoded;
                                }
                            }
                            $event = (string) ( $row['event'] ?? '' );
                            $message = LogFormatter::message( $event, (string) ( $row['message'] ?? '' ), $ctx );
                        ?>
                            <tr>
                                <td><span class="ss-code" dir="ltr"><?php echo esc_html( Dates::jalali( (string) $row['created_at'] ) ); ?></span></td>
                                <td><span class="ss-log-level <?php echo esc_attr( $this->level_class( $row['level'] ) ); ?>"><?php echo esc_html( LogFormatter::level_label( (string) $row['level'] ) ); ?></span></td>
                                <td><?php echo esc_html( LogFormatter::event_label( $event ) ); ?></td>
                                <td><?php echo esc_html( $message ); ?></td>
                                <td>
                                <?php if ( ! empty( $ctx ) ) : ?>
                                    <dl style="margin:0;font-size:11px;line-height:1.7">
                                    <?php foreach ( $ctx as $k => $v ) : ?>
                                        <dt style="display:inline;font-weight:600;color:var(--ss-text-2)"><?php echo esc_html( LogFormatter::context_label( (string) $k ) ); ?>: </dt>
                                        <dd style="display:inline;margin:0;color:var(--ss-text-1)"><?php echo esc_html( LogFormatter::context_value( (string) $k, $v ) ); ?></dd><br>
                                    <?php endforeach; ?>
                                    </dl>
                                <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ( empty( $logs ) ) : ?>
                            <tr><td colspan="4" style="text-align:center; padding: 40px 16px; color: var(--ss-text-3);">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'archive', 'nbz-icon--empty' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                هنوز رویدادی ثبت نشده است.
                            </td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->
        <?php
    }

    /**
     * Backend send log: the authoritative record of what the backend actually
     * accepted by the SMS provider (status, parts, cost, provider id). Pulled live
     * from `/api/messages/list` so the panel shows both sides of every send.
     */
    private function render_backend_logs( array $resp ): void {
        $ok      = (bool) ( $resp['ok'] ?? false );
        $entries = ( $ok && is_array( $resp['body'] ) && isset( $resp['body']['entries'] ) )
            ? (array) $resp['body']['entries'] : [];
        $wallet  = ( $ok && is_array( $resp['body'] ) ) ? ( $resp['body']['wallet_balance'] ?? null ) : null;
        ?>
        <div class="ss-card">
            <div class="ss-card__header">
                <div>
                    <h2 class="ss-card__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get( 'globe' ), \Nabz\Support\Icons::allowed_html() ); ?>
                        لاگ سرور (بکند)
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'لاگ سرور' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h2>
                    <p class="ss-card__desc">«پذیرفته‌شده توسط سرویس» یعنی سرویس پیامک درخواست ارسال را ثبت کرده است. وضعیت «تحویل شد» پس از دریافت گزارش تحویل نمایش داده می‌شود.</p>
                </div>
                <?php if ( $wallet !== null ) : ?>
                    <span class="ss-header__badge">کیف پول: <?php echo esc_html( number_format_i18n( (int) $wallet  ) ); ?></span>
                <?php endif; ?>
            </div>
            <div class="ss-card__body" style="padding:0;">
                <?php if ( ! $ok ) : ?>
                    <div class="notice notice-warning inline" style="margin:12px">
                        <p>دریافت لاگ از سرور ناموفق بود: <?php echo esc_html( (string) ( $resp['error'] ?? 'خطای نامشخص' ) ); ?></p>
                    </div>
                <?php else : ?>
                    <table class="widefat striped">
                        <thead>
                            <tr>
                                <th style="width:160px">زمان</th>
                                <th style="width:110px">وضعیت</th>
                                <th style="width:160px">رویداد</th>
                                <th style="width:140px">شماره مقصد</th>
                                <th>متن پیام</th>
                                <th style="width:70px">بخش</th>
                                <th style="width:120px">هزینه نهایی (تومان)</th>
                                <th style="width:130px">شناسهٔ پیام</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ( $entries as $m ) :
                            $st = (string) ( $m['status'] ?? '' );
                            $billed_toman = MessageCost::format_toman( MessageCost::billed_irr( $m ) );
                        ?>
                            <tr>
                                <td><span dir="ltr"><?php echo esc_html( Dates::jalali( (string) ( $m['created_at'] ?? '' ) ) ); ?></span></td>
                                <td><span class="ss-badge <?php echo esc_attr( $this->backend_status_badge( $st ) ); ?>"><?php echo esc_html( $this->backend_status_label( $st ) ); ?></span></td>
                                <td>
                                    <?php echo esc_html( $this->event_label( (string) ( $m['message_type'] ?? '' ) ) ); ?>
                                </td>
                                <td><span dir="ltr"><?php echo esc_html( (string) ( $m['customer_number'] ?? '' ) ); ?></span></td>
                                <td><div dir="rtl" style="white-space:pre-line"><?php echo esc_html( (string) ( $m['message'] ?? '' ) ); ?></div></td>
                                <td><span dir="ltr"><?php echo (int) ( $m['parts'] ?? 1 ); ?></span></td>
                                <td><span dir="ltr"><?php echo esc_html( $billed_toman ); ?></span></td>
                                <td><span class="ss-code" dir="ltr" style="font-size:11px"><?php echo esc_html( (string) ( $m['provider_message_id'] ?? '—' ) ); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if ( empty( $entries ) ) : ?>
                            <tr><td colspan="8" style="text-align:center;padding:40px 16px;color:var(--ss-text-3);">
                                <?php echo wp_kses( \Nabz\Support\Icons::get( 'archive', 'nbz-icon--empty' ), \Nabz\Support\Icons::allowed_html() ); ?>
                                هنوز پیامی در سرور ثبت نشده است.
                            </td></tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }
}
