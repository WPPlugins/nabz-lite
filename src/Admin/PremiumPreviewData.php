<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

use Nabz\Admin\Views\AnalyticsView;
use Nabz\Admin\Views\CampaignView;
use Nabz\Admin\Views\CustomerCampaignView;
use Nabz\Admin\Views\DeliveryRoutesView;
use Nabz\Admin\Views\MessengersView;
use Nabz\Admin\Views\SmsLoginView;
use Nabz\Admin\Views\TimingView;
use Nabz\Admin\Views\WinbackView;
use Nabz\Crm\Segments;
use Nabz\Product\Features;
use Nabz\Settings\Options;
use Nabz\Sms\MessageGroups;
use Nabz\Support\MessengerBrands;

/** Local presentation data only: never invokes paid services, queries or actions. */
final class PremiumPreviewData {
    public static function render( string $feature, bool $section = false, string $context = '' ): void {
        $s = Options::all();
        switch ( $feature ) {
            case Features::ADVANCED_AUTOMATION:
                ( new TimingView() )->render( $s );
                break;
            case Features::SMS_LOGIN:
                $fields = array_values( array_intersect( [ 'first_name', 'last_name', 'email' ], (array) ( $s['sms_login_register_fields'] ?? [] ) ) );
                // Saved definitions are displayed only; no user-meta discovery runs.
                $custom = array_values( array_filter( (array) ( $s['sms_login_custom_fields'] ?? [] ), 'is_array' ) );
                $slug = sanitize_title( (string) ( $s['sms_login_page_slug'] ?? 'login' ) );
                ( new SmsLoginView() )->render( $s, $fields, $custom, home_url( '/' . ( $slug ?: 'login' ) . '/' ), true );
                break;
            case Features::WINBACK_AUTOMATION:
                self::sample_note();
                ( new WinbackView() )->render( $s, [ 'active' => 12, 'converted' => 3, 'completed' => 8, 'recovered_revenue' => 1500000, 'recovered_orders' => 3 ] );
                break;
            case Features::MESSAGE_ANALYTICS:
                self::sample_note();
                $range = isset( $_GET['range'] ) && in_array( (int) $_GET['range'], [ 7, 30, 90 ], true ) ? (int) $_GET['range'] : 30;
                $groups = MessageGroups::groups();
                $cats = isset( $_GET['cats'] ) ? array_values( array_intersect( array_merge( array_keys( $groups ), [ 'other' ] ), explode( ',', sanitize_text_field( wp_unslash( (string) $_GET['cats'] ) ) ) ) ) : MessageGroups::default_keys();
                $daily = [];
                for ( $i = 0; $i < $range; $i++ ) {
                    $daily[] = [ 'date' => gmdate( 'Y-m-d', current_time( 'timestamp' ) - ( $range - 1 - $i ) * DAY_IN_SECONDS ), 'sent' => 12 + ( $i % 5 ) * 4, 'clicks' => 2 + $i % 4 ];
                }
                ( new AnalyticsView() )->render( [
                    'range' => $range, 'groups' => $groups, 'cats' => $cats,
                    'totals' => [ 'sent' => 600, 'clicks' => 100, 'unique_clicked' => 84, 'ctr' => 14 ],
                    'by_camp' => [ [ 'campaign' => 'order_completed', 'sent' => 120, 'clicks' => 24, 'unique_clicked' => 18, 'ctr' => 15, 'last_click' => null ] ],
                    'daily' => $daily,
                ] );
                break;
            case Features::MESSENGERS:
                self::sample_note();
                if ( $section ) {
                    ( new DeliveryRoutesView() )->render( [
                        'catalogue' => [ 'platforms' => self::platforms() ], 'routable' => array_column( self::platforms(), 'code' ),
                        'sms_enabled' => true, 'available' => true, 'labels' => MessageGroups::labels(), 'routes' => (array) ( $s['messenger_routes'] ?? [] ),
                    ] );
                } else {
                    ( new MessengersView() )->render( self::messengers() );
                }
                break;
            case Features::SMART_CAMPAIGNS:
                self::sample_note();
                if ( $context === 'customers' ) {
                    ( new CustomerCampaignView() )->render( [ [ 'segment' => 'at_risk', 'message' => 'منتظر خرید بعدی شما هستیم.', 'color' => Segments::color( 'at_risk' ), 'title' => 'بازگشت مشتری (نمونه)', 'desc' => 'نمونهٔ پیشنهاد برای مشتریان در خطر ریزش', 'count' => 12, 'cta' => 'آماده‌سازی کمپین' ] ], true );
                    break;
                }
                $view = new CampaignView();
                $view->render_business_category();
                $view->render( self::campaign() );
                break;
        }
    }

