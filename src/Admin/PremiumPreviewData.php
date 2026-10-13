<?php
namespace Nabz\Admin;

defined( 'ABSPATH' ) || exit;

use Nabz\Admin\Views\CampaignView;
use Nabz\Admin\Views\CustomerCampaignView;
use Nabz\Admin\Views\DeliveryRoutesView;
use Nabz\Admin\Views\MessengersView;
use Nabz\Admin\Views\SmsLoginView;
use Nabz\Admin\Views\TimingView;
use Nabz\Admin\Views\WinbackView;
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
                self::data_note();
                ( new WinbackView() )->render( $s );
                break;
            case Features::MESSENGERS:
                self::data_note();
                if ( $section ) {
                    ( new DeliveryRoutesView() )->render( [
                        'preview' => true,
                        'catalogue' => [ 'platforms' => self::platforms() ], 'routable' => array_column( self::platforms(), 'code' ),
                        'sms_enabled' => true, 'available' => true, 'labels' => MessageGroups::labels(), 'routes' => (array) ( $s['messenger_routes'] ?? [] ),
                    ] );
                } else {
                    ( new MessengersView() )->render( self::messengers() );
                }
                break;
            case Features::SMART_CAMPAIGNS:
                self::data_note();
                if ( $context === 'customers' ) {
                    ( new CustomerCampaignView() )->render( [], true );
                    break;
                }
                $view = new CampaignView();
                $view->render_business_category();
                $view->render( self::campaign() );
                break;
        }
    }

    private static function data_note(): void {
        echo '<p class="nbz-premium-sample-note" role="note">این پیش‌نمایش فقط تنظیمات را نشان می‌دهد. آمار عملکرد، مخاطبان و وضعیت اتصال‌ها در این حالت در دسترس نیستند؛ پس از فعال‌سازی پریمیوم، داده‌های واقعی نمایش داده می‌شوند. تنظیمات ذخیره‌شده تغییر نمی‌کنند.</p>';
    }

    private static function platforms(): array {
        $platforms = [];
        foreach ( [ 'eitaa', 'bale', 'whatsapp', 'telegram', 'soroushplus' ] as $code ) {
            $platforms[] = [ 'code' => $code, 'label' => MessengerBrands::label( $code ), 'link_method' => 'otp', 'supports_bot_token' => in_array( $code, [ 'bale', 'telegram' ], true ) ];
        }
        return $platforms;
    }

    private static function messengers(): array {
        return [
            'preview' => true, 'catalogue' => [ 'available' => false, 'enabled' => false, 'platforms' => self::platforms() ],
            'account_state' => [ 'available' => false ], 'accounts' => [],
            'platforms' => self::platforms(), 'platforms_are_fallback' => false, 'backend_available' => false,
            'sms_entitled' => false, 'sms_available' => false, 'sms_enabled' => (bool) Options::get( 'sms_channel_enabled', true ), 'sms_can_disable' => true,
            'default_messenger' => (string) Options::get( 'default_messenger_channel', '' ), 'price_toman' => null, 'sent_today' => null, 'used_accounts' => null, 'max_accounts' => null,
            'pending' => [ 'needs_2fa' => true, 'mode' => 'otp', 'prompt_label' => 'کد تأیید', 'prompt_hint' => 'فرم تأیید اتصال؛ در پیش‌نمایش کدی ارسال نمی‌شود.' ],
        ];
    }

    private static function campaign(): array {
        return [
            'preview' => true, 'counts' => [], 'tags' => [], 'custom_fields' => [],
            'templates' => [], 'delivery_channels' => array_merge( [ 'sms' ], array_column( self::platforms(), 'code' ) ),
            'selected_channel' => 'sms', 'smart_total' => null, 'campaigns_enabled' => true, 'segment_price_toman' => null,
            'intelligence' => [
                'objectives' => array_values( \Nabz\Crm\CampaignObjectives::choices() ),
                'frequency_cap_hours' => (int) Options::get( 'frequency_cap_hours', 72 ),
                'methodology' => [ 'summary' => 'در پریمیوم، پیشنهادها با سفارش‌ها و رفتار واقعی مشتریان فروشگاه محاسبه می‌شوند.', 'points' => [ 'انتخاب مخاطب از سگمنت‌های مشتریان', 'رعایت فاصلهٔ ارسال و حذف مخاطبان غیرمجاز' ] ],
                'opportunities' => [],
            ],
        ];
    }
}
