<?php
namespace Nabz\Admin\Views;

defined( 'ABSPATH' ) || exit;

use Nabz\Sms\MessageGroups;
use Nabz\Support\Dates;

/** Shared presentation only; actions and paid data providers stay in the add-on. */
class AnalyticsView {
    public function render( array $data ): void {
        extract( $data, EXTR_SKIP );
        $base_url = admin_url( 'admin.php?page=nabz-analytics' );
        ?>
        <div class="wrap">

            <hr class="wp-header-end">

            <div class="nabz-wrap">

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( \Nabz\Support\Icons::get('chart-line'), \Nabz\Support\Icons::allowed_html() ); ?>
                        داشبورد آنالیتیکس پیامک
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'آنالیتیکس پیامک' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h1>
                    <p class="ss-header__subtitle">رصد عملکرد پیامک‌ها: تعداد ارسال، کلیک‌ها، نرخ تبدیل (CTR) و توزیع کمپین‌ها</p>
                </div>
                <span class="ss-header__badge">بازه: <?php echo (int) $range; ?> روز اخیر</span>
            </div>

            <!-- ============== فیلتر بازه زمانی ============== -->
            <div class="ss-card">
                <div class="ss-card__body" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <strong style="margin-left:8px;">بازه زمانی:</strong>
                    <?php foreach ( [ 7 => '۷ روز', 30 => '۳۰ روز', 90 => '۹۰ روز' ] as $r => $lbl ) : ?>
                        <a data-nbz-preview-nav href="<?php echo esc_url( add_query_arg( [ 'range' => $r, 'cats' => implode( ',', $cats ) ], $base_url ) ); ?>"
                           class="button <?php echo $range === $r ? 'button-primary' : ''; ?>">
                            <?php echo esc_html( $lbl ); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- ============== فیلتر دسته‌بندی ============== -->
            <div class="ss-card">
                <div class="ss-card__body" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                    <strong style="margin-left:8px;">دسته‌بندی:</strong>
                    <?php
                    $chips = [];
                    foreach ( $groups as $gkey => $g ) {
                        $chips[ $gkey ] = [ 'label' => $g['label'], 'count' => count( $g['types'] ) ];
                    }
                    $chips['other'] = [ 'label' => 'سایر', 'count' => null ];
                    foreach ( $chips as $ckey => $c ) :
                        $active = in_array( $ckey, $cats, true );
                        $next   = $active ? array_diff( $cats, [ $ckey ] ) : array_merge( $cats, [ $ckey ] );
                        $next   = array_values( array_unique( $next ) );
                        $url    = add_query_arg( [ 'range' => $range, 'cats' => implode( ',', $next ) ], $base_url );
                    ?>
                        <a data-nbz-preview-nav href="<?php echo esc_url( $url ); ?>" class="button <?php echo $active ? 'button-primary' : ''; ?>">
                            <?php echo esc_html( $c['label'] ); ?><?php if ( $c['count'] !== null ) : ?> <span style="opacity:.7">(<?php echo (int) $c['count']; ?>)</span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- ============== KPI ها ============== -->
            <div class="ss-stats">
                <div class="ss-stat">
                    <p class="ss-stat__label">پیامک‌های ارسال‌شده</p>
                    <div class="ss-stat__value"><?php echo esc_html( number_format_i18n( $totals['sent'] ) ); ?></div>
                </div>
                <div class="ss-stat">
                    <p class="ss-stat__label">کلیک‌های ثبت‌شده</p>
                    <div class="ss-stat__value"><?php echo esc_html( number_format_i18n( $totals['clicks'] ) ); ?></div>
                </div>
                <div class="ss-stat">
                    <p class="ss-stat__label">کاربران یکتای کلیک‌کرده</p>
                    <div class="ss-stat__value"><?php echo esc_html( number_format_i18n( $totals['unique_clicked'] ) ); ?></div>
                </div>
                <div class="ss-stat <?php echo $totals['ctr'] >= 10 ? 'ss-stat--success' : ''; ?>">
                    <p class="ss-stat__label">نرخ تبدیل (CTR)</p>
                    <div class="ss-stat__value"><?php echo esc_html( number_format_i18n( $totals['ctr'], 1 ) ); ?>٪</div>
                </div>
            </div>

            <!-- ============== نمودار روزانه (SVG sparkline) ============== -->
            <div class="ss-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title"><?php echo wp_kses( \Nabz\Support\Icons::get('chart-area'), \Nabz\Support\Icons::allowed_html() ); ?> روند روزانه <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'روند روزانه پیامک‌ها' ), \Nabz\Support\HelpLink::allowed_html() ); ?></h2>
                        <p class="ss-card__desc">ارسال (آبی) و کلیک (سبز) در <?php echo (int) $range; ?> روز گذشته</p>
                    </div>
                </div>
                <div class="ss-card__body">
                    <?php $this->render_sparkline( $daily ); ?>
                </div>
            </div>

            <!-- ============== جدول بر اساس کمپین ============== -->
            <div class="ss-card">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title"><?php echo wp_kses( \Nabz\Support\Icons::get('megaphone'), \Nabz\Support\Icons::allowed_html() ); ?> عملکرد به تفکیک نوع پیامک <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'logs-and-troubleshooting', 'عملکرد انواع پیامک' ), \Nabz\Support\HelpLink::allowed_html() ); ?></h2>
                        <p class="ss-card__desc">رتبه‌بندی بر اساس تعداد کلیک</p>
                    </div>
                </div>
                <div class="ss-card__body">
                    <?php if ( empty( $by_camp ) ) : ?>
                        <p style="color:var(--ss-text-2); padding:20px; text-align:center;">هنوز پیامکی در این بازه ارسال نشده است.</p>
                    <?php else : ?>
                        <table class="widefat striped" style="margin:0;">
                            <thead>
                                <tr>
                                    <th>نوع پیامک</th>
                                    <th>ارسال</th>
                                    <th>کلیک</th>
                                    <th>کاربران یکتا</th>
                                    <th>CTR</th>
                                    <th>آخرین کلیک</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ( $by_camp as $row ) : ?>
                                    <tr>
                                        <td>
                                            <?php echo esc_html( MessageGroups::label( $row['campaign'] ) ); ?>
                                            <br><code dir="ltr" style="font-size:11px;opacity:.7"><?php echo esc_html( $row['campaign'] ); ?></code>
                                        </td>
                                        <td><?php echo esc_html( number_format_i18n( $row['sent'] ) ); ?></td>
                                        <td><strong><?php echo esc_html( number_format_i18n( $row['clicks'] ) ); ?></strong></td>
                                        <td><?php echo esc_html( number_format_i18n( $row['unique_clicked'] ) ); ?></td>
                                        <td><?php echo esc_html( number_format_i18n( $row['ctr'], 1 ) ); ?>٪</td>
                                        <td><span dir="ltr"><?php echo $row['last_click'] ? esc_html( Dates::jalali_local( (string) $row['last_click'], true ) ) : '—'; ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php endif; ?>
                </div>
            </div>

            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->
        <?php
    }

    /**
     * Render a simple SVG sparkline with two series: sent (blue) and clicks (green).
     * Width/height fixed; the function scales values into the viewBox.
     */
    private function render_sparkline( array $daily ): void {
        if ( empty( $daily ) ) {
            echo '<p style="color:var(--ss-text-2); padding:20px; text-align:center;">داده‌ای برای نمایش وجود ندارد.</p>';
            return;
        }
        $w = 1000; $h = 240; $pad = 30;
        $max = 1;
        foreach ( $daily as $d ) {
            $max = max( $max, $d['sent'], $d['clicks'] );
        }
        $n = count( $daily );
        $xstep = $n > 1 ? ( $w - 2 * $pad ) / ( $n - 1 ) : 0;
        $scale_y = function ( $v ) use ( $h, $pad, $max ) {
            return $h - $pad - ( $v / $max ) * ( $h - 2 * $pad );
        };

        $build_path = function ( string $key ) use ( $daily, $xstep, $pad, $scale_y ) {
            $pts = [];
            foreach ( $daily as $i => $d ) {
                $x = $pad + $i * $xstep;
                $y = $scale_y( (int) $d[ $key ] );
                $pts[] = ( $i === 0 ? 'M' : 'L' ) . round( $x, 1 ) . ' ' . round( $y, 1 );
            }
            return implode( ' ', $pts );
        };

        $sent_path   = $build_path( 'sent' );
        $clicks_path = $build_path( 'clicks' );

        // Labels: first, middle, last date — Jalali (dates are local wall-clock).
        $first = Dates::jalali_local( (string) $daily[0]['date'] );
        $last  = Dates::jalali_local( (string) $daily[ $n - 1 ]['date'] );
        $mid   = Dates::jalali_local( (string) $daily[ (int) ( $n / 2 ) ]['date'] );

        ?>
        <div class="ss-spark">
            <svg viewBox="0 0 <?php echo (int) $w; ?> <?php echo (int) $h; ?>" preserveAspectRatio="none" style="width:100%; height:auto; max-height:300px;">
                <!-- gridlines -->
                <?php for ( $g = 0; $g <= 4; $g++ ) :
                    $y = $pad + $g * ( $h - 2 * $pad ) / 4; ?>
                    <line x1="<?php echo (int) $pad; ?>" y1="<?php echo esc_attr( round( $y, 1 ) ); ?>" x2="<?php echo (int) ( $w - $pad ); ?>" y2="<?php echo esc_attr( round( $y, 1 ) ); ?>" stroke="#e4e4e7" stroke-width="1"/>
                <?php endfor; ?>
                <!-- sent (blue) -->
                <path d="<?php echo esc_attr( $sent_path ); ?>" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                <!-- clicks (green) -->
                <path d="<?php echo esc_attr( $clicks_path ); ?>" fill="none" stroke="#16a34a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                <!-- x-axis labels -->
                <text x="<?php echo (int) $pad; ?>" y="<?php echo (int) ( $h - 6 ); ?>" font-size="11" fill="#71717a" font-family="inherit"><?php echo esc_html( $first ); ?></text>
                <text x="<?php echo (int) ( $w / 2 ); ?>" y="<?php echo (int) ( $h - 6 ); ?>" font-size="11" fill="#71717a" text-anchor="middle" font-family="inherit"><?php echo esc_html( $mid ); ?></text>
                <text x="<?php echo (int) ( $w - $pad ); ?>" y="<?php echo (int) ( $h - 6 ); ?>" font-size="11" fill="#71717a" text-anchor="end" font-family="inherit"><?php echo esc_html( $last ); ?></text>
                <!-- y-axis max label -->
                <text x="<?php echo (int) ( $pad - 5 ); ?>" y="<?php echo (int) ( $pad + 4 ); ?>" font-size="11" fill="#71717a" text-anchor="end" font-family="inherit"><?php echo esc_html( number_format_i18n( $max ) ); ?></text>
            </svg>
            <div class="ss-spark__legend">
                <span><i style="background:#2563eb"></i> ارسال</span>
                <span><i style="background:#16a34a"></i> کلیک</span>
            </div>
        </div><!-- /.ss-spark -->
        <style>
        .ss-spark__legend { display:flex; gap:18px; justify-content:center; margin-top:8px; color:var(--ss-text-2); font-size:13px; }
        .ss-spark__legend i { display:inline-block; width:12px; height:12px; border-radius:50%; margin-left:6px; vertical-align:middle; }
        </style>
        <?php
    }
}
