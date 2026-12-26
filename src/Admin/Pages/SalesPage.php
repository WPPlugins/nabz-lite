<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;


use Nabz\Container;
use Nabz\Crm\BusinessRepository;
use Nabz\Crm\Money;
use Nabz\Sms\MessageGroups;
use Nabz\Support\Dates;
use Nabz\Support\Icons;

/**
 * Actionable sales dashboard (P1). Turns the RFM snapshot + attribution + raw
 * WooCommerce sales into business KPIs the merchant can act on:
 *  - «درآمدی که نبض ساخت» (SMS-attributed revenue) as the headline → the proof
 *    that fuels result-based pricing.
 *  - Total sales, repeat rate, average LTV, churn rate.
 *  - Acquisition-cohort retention chart (SVG, no CDN).
 */
class SalesPage {
    private BusinessRepository $repo;

    public function __construct( Container $c ) {
        $this->repo = new BusinessRepository();
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Sanitized read-only report filter.
        $range = isset( $_GET['range'] ) ? absint( wp_unslash( $_GET['range'] ) ) : 30;
        if ( ! in_array( $range, [ 7, 30, 90 ], true ) ) {
            $range = 30;
        }

        $to_ts   = current_time( 'timestamp' );
        $from_ts = $to_ts - ( $range - 1 ) * DAY_IN_SECONDS;
        $from    = wp_date( 'Y-m-d 00:00:00', $from_ts );
        $to      = wp_date( 'Y-m-d 23:59:59', $to_ts );

        $snapshot   = $this->repo->snapshot();
        $attributed = $this->repo->attributed( $from, $to );
        $sales      = $this->repo->range_sales( $from, $to );
        $cohorts    = $this->repo->cohorts( 12 );

        $share = $sales['sales'] > 0
            ? round( $attributed['revenue'] / $sales['sales'] * 100, 1 )
            : 0.0;

        $base_url = admin_url( 'admin.php?page=nabz-sales' );
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <div class="nabz-wrap">

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( Icons::get( 'chart-line' ), Icons::allowed_html() ); ?>
                        داشبورد فروش
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'داشبورد فروش' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h1>
                    <p class="ss-header__subtitle">شاخص‌های کلیدی کسب‌وکار: فروش، نرخ بازگشت مشتری، ارزش طول عمر (LTV)، نرخ ریزش و درآمدی که نبض ساخته است</p>
                    <p><a class="button button-primary" href="<?php echo esc_url( CampaignsPage::url() ); ?>">رفتن به کمپین‌ساز</a></p>
                </div>
                <span class="ss-header__badge">بازه: <?php echo (int) $range; ?> روز اخیر</span>
            </div>

            <!-- ============== فیلتر بازه زمانی ============== -->
            <div class="ss-card">
                <div class="ss-card__body" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <strong style="margin-left:8px;">بازه زمانی:</strong>
                    <?php foreach ( [ 7 => '۷ روز', 30 => '۳۰ روز', 90 => '۹۰ روز' ] as $r => $lbl ) : ?>
                        <a href="<?php echo esc_url( add_query_arg( [ 'range' => $r ], $base_url ) ); ?>"
                           class="button <?php echo $range === $r ? 'button-primary' : ''; ?>">
                            <?php echo esc_html( $lbl ); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- ============== «درآمدی که نبض ساخت» — کارت برجسته ============== -->
            <div class="ss-card nbz-hero">
                <div class="ss-card__body nbz-hero__body">
                    <div>
                        <p class="nbz-hero__label"><?php echo wp_kses( Icons::get( 'megaphone' ), Icons::allowed_html() ); ?> درآمدی که نبض ساخت</p>
                        <div class="nbz-hero__value"><?php echo esc_html( Money::price( $attributed['revenue'] ) ); ?></div>
                        <p class="nbz-hero__sub">
                            از <?php echo esc_html( number_format_i18n( $attributed['orders']  ) ); ?> سفارش منتسب به پیامک
                            در <?php echo (int) $range; ?> روز اخیر
                        </p>
                    </div>
                    <div class="nbz-hero__share">
                        <div class="nbz-hero__share-num"><?php echo esc_html( number_format_i18n( $share, 1  ) ); ?>٪</div>
                        <p class="nbz-hero__share-lbl">سهم از کل فروش بازه</p>
                    </div>
                </div>
            </div>

            <!-- ============== KPI ها ============== -->
            <div class="ss-stats">
                <div class="ss-stat">
                    <p class="ss-stat__label">فروش کل بازه</p>
                    <div class="ss-stat__value" style="font-size:20px;"><?php echo esc_html( Money::price( $sales['sales'] ) ); ?></div>
                    <p class="ss-stat__label" style="margin-top:4px; opacity:.7;"><?php echo esc_html( number_format_i18n( $sales['orders']  ) ); ?> سفارش</p>
                </div>
                <div class="ss-stat <?php echo $snapshot['repeat_rate'] >= 30 ? 'ss-stat--success' : ''; ?>">
                    <p class="ss-stat__label">نرخ بازگشت مشتری</p>
                    <div class="ss-stat__value"><?php echo esc_html( number_format_i18n( $snapshot['repeat_rate'], 1  ) ); ?>٪</div>
                    <p class="ss-stat__label" style="margin-top:4px; opacity:.7;"><?php echo esc_html( number_format_i18n( $snapshot['repeat_customers'] ) ); ?> از <?php echo esc_html( number_format_i18n( $snapshot['customers'] ) ); ?> مشتری</p>
                </div>
                <div class="ss-stat">
                    <p class="ss-stat__label">میانگین ارزش مشتری (LTV)</p>
                    <div class="ss-stat__value" style="font-size:20px;"><?php echo esc_html( Money::price( $snapshot['avg_ltv'] ) ); ?></div>
                </div>
                <div class="ss-stat <?php echo $snapshot['churn_rate'] >= 40 ? 'ss-stat--danger' : ''; ?>">
                    <p class="ss-stat__label">نرخ ریزش</p>
                    <div class="ss-stat__value"><?php echo esc_html( number_format_i18n( $snapshot['churn_rate'], 1  ) ); ?>٪</div>
                    <p class="ss-stat__label" style="margin-top:4px; opacity:.7;"><?php echo esc_html( number_format_i18n( $snapshot['churn_customers']  ) ); ?> مشتری در‌خطر/غیرفعال</p>
                </div>
            </div>

            <!-- ============== درآمد منتسب به تفکیک کمپین ============== -->
            <div class="ss-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'megaphone' ), Icons::allowed_html() ); ?> درآمد منتسب به تفکیک نوع پیامک <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'درآمد منتسب به پیامک' ), \Nabz\Support\HelpLink::allowed_html() ); ?></h2>
                        <p class="ss-card__desc">سفارش‌هایی که پس از کلیک روی پیامک ثبت شده‌اند (مدل last-touch، پنجره‌ی <?php echo (int) \Nabz\Settings\Options::get( 'attribution_window_hours', 72 ); ?> ساعت)</p>
                    </div>
                </div>
                <div class="ss-card__body">
                    <?php if ( empty( $attributed['by_campaign'] ) ) : ?>
                        <p style="color:var(--ss-text-2); padding:20px; text-align:center;">هنوز فروشی به پیامک نسبت داده نشده است. پس از ارسال کمپین و خرید مشتریان، درآمد منتسب اینجا ظاهر می‌شود.</p>
                    <?php else : ?>
                        <table class="widefat striped" style="margin:0;">
                            <thead>
                                <tr>
                                    <th>نوع پیامک</th>
                                    <th>سفارش منتسب</th>
                                    <th>درآمد منتسب</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ( $attributed['by_campaign'] as $row ) : ?>
                                    <tr>
                                        <td>
                                            <?php echo esc_html( $row['campaign'] !== '' ? MessageGroups::label( $row['campaign'] ) : '—' ); ?>
                                            <?php if ( $row['campaign'] !== '' ) : ?><br><code dir="ltr" style="font-size:11px;opacity:.7"><?php echo esc_html( $row['campaign'] ); ?></code><?php endif; ?>
                                        </td>
                                        <td><?php echo esc_html( number_format_i18n( $row['orders']  ) ); ?></td>
                                        <td><strong><?php echo esc_html( Money::price( $row['revenue'] ) ); ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ============== نمودار کوهورت بازگشت مشتری ============== -->
            <div class="ss-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'users' ), Icons::allowed_html() ); ?> خرید دوباره به تفکیک ماه اولین خرید <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'خرید دوباره به تفکیک ماه اولین خرید' ), \Nabz\Support\HelpLink::allowed_html() ); ?></h2>
                        <p class="ss-card__desc">مشتریان بر اساس ماه اولین خرید؛ نوار پررنگ = آن‌هایی که خرید دوم هم داشته‌اند</p>
                    </div>
                </div>
                <div class="ss-card__body">
                    <?php echo wp_kses_post( $this->render_cohort_chart( $cohorts ) ); ?>
                </div>
            </div>

            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->
        <?php
    }

