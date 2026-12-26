<?php
namespace Nabz\Product;

defined( 'ABSPATH' ) || exit;

/**
 * One authoritative feature catalogue for the base plugin and Premium add-on.
 *
 * The base plugin owns the shared data model and renders every screen. Premium declares
 * that its add-on is compatible. The connected site's subscription grants paid
 * access independently of the delivery wallet balance.
 */
final class Features {
    public const SMART_CAMPAIGNS     = 'smart_campaigns';
    public const MESSAGE_ANALYTICS   = 'message_analytics';
    public const WINBACK_AUTOMATION  = 'winback_automation';
    public const ADVANCED_AUTOMATION = 'advanced_automation';
    public const SMS_LOGIN           = 'sms_login';
    public const MESSENGERS          = 'messengers';
    public const CASHBACK_SMS        = 'cashback_sms';
    public const PERSONAL_SMS_GATEWAYS = 'personal_sms_gateways';

    /** @var array<string,array{label:string,description:string}> */
    private const PREMIUM = [
        self::PERSONAL_SMS_GATEWAYS => [
            'label'       => 'اتصال پنل پیامکی شخصی',
            'description' => 'ارسال پیامک و کد ورود از ملی‌پیامک، فراز، کاوه‌نگار، SMS.ir و قاصدک را فعال می‌کند.',
        ],
        self::SMART_CAMPAIGNS => [
            'label'       => 'کمپین هوشمند',
            'description' => 'پیشنهاد کمپین، انتخاب مخاطب، قالب‌های ذخیره‌شده و ارسال هدفمند را فعال می‌کند.',
        ],
        self::WINBACK_AUTOMATION => [
            'label'       => 'بازگشت خودکار مشتری',
            'description' => 'دنبالهٔ خودکار بازگرداندن مشتری‌های در خطر ریزش و غیرفعال را اجرا می‌کند.',
        ],
        self::ADVANCED_AUTOMATION => [
            'label'       => 'زمان‌بندی و اتوماسیون پیشرفته',
            'description' => 'قواعد سفارش مجدد، تخفیف پس از خرید، هشدار فروش و رفتار مشتری را باز می‌کند.',
        ],
        self::MESSENGERS => [
            'label'       => 'ارسال از پیام‌رسان‌ها',
            'description' => 'اتصال شماره، انتخاب کانال پیش‌فرض و مسیریابی پیام‌های فروشگاه روی پیام‌رسان‌ها را فعال می‌کند.',
        ],
    ];

    private function __construct() {}

    public static function is_premium_feature( string $feature ): bool {
        return isset( self::PREMIUM[ $feature ] );
    }

    public static function addon_loaded(): bool {
        // Older add-ons still register login, cart, shipment and cashback hooks.
        // Keep Lite working while the merchant updates the companion add-on.
        if ( defined( 'NABZ_PREMIUM_VERSION' ) && version_compare( NABZ_PREMIUM_VERSION, '1.3.0', '<' ) ) {
            return false;
        }
        return (bool) apply_filters(
            'nabz_premium_addon_loaded',
            defined( 'NABZ_PREMIUM_VERSION' )
        );
    }

    public static function premium_active(): bool {
        return self::addon_loaded() && PremiumEntitlement::active()
            && (bool) apply_filters( 'nabz_premium_entitled', true );
    }

    public static function available( string $feature ): bool {
        if ( ! self::is_premium_feature( $feature ) ) {
            return true;
        }
        $available = self::premium_active();
        return $available && (bool) apply_filters( 'nabz_feature_available', true, $feature );
    }

    /** @return array{label:string,description:string} */
    public static function meta( string $feature ): array {
        return self::PREMIUM[ $feature ] ?? [
            'label'       => 'قابلیت نبض',
            'description' => 'این قابلیت در نسخهٔ فعلی نبض در دسترس است.',
        ];
    }

    public static function edition(): string {
        // A loaded Premium package keeps its identity if Lite is incompatible.
        return defined( 'NABZ_PREMIUM_VERSION' ) ? 'premium' : 'lite';
    }

    public static function upgrade_url( string $feature = '' ): string {
        $site_id = (int) ( PremiumEntitlement::state()['site_id'] ?? 0 );
        $args = [
            'platform'      => 'woocommerce',
            'utm_source'   => 'nabz-lite',
            'utm_medium'   => 'wordpress-plugin',
            'utm_campaign' => 'premium-upgrade',
            'feature'      => sanitize_key( $feature ),
        ];
        if ( $site_id > 0 ) {
            $args['site_id'] = $site_id;
            $args['intent'] = 'subscribe';
        }
        $url = add_query_arg( $args, 'https://nabz.business/account' ) . ( $site_id > 0 ? '#purchase' : '#platforms' );

        return (string) apply_filters( 'nabz_premium_upgrade_url', $url, $feature );
    }
}