    private static function sample_note(): void {
        echo '<p class="nbz-premium-sample-note" role="note">اعداد، گزارش‌ها، مخاطبان و اتصال‌های این پیش‌نمایش نمونه‌اند و وضعیت واقعی فروشگاه نیستند. تنظیمات ذخیره‌شده تغییر نمی‌کنند.</p>';
    }

    private static function platforms(): array {
        $platforms = [];
        foreach ( [ 'eitaa', 'bale', 'whatsapp', 'telegram', 'soroushplus' ] as $code ) {
            $platforms[] = [ 'code' => $code, 'label' => MessengerBrands::label( $code ), 'link_method' => 'otp', 'supports_bot_token' => in_array( $code, [ 'bale', 'telegram' ], true ), 'per_minute' => 20, 'per_day' => 1000 ];
        }
        return $platforms;
    }

    private static function messengers(): array {
        $account = [ 'id' => 0, 'platform' => 'bale', 'phone' => '09xxxxxxxxx', 'status' => 'active', 'sent_today' => 0, 'per_day' => 1000 ];
        return [
            'preview' => true, 'catalogue' => [ 'available' => true, 'enabled' => true, 'platforms' => self::platforms(), 'max_accounts' => 0, 'used_accounts' => 1 ],
            'account_state' => [ 'available' => true ], 'accounts' => [ $account ],
            'platforms' => self::platforms(), 'platforms_are_fallback' => false, 'backend_available' => true,
            'sms_entitled' => true, 'sms_available' => true, 'sms_enabled' => true, 'sms_can_disable' => true,
            'default_messenger' => 'bale', 'price_toman' => 0, 'sent_today' => 0, 'used_accounts' => 1, 'max_accounts' => 0,
            'pending' => [ 'platform' => 'bale', 'phone' => '09xxxxxxxxx', 'needs_2fa' => true, 'mode' => 'otp', 'prompt_label' => 'کد تأیید', 'prompt_hint' => 'مرحلهٔ دوم اتصال (پیش‌نمایش قفل‌شده)' ],
        ];
    }

    private static function campaign(): array {
        $counts = array_fill_keys( array_keys( Segments::catalog() ), 12 );
        return [
            'preview' => true, 'counts' => $counts, 'tags' => [ 'مشتری ویژه (نمونه)' => 12 ],
            'custom_fields' => [ [ 'key' => 'city', 'label' => 'شهر (نمونه)', 'options' => [ [ 'value' => 'تهران', 'count' => 12 ] ] ] ],
            'templates' => [], 'delivery_channels' => array_merge( [ 'sms' ], array_column( self::platforms(), 'code' ) ),
            'selected_channel' => 'sms', 'smart_total' => array_sum( $counts ), 'campaigns_enabled' => true, 'segment_price_toman' => 500,
            'intelligence' => [
                'profile' => [ 'primary_category' => [ 'name' => 'فروشگاه نمونه', 'source' => 'preview' ], 'orders_analyzed' => 120, 'products_analyzed' => 24, 'average_order_value' => 500000 ],
                'objectives' => array_values( \Nabz\Crm\CampaignObjectives::choices() ),
                'frequency_cap_hours' => (int) Options::get( 'frequency_cap_hours', 72 ),
                'methodology' => [ 'summary' => 'در پریمیوم، پیشنهادها با سفارش‌ها و رفتار واقعی مشتریان فروشگاه محاسبه می‌شوند.', 'points' => [ 'انتخاب مخاطب از سگمنت‌های مشتریان', 'رعایت فاصلهٔ ارسال و حذف مخاطبان غیرمجاز' ] ],
                'opportunities' => [ [
                    'id' => 'preview-winback', 'segment' => 'at_risk', 'objective' => 'revenue', 'title' => 'بازگشت مشتریان در خطر ریزش (نمونه)',
                    'why' => 'نمونهٔ شکل پیشنهاد هوشمند؛ این تحلیل برای فروشگاه شما اجرا نشده است.', 'score' => 80, 'available' => true,
                    'audience' => [ 'matched' => 12, 'reachable' => 10, 'suppressed' => 2 ],
                    'prediction' => [ 'rate_low' => 2, 'rate_high' => 5, 'revenue_low' => 100000, 'revenue_high' => 250000, 'confidence' => 'early', 'disclaimer' => 'اعداد صرفاً نمونهٔ پیش‌نمایش هستند.' ],
                    'timing' => 'پس از گذشت چرخهٔ خرید', 'offer' => 'پیشنهاد بازگشت', 'why_now' => 'عبور از بازهٔ خرید معمول', 'why_audience' => 'سگمنت در خطر ریزش',
                    'exclusions' => [ 'مشتریانی که اخیراً پیام تبلیغاتی گرفته‌اند' ], 'cost_toman' => 5000, 'message' => 'مشتری عزیز، منتظر خرید بعدی شما هستیم.', 'destination' => home_url( '/' ),
                ] ],
            ],
        ];
    }
}