    /**
     * Acquisition-cohort bar chart: bar height = cohort size, green portion =
     * customers who became repeat buyers, label = repeat rate. Pure HTML/CSS so
     * it needs no charting library or CDN.
     *
     * @param array<int,array{month:string,total:int,repeat:int,repeat_rate:float}> $cohorts
     */
    private function render_cohort_chart( array $cohorts ): string {
        if ( empty( $cohorts ) ) {
            return '<p style="color:var(--ss-text-2); padding:20px; text-align:center;">هنوز داده‌ی کوهورت کافی وجود ندارد. پس از محاسبه‌ی RFM و ثبت خریدها، نمودار اینجا ظاهر می‌شود.</p>';
        }
        $max = 1;
        foreach ( $cohorts as $c ) {
            $max = max( $max, $c['total'] );
        }
        $px = 170; // max bar height in px

        ob_start();
        echo '<div class="nbz-cohort">';
        foreach ( $cohorts as $c ) {
            $h        = (int) round( $c['total'] / $max * $px );
            $rep_h    = $c['total'] > 0 ? (int) round( $h * $c['repeat'] / $c['total'] ) : 0;
            $h        = max( $h, 2 );
            echo '<div class="nbz-cohort__col">';
            echo '<span class="nbz-cohort__rate">' . esc_html( number_format_i18n( $c['repeat_rate'], 0 ) ) . '٪</span>';
            echo '<div class="nbz-cohort__bar" style="height:' . (int) $h . 'px;" title="' . esc_attr( Dates::jalali_month_label( $c['month'] ) . ' — ' . $c['total'] . ' مشتری، ' . $c['repeat'] . ' بازگشتی' ) . '">';
            echo '<div class="nbz-cohort__bar-repeat" style="height:' . (int) $rep_h . 'px;"></div>';
            echo '</div>';
            echo '<span class="nbz-cohort__total">' . esc_html( number_format_i18n( $c['total'] ) ) . '</span>';
            echo '<span class="nbz-cohort__month">' . esc_html( Dates::jalali_month_label( $c['month'] ) ) . '</span>';
            echo '</div>';
        }
        echo '</div>';
        return (string) ob_get_clean();
    }
}
