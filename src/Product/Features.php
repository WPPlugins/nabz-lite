<?php
namespace Nabz\Product;

defined( 'ABSPATH' ) || exit;

/**
 * One authoritative feature catalogue for the base plugin and Premium add-on.
 *
 * The base plugin owns the shared data model and renders every screen. Premium declares
 * that its add-on is active. Marketplace licensing belongs to the encoded
 * add-on; account authentication and the delivery wallet are independent.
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

    /**
     * An active Premium add-on grants every paid feature for its lifetime.
     * Filters may narrow access but cannot unlock features without the add-on.
     */
    public static function premium_active(): bool {
        if ( ! self::addon_loaded() ) {
            return false;
        }
        return true;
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
        // Package identity is independent of marketplace entitlement. A loaded
        // Premium package stays Premium even while its paid runtime is locked.
        return defined( 'NABZ_PREMIUM_VERSION' ) ? 'premium' : 'lite';
    }

    public static function upgrade_url( string $feature = '' ): string {
        $url = add_query_arg( [
            'utm_source'   => 'nabz-lite',
            'utm_medium'   => 'wordpress-plugin',
            'utm_campaign' => 'premium-upgrade',
            'feature'      => sanitize_key( $feature ),
        ], 'https://nabz.business/wp/' );

        return (string) apply_filters( 'nabz_premium_upgrade_url', $url, $feature );
    }
}
