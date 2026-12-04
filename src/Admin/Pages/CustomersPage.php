<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;


use Nabz\Admin\PremiumPreview;
use Nabz\Container;
use Nabz\Crm\Money;
use Nabz\Crm\RfmRepository;
use Nabz\Crm\Segments;
use Nabz\Crm\Tags;
use Nabz\Product\Features;
use Nabz\Support\Dates;
use Nabz\Support\Icons;

/**
 * «مشتریان (CRM)» dashboard — RFM segmentation overview + filterable customer
 * table + manual recompute. Segment cards double as filters.
 */
class CustomersPage {
    private RfmRepository $repo;

    public function __construct( Container $c ) {
        $this->repo = new RfmRepository();
    }

    /** admin-post handler: queue an RFM rebuild without blocking the admin request. */
    public function recompute(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'denied' );
        }
        check_admin_referer( 'nabz_rfm_recompute' );
        if ( ! \Nabz\Plugin::schedule_rfm_refresh( 0 ) ) {
            wp_die( 'ثبت محاسبه در صف انجام نشد؛ دوباره تلاش کنید.', 'خطای صف نبض', [ 'response' => 503, 'back_link' => true ] );
        }
        wp_safe_redirect( add_query_arg( [
            'page'      => 'nabz-customers',
            'recompute_queued' => 1,
        ], admin_url( 'admin.php' ) ) );
        exit;
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $base_url   = admin_url( 'admin.php?page=nabz-customers' );
        // Sanitized read-only list filters; this block performs no mutation.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        $seg_filter = isset( $_GET['segment'] ) ? sanitize_key( (string) wp_unslash( $_GET['segment'] ) ) : '';
        $tag_filter = isset( $_GET['tag'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['tag'] ) ) : '';
        $search     = isset( $_GET['s'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['s'] ) ) : '';
        $orderby    = isset( $_GET['orderby'] ) ? sanitize_key( (string) wp_unslash( $_GET['orderby'] ) ) : 'monetary';
        $order_raw  = isset( $_GET['order'] )
            ? sanitize_key( (string) wp_unslash( $_GET['order'] ) )
            : '';
        $order      = strtoupper( $order_raw ) === 'ASC' ? 'ASC' : 'DESC';
        $page       = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
        $per_page   = 25;

        // ── فیلتر بازه زمانی آخرین خرید ──
        // range: '' (همه) | 3 | 7 | 30 | 365 (N روز اخیر) | 'custom' (from/to).
        $range    = isset( $_GET['range'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['range'] ) ) : '';
        $from_raw = isset( $_GET['from'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['from'] ) ) : '';
        $to_raw   = isset( $_GET['to'] ) ? sanitize_text_field( (string) wp_unslash( $_GET['to'] ) ) : '';
        [ $last_from, $last_to ] = $this->resolve_range( $range, $from_raw, $to_raw );
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $counts        = $this->repo->segment_counts();
        $summary       = $this->repo->summary();
        $total         = (int) $summary['customers'];
        $total_money   = (float) $summary['total_monetary'];
        $last_computed = $summary['last_computed_at'];
        $tags          = Tags::all_with_counts();

        $result = $this->repo->query( [
            'segment'   => $seg_filter,
            'tag'       => $tag_filter,
            'search'    => $search,
            'last_from' => $last_from,
            'last_to'   => $last_to,
            'orderby'   => $orderby,
            'order'     => $order,
            'page'      => $page,
            'per_page'  => $per_page,
        ] );
        $rows        = $result['rows'];
        $found       = $result['total'];
        $total_pages = (int) ceil( $found / $per_page );

        // Resolve row tags in one usermeta query. Calling Tags::for_user() in
        // the render loop creates an avoidable N+1 query pattern on a cold
        // object cache (25 extra queries on every page by default).
        $row_user_ids = array_map(
            static fn ( $row ): int => (int) ( $row['customer_id'] ?? 0 ),
            $rows
        );
        $row_tags = Tags::for_users( $row_user_ids );

        // Preserve active filters across links.
        $persist = array_filter( [
            'segment' => $seg_filter,
            'tag'     => $tag_filter,
            's'       => $search,
            'range'   => $range,
            'from'    => $from_raw,
            'to'      => $to_raw,
            'orderby' => $orderby !== 'monetary' ? $orderby : '',
            'order'   => $order !== 'DESC' ? $order : '',
        ], 'strlen' );
        ?>
        <div class="wrap">
            <hr class="wp-header-end">
            <div class="nabz-wrap">

            <div class="ss-header">
                <div>
                    <h1 class="ss-header__title">
                        <?php echo wp_kses( Icons::get( 'users' ), Icons::allowed_html() ); ?>
                        مشتریان و دسته‌بندی RFM
                        <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'مشتریان و دسته‌بندی RFM' ), \Nabz\Support\HelpLink::allowed_html() ); ?>
                    </h1>
                    <p class="ss-header__subtitle">تحلیل مشتریان از سفارش‌های معتبر پرداخت‌شده؛ حساب بدون خرید وارد سگمنت‌ها نمی‌شود. خرید مهمان با ایمیل حساب همان مشتری ادغام می‌شود.</p>
                    <p><a class="button button-primary" href="<?php echo esc_url( CampaignsPage::url() ); ?>">رفتن به کمپین‌ساز</a></p>
                </div>
                <div class="nbz-header-actions">
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin:0">
                        <input type="hidden" name="action" value="nabz_rfm_recompute">
                        <?php wp_nonce_field( 'nabz_rfm_recompute' ); ?>
                        <button type="submit" class="button nbz-btn-light">
                            <?php echo wp_kses( Icons::get( 'chart-line' ), Icons::allowed_html() ); ?> به‌روزرسانی محاسبات
                        </button>
                    </form>
                    <?php if ( $last_computed ) : ?>
                        <p class="nbz-last-computed">آخرین محاسبه: <span dir="ltr"><?php echo esc_html( Dates::jalali( $last_computed ) ); ?></span></p>
                    <?php endif; ?>
                </div>
            </div>

            <?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only notices returned by nonce-protected handlers. ?>
            <?php if ( isset( $_GET['recomputed'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p>محاسبات RFM به‌روزرسانی شد. <?php echo absint( wp_unslash( $_GET['recomputed'] ) ); ?> مشتری پردازش شد.</p></div>
            <?php endif; ?>
            <?php if ( isset( $_GET['recompute_queued'] ) ) : ?>
                <div class="notice notice-info is-dismissible"><p>به‌روزرسانی مشتریان در پس‌زمینه در صف قرار گرفت؛ پس از پایان، داده‌های وفاداری و سگمنت‌ها تازه می‌شوند.</p></div>
            <?php endif; ?>
            <?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>

            <?php if ( $total === 0 ) : ?>
                <div class="ss-card"><div class="ss-card__body" style="text-align:center;padding:40px;color:var(--ss-text-2);">
                    <p style="font-size:15px;">هنوز محاسبات RFM انجام نشده است.</p>
                    <p>برای ساخت سگمنت‌ها از روی سفارش‌های ووکامرس، دکمه‌ی <strong>«به‌روزرسانی محاسبات»</strong> بالا را بزنید. این کار هر شبانه‌روز به‌صورت خودکار هم انجام می‌شود.</p>
                </div></div>
                </div></div>
                <?php
                return;
            endif; ?>

            <!-- ============== KPI ها ============== -->
            <div class="ss-stats">
                <div class="ss-stat">
                    <p class="ss-stat__label">کل مشتریان</p>
                    <div class="ss-stat__value"><?php echo esc_html( number_format_i18n( $total  ) ); ?></div>
                </div>
                <div class="ss-stat ss-stat--success">
                    <p class="ss-stat__label">مجموع ارزش خرید</p>
                    <div class="ss-stat__value" style="font-size:20px;"><?php echo esc_html( Money::price( $total_money ) ); ?></div>
                </div>
            </div>

            <!-- ============== کارت‌های سگمنت (به‌عنوان فیلتر) ============== -->
            <div class="ss-card nbz-seg-host">
                <div class="ss-card__header">
                    <div>
                        <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'list' ), Icons::allowed_html() ); ?> سگمنت‌ها <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'سگمنت‌های مشتریان' ), \Nabz\Support\HelpLink::allowed_html() ); ?></h2>
                        <p class="ss-card__desc">روی هر سگمنت بزنید تا مشتریان آن فیلتر شوند</p>
                    </div>
                    <button type="button" class="nbz-info-btn" data-nbz-modal="nbz-seg-help" title="معیار دسته‌بندی" aria-label="معیار دسته‌بندی">
                        <?php echo wp_kses( Icons::get( 'info' ), Icons::allowed_html() ); ?>
                    </button>
                </div>
                <div class="ss-card__body">
                    <div class="nbz-seg-grid">
                        <?php
                        $all_active = $seg_filter === '';
                        $all_url    = add_query_arg( array_diff_key( $persist, [ 'segment' => 1 ] ), $base_url );
                        ?>
                        <a href="<?php echo esc_url( $all_url ); ?>" class="nbz-seg-card<?php echo $all_active ? ' is-active' : ''; ?>" style="--seg:#0a0a0a" data-tip="نمایش همه‌ی مشتریان بدون فیلتر سگمنت">
                            <span class="nbz-seg-card__icon"><?php echo wp_kses( Icons::get( 'users' ), Icons::allowed_html() ); ?></span>
                            <span class="nbz-seg-card__count"><?php echo esc_html( number_format_i18n( $total  ) ); ?></span>
                            <span class="nbz-seg-card__label">همه مشتریان</span>
                        </a>
                        <?php foreach ( Segments::catalog() as $key => $meta ) :
                            $active = $seg_filter === $key;
                            $url    = add_query_arg( array_merge( $persist, [ 'segment' => $key, 'paged' => 1 ] ), $base_url );
                        ?>
                            <a href="<?php echo esc_url( $url ); ?>"
                               class="nbz-seg-card<?php echo $active ? ' is-active' : ''; ?>"
                               style="--seg:<?php echo esc_attr( $meta['color'] ); ?>"
                               data-tip="<?php echo esc_attr( $meta['desc'] ); ?>">
                                <span class="nbz-seg-card__icon"><?php echo wp_kses( Icons::get( $meta['icon'] ), Icons::allowed_html() ); ?></span>
                                <span class="nbz-seg-card__count"><?php echo esc_html( number_format_i18n( $counts[ $key ] ?? 0  ) ); ?></span>
                                <span class="nbz-seg-card__label"><?php echo esc_html( $meta['label'] ); ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <?php PremiumPreview::render_section( Features::SMART_CAMPAIGNS, 'customers' ); ?>

            <!-- ============== فیلترها: بازه زمانی + تگ + جستجو (آکاردئون) ============== -->
            <?php
            $range_presets = [ 3 => '۳ روز اخیر', 7 => '۷ روز اخیر', 30 => '۱ ماه اخیر', 365 => '۱ سال اخیر' ];
            $filters_active = $range !== '' || $tag_filter !== '' || $search !== '';
            ?>
            <div class="ss-card nbz-acc nbz-acc--overflow<?php echo $filters_active ? ' is-open' : ''; ?>">
                <div class="ss-card__header nbz-acc__header" role="button" tabindex="0" aria-expanded="<?php echo $filters_active ? 'true' : 'false'; ?>">
                    <div>
                        <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'list' ), Icons::allowed_html() ); ?> فیلترها <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'فیلتر مشتریان' ), \Nabz\Support\HelpLink::allowed_html() ); ?></h2>
                        <p class="ss-card__desc">فیلتر مشتریان بر اساس بازه زمانی آخرین خرید، تگ و جستجو</p>
                    </div>
                    <svg class="nbz-acc__chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="6 9 12 15 18 9"></polyline></svg>
                </div>
                <div class="nbz-acc__body">
                <div class="ss-card__body">
                    <!-- بازه زمانی آخرین خرید -->
                    <div class="nbz-filter-row">
                        <strong class="nbz-filter-row__label"><?php echo wp_kses( Icons::get( 'clock' ), Icons::allowed_html() ); ?> بازه آخرین خرید:</strong>
                        <a href="<?php echo esc_url( add_query_arg( array_diff_key( $persist, array_flip( [ 'range', 'from', 'to' ] ) ), $base_url ) ); ?>"
                           class="button button-small <?php echo $range === '' ? 'button-primary' : ''; ?>">همه</a>
                        <?php foreach ( $range_presets as $days => $lbl ) :
                            $r_url = add_query_arg( array_merge( array_diff_key( $persist, array_flip( [ 'from', 'to' ] ) ), [ 'range' => $days, 'paged' => 1 ] ), $base_url );
                        ?>
                            <a href="<?php echo esc_url( $r_url ); ?>" class="button button-small <?php echo (string) $range === (string) $days ? 'button-primary' : ''; ?>">
                                <?php echo esc_html( $lbl ); ?>
                            </a>
                        <?php endforeach; ?>
                        <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="nbz-daterange">
                            <input type="hidden" name="page" value="nabz-customers">
                            <?php if ( $seg_filter ) : ?><input type="hidden" name="segment" value="<?php echo esc_attr( $seg_filter ); ?>"><?php endif; ?>
                            <?php if ( $tag_filter ) : ?><input type="hidden" name="tag" value="<?php echo esc_attr( $tag_filter ); ?>"><?php endif; ?>
                            <?php if ( $search !== '' ) : ?><input type="hidden" name="s" value="<?php echo esc_attr( $search ); ?>"><?php endif; ?>
                            <input type="hidden" name="range" value="custom">
                            <span style="color:var(--ss-text-2)">از</span>
                            <div class="nbz-jdp">
                                <input type="text" class="nbz-jdp__display" readonly placeholder="انتخاب تاریخ" dir="ltr">
                                <input type="hidden" name="from" value="<?php echo esc_attr( $from_raw ); ?>">
                            </div>
                            <span style="color:var(--ss-text-2)">تا</span>
                            <div class="nbz-jdp">
                                <input type="text" class="nbz-jdp__display" readonly placeholder="انتخاب تاریخ" dir="ltr">
                                <input type="hidden" name="to" value="<?php echo esc_attr( $to_raw ); ?>">
                            </div>
                            <button type="submit" class="button button-small <?php echo $range === 'custom' ? 'button-primary' : ''; ?>">اعمال</button>
                        </form>
                    </div>

                    <!-- تگ‌ها -->
                    <div class="nbz-filter-row">
                        <strong class="nbz-filter-row__label"><?php echo wp_kses( Icons::get( 'tag' ), Icons::allowed_html() ); ?> تگ‌ها:</strong>
                        <?php if ( empty( $tags ) ) : ?>
                            <span style="color:var(--ss-text-2)">هنوز تگی ثبت نشده. از پروفایل هر کاربر تگ اضافه کنید.</span>
                        <?php else : ?>
                            <?php foreach ( $tags as $t => $cnt ) :
                                $active = $tag_filter === $t;
                                $t_url  = $active
                                    ? add_query_arg( array_diff_key( $persist, [ 'tag' => 1 ] ), $base_url )
                                    : add_query_arg( array_merge( $persist, [ 'tag' => $t, 'paged' => 1 ] ), $base_url );
                            ?>
                                <a href="<?php echo esc_url( $t_url ); ?>" class="button button-small <?php echo $active ? 'button-primary' : ''; ?>">
                                    <?php echo esc_html( $t ); ?> <span style="opacity:.6">(<?php echo (int) $cnt; ?>)</span>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <!-- جستجو -->
                    <div class="nbz-filter-row">
                        <strong class="nbz-filter-row__label"><?php echo wp_kses( Icons::get( 'list' ), Icons::allowed_html() ); ?> جستجو:</strong>
                        <form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" style="display:flex;gap:6px;align-items:center;">
                            <input type="hidden" name="page" value="nabz-customers">
                            <?php if ( $seg_filter ) : ?><input type="hidden" name="segment" value="<?php echo esc_attr( $seg_filter ); ?>"><?php endif; ?>
                            <?php if ( $tag_filter ) : ?><input type="hidden" name="tag" value="<?php echo esc_attr( $tag_filter ); ?>"><?php endif; ?>
                            <?php if ( $range !== '' ) : ?><input type="hidden" name="range" value="<?php echo esc_attr( $range ); ?>"><?php endif; ?>
                            <?php if ( $from_raw ) : ?><input type="hidden" name="from" value="<?php echo esc_attr( $from_raw ); ?>"><?php endif; ?>
                            <?php if ( $to_raw ) : ?><input type="hidden" name="to" value="<?php echo esc_attr( $to_raw ); ?>"><?php endif; ?>
                            <input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="جستجوی نام، موبایل یا ایمیل" class="regular-text" dir="rtl">
                            <button type="submit" class="button">جستجو</button>
                        </form>
                    </div>
                </div>
                </div><!-- /.nbz-acc__body -->
            </div>

            <!-- ============== جدول مشتریان ============== -->
            <div class="ss-card">
                <div class="ss-card__header"><div>
                    <h2 class="ss-card__title"><?php echo wp_kses( Icons::get( 'users' ), Icons::allowed_html() ); ?> فهرست مشتریان <?php echo wp_kses( \Nabz\Support\HelpLink::get( 'message-types', 'فهرست مشتریان' ), \Nabz\Support\HelpLink::allowed_html() ); ?></h2>
                    <p class="ss-card__desc"><?php echo esc_html( number_format_i18n( $found  ) ); ?> مشتری<?php echo $seg_filter ? ' در سگمنت «' . esc_html( Segments::label( $seg_filter ) ) . '»' : ''; ?></p>
                </div></div>
                <div class="ss-card__body">
                    <?php if ( empty( $rows ) ) : ?>
                        <p style="color:var(--ss-text-2);padding:20px;text-align:center;">مشتری‌ای با این فیلترها یافت نشد.</p>
                    <?php else : ?>
                        <table class="widefat striped" style="margin:0;">
                            <thead><tr>
                                <th>مشتری</th>
                                <th>سگمنت</th>
                                <th title="Recency / Frequency / Monetary">R/F/M</th>
                                <?php echo wp_kses_post( $this->sortable_th( 'frequency', 'سفارش', $orderby, $order, $persist, $base_url ) ); ?>
                                <?php echo wp_kses_post( $this->sortable_th( 'monetary', 'مجموع خرید', $orderby, $order, $persist, $base_url ) ); ?>
                                <?php echo wp_kses_post( $this->sortable_th( 'recency_days', 'آخرین خرید', $orderby, $order, $persist, $base_url ) ); ?>
                                <th>تگ‌ها</th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ( $rows as $row ) :
                                    $cid  = (int) $row['customer_id'];
                                    $seg  = (string) $row['segment'];
                                    $utags = $cid > 0 ? ( $row_tags[ $cid ] ?? [] ) : [];
                                    $edit  = $cid > 0 ? get_edit_user_link( $cid ) : '';
                                ?>
                                    <tr>
                                        <td>
                                            <span class="nbz-cust-name">
                                                <strong><?php echo esc_html( $row['display_name'] ?: ( $cid > 0 ? '#' . $cid : 'مهمان' ) ); ?></strong>
                                                <?php if ( $edit ) : ?>
                                                    <a href="<?php echo esc_url( $edit ); ?>" target="_blank" rel="noopener" class="nbz-user-link" title="مشاهده حساب کاربری در تب جدید" aria-label="مشاهده حساب کاربری">
                                                        <?php echo wp_kses( Icons::get( 'external' ), Icons::allowed_html() ); ?>
                                                    </a>
                                                <?php endif; ?>
                                            </span>
                                            <?php if ( $row['phone'] ) : ?><br><code dir="ltr" style="font-size:11px;"><?php echo esc_html( $row['phone'] ); ?></code><?php endif; ?>
                                        </td>
                                        <td>
                                            <span style="display:inline-block;padding:2px 10px;border-radius:8px;color:#fff;font-size:12px;white-space:nowrap;background:#0a0a0a">
                                                <?php echo esc_html( Segments::label( $seg ) ); ?>
                                            </span>
                                        </td>
                                        <td><code dir="ltr"><?php echo (int) $row['r_score']; ?>/<?php echo (int) $row['f_score']; ?>/<?php echo (int) $row['m_score']; ?></code></td>
                                        <td><?php echo esc_html( number_format_i18n( (int) $row['frequency']  ) ); ?></td>
                                        <td><strong><?php echo esc_html( Money::price( (float) $row['monetary'] ) ); ?></strong></td>
                                        <td><?php echo (int) $row['recency_days']; ?> روز</td>
                                        <td>
                                            <?php if ( $utags ) : ?>
                                                <?php foreach ( $utags as $t ) : ?><span class="nbz-tag-chip"><?php echo esc_html( $t ); ?></span> <?php endforeach; ?>
                                            <?php else : ?>—<?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>

                        <?php if ( $total_pages > 1 ) : ?>
                            <div class="tablenav" style="margin-top:12px;"><div class="tablenav-pages" style="float:none;text-align:center;">
                                <?php
                                echo wp_kses_post( paginate_links( [
                                    'base'      => add_query_arg( array_merge( $persist, [ 'paged' => '%#%' ] ), $base_url ),
                                    'format'    => '',
                                    'current'   => $page,
                                    'total'     => $total_pages,
                                    'prev_text' => '‹',
                                    'next_text' => '›',
                                ] ) );
                                ?>
                            </div></div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ============== مدال معیار دسته‌بندی ============== -->
            <div class="nbz-modal" id="nbz-seg-help" hidden>
                <div class="nbz-modal__backdrop" data-nbz-modal-close></div>
                <div class="nbz-modal__box" role="dialog" aria-modal="true" aria-label="معیار دسته‌بندی مشتریان">
                    <div class="nbz-modal__head">
                        <h2 class="nbz-modal__title"><?php echo wp_kses( Icons::get( 'info' ), Icons::allowed_html() ); ?> مشتری‌ها بر چه اساس دسته‌بندی می‌شوند؟</h2>
                        <button type="button" class="nbz-modal__close" data-nbz-modal-close aria-label="بستن"><?php echo wp_kses( Icons::get( 'x-circle' ), Icons::allowed_html() ); ?></button>
                    </div>
                    <div class="nbz-modal__body">
                        <p>هر خریدار بر اساس سفارش‌های پرداخت‌شدهٔ معتبر، امتیاز <strong>۱ تا ۵</strong> می‌گیرد (۵ = بهترین):</p>
                        <ul class="nbz-modal__rfm">
                            <li><strong>R (تازگی)</strong> — فاصله از آخرین خرید نسبت به چرخهٔ بازخرید فروشگاه و خود مشتری؛ تا یک چرخه هنوز R=4 یا R=5 است.</li>
                            <li><strong>F (تعداد)</strong> — تک‌خرید همیشه F=1 است؛ مشتریان تکراری با رتبهٔ میانی و بدون شکستن تصادفی مقادیر مساوی سنجیده می‌شوند.</li>
                            <li><strong>M (مبلغ)</strong> — مبلغ خالص خرید پس از بازپرداخت، در مقایسه با خریداران فروشگاه.</li>
                        </ul>
                        <p>سپس بر اساس این امتیازها در یکی از دسته‌های زیر قرار می‌گیرد (به‌ترتیب اولویت):</p>
                        <div class="nbz-modal__segs">
                            <?php foreach ( Segments::catalog() as $key => $meta ) : ?>
                                <div class="nbz-modal__seg">
                                    <span class="nbz-modal__seg-icon"><?php echo wp_kses( Icons::get( $meta['icon'] ), Icons::allowed_html() ); ?></span>
                                    <div>
                                        <strong><?php echo esc_html( $meta['label'] ); ?></strong>
                                        <p><?php echo esc_html( Segments::criterion( $key ) ); ?></p>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>

            </div><!-- /.nabz-wrap -->
        </div><!-- /.wrap -->

        <?php
    }

    /**
     * Turn a range selection into [from_utc, to_utc] datetime bounds compared
     * against `last_order_at` (stored UTC). Presets are «last N days from now»;
     * 'custom' reads from/to (Gregorian Y-m-d, interpreted as Tehran local) and
     * converts to UTC. Returns ['',''] when no range is active.
     *
     * @return array{0:string,1:string}
     */
    private function resolve_range( string $range, string $from_raw, string $to_raw ): array {
        if ( $range === '' ) {
            return [ '', '' ];
        }
        if ( $range === 'custom' ) {
            $tz   = new \DateTimeZone( 'Asia/Tehran' );
            $utc  = new \DateTimeZone( 'UTC' );
            $from = $to = '';
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from_raw ) ) {
                $d = \DateTime::createFromFormat( 'Y-m-d H:i:s', $from_raw . ' 00:00:00', $tz );
                if ( $d ) { $d->setTimezone( $utc ); $from = $d->format( 'Y-m-d H:i:s' ); }
            }
            if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $to_raw ) ) {
                $d = \DateTime::createFromFormat( 'Y-m-d H:i:s', $to_raw . ' 23:59:59', $tz );
                if ( $d ) { $d->setTimezone( $utc ); $to = $d->format( 'Y-m-d H:i:s' ); }
            }
            return [ $from, $to ];
        }
        $days = (int) $range;
        if ( $days <= 0 ) {
            return [ '', '' ];
        }
        return [ gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ), '' ];
    }

    /** Render a sortable column header that toggles asc/desc on the given key. */
    private function sortable_th( string $key, string $label, string $orderby, string $order, array $persist, string $base_url ): string {
        $is_active = $orderby === $key;
        $next      = $is_active && $order === 'DESC' ? 'ASC' : 'DESC';
        $arrow     = $is_active ? ( $order === 'DESC' ? ' ↓' : ' ↑' ) : '';
        $url       = add_query_arg( array_merge( $persist, [ 'orderby' => $key, 'order' => $next, 'paged' => 1 ] ), $base_url );
        return '<th><a href="' . esc_url( $url ) . '" style="text-decoration:none;color:inherit;">'
            . esc_html( $label ) . esc_html( $arrow ) . '</a></th>';
    }
}
