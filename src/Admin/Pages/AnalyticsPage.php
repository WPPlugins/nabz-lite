<?php
namespace Nabz\Admin\Pages;

defined( 'ABSPATH' ) || exit;

use Nabz\Analytics\AnalyticsRepository;
use Nabz\Container;
use Nabz\Sms\MessageGroups;

/**
 * Admin dashboard for SMS link-tracking analytics.
 * - KPIs (sent, clicks, unique CTR)
 * - Per-campaign breakdown table
 * - Daily SVG sparkline (no external CDN dependency)
 */
class AnalyticsPage {
    private AnalyticsRepository $repo;

    public function __construct( Container $c ) {
        $this->repo = new AnalyticsRepository();
    }

    public function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        $range = isset( $_GET['range'] ) ? (int) $_GET['range'] : 30;
        if ( ! in_array( $range, [ 7, 30, 90 ], true ) ) $range = 30;

        $to_ts   = current_time( 'timestamp' );
        $from_ts = $to_ts - ( $range - 1 ) * DAY_IN_SECONDS;
        $from = gmdate( 'Y-m-d 00:00:00', $from_ts );
        $to   = gmdate( 'Y-m-d 23:59:59', $to_ts );

        // ── فیلتر دسته‌بندی (هماهنگ با گروه‌های صفحه‌ی پیام‌ها) ──
        // Show all real message categories by default, including historical types.
        $groups    = MessageGroups::groups();
        $cat_keys  = array_merge( array_keys( $groups ), [ 'other' ] );
        if ( isset( $_GET['cats'] ) ) {
            $raw  = explode( ',', sanitize_text_field( (string) wp_unslash( $_GET['cats'] ) ) );
            $cats = array_values( array_intersect( $cat_keys, array_map( 'trim', $raw ) ) );
        } else {
            $cats = $cat_keys;
        }

        $include       = MessageGroups::types_for( array_values( array_diff( $cats, [ 'other' ] ) ) );
        $include_other = in_array( 'other', $cats, true );
        [ $cf_where, $cf_params ] = $this->repo->campaign_filter_sql( $include, $include_other, MessageGroups::all_types() );

        $sent      = $this->repo->sent_summary( $from, $to, $include, $include_other, MessageGroups::all_types() );
        $totals    = $this->repo->merge_totals(
            $this->repo->totals( $from, $to, $cf_where, $cf_params ),
            $sent
        );
        $by_camp   = $this->repo->merge_by_campaign(
            $this->repo->by_campaign( $from, $to, $cf_where, $cf_params ),
            $sent
        );
        $daily     = $this->repo->merge_daily_series(
            $this->repo->daily_series( $from, $to, $cf_where, $cf_params ),
            $sent
        );

        ( new \Nabz\Admin\Views\AnalyticsView() )->render( compact( 'range', 'groups', 'cats', 'totals', 'by_camp', 'daily' ) );
    }
}
