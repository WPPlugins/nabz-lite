<?php
namespace Nabz\Product;

defined( 'ABSPATH' ) || exit;

use Nabz\Settings\Options;

/**
 * One authoritative feature catalogue for the base plugin and Premium add-on.
 *
 * The base plugin owns the shared data model and renders every screen. Premium declares
 * that its add-on is present and boots the paid runtime only when the backend
 * also confirms an active subscription for this installation.
 */
final class Features {
    public const SMART_CAMPAIGNS     = 'smart_campaigns';
    public const MESSAGE_ANALYTICS   = 'message_analytics';
    public const WINBACK_AUTOMATION  = 'winback_automation';
    public const ADVANCED_AUTOMATION = 'advanced_automation';
    public const SMS_LOGIN           = 'sms_login';
    public const MESSENGERS          = 'messengers';
    public const CASHBACK_SMS        = 'cashback_sms';

    /** @var array<string,array{label:string,description:string}> */
    private const PREMIUM = [
        self::SMART_CAMPAIGNS => [
            'label'       => 'کمپین هوشمند',
            'description' => 'پیشنهاد کمپین، انتخاب مخاطب، قالب‌های ذخیره‌شده و ارسال هدفمند را فعال می‌کند.',
        ],
        self::MESSAGE_ANALYTICS => [
            'label'       => 'آنالیتیکس پیام‌ها',
            'description' => 'کلیک، نرخ تبدیل و عملکرد هر نوع پیام و کمپین را در بازه‌های زمانی نشان می‌دهد.',
        ],
        self::WINBACK_AUTOMATION => [
            'label'       => 'بازگشت خودکار مشتری',
            'description' => 'دنبالهٔ خودکار بازگرداندن مشتری‌های در خطر ریزش و غیرفعال را اجرا می‌کند.',
        ],
        self::ADVANCED_AUTOMATION => [
            'label'       => 'زمان‌بندی و اتوماسیون پیشرفته',
            'description' => 'قواعد سبد رهاشده، سفارش مجدد، هشدار فروش و رفتار مشتری را باز می‌کند.',
        ],
        self::SMS_LOGIN => [
            'label'       => 'ورود و پرداخت با OTP',
            'description' => 'ورود پیامکی، فرم برندشده و تأیید شماره در تسویه‌حساب ووکامرس را فعال می‌کند.',
        ],
        self::MESSENGERS => [
            'label'       => 'ارسال از پیام‌رسان‌ها',
            'description' => 'اتصال شماره، انتخاب کانال پیش‌فرض و مسیریابی پیام‌های فروشگاه روی پیام‌رسان‌ها را فعال می‌کند.',
        ],
        self::CASHBACK_SMS => [
            'label'       => 'پیامک‌های خودکار کش‌بک',
            'description' => 'به مشتری می‌گوید چه مقدار اعتبار گرفته یا خرج کرده و چه موجودی‌ای به‌زودی منقضی می‌شود.',
        ],
    ];

    private function __construct() {}

    public static function is_premium_feature( string $feature ): bool {
        return isset( self::PREMIUM[ $feature ] );
    }

    public static function addon_loaded(): bool {
        return (bool) apply_filters(
            'nabz_premium_addon_loaded',
            defined( 'NABZ_PREMIUM_VERSION' )
        );
    }

    /**
     * Premium requires both pieces: the add-on and a server-confirmed account.
     * Filters may narrow access (for staged rollouts or emergency shutdowns),
     * but they must never elevate an inactive license into a paid entitlement.
     */
    public static function premium_active(): bool {
        if ( ! self::addon_loaded() ) {
            return false;
        }
        $entitled = Options::license_active();
        return $entitled && (bool) apply_filters( 'nabz_premium_entitled', true );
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
        return self::premium_active() ? 'premium' : 'lite';
    }

    public static function upgrade_url( string $feature = '' ): string {
        $url = add_query_arg( [
            'utm_source'   => 'nabz-lite',
            'utm_medium'   => 'wordpress-plugin',
            'utm_campaign' => 'premium-upgrade',
            'feature'      => sanitize_key( $feature ),
        ], 'https://nabz.business/account' ) . '#purchase';

        return (string) apply_filters( 'nabz_premium_upgrade_url', $url, $feature );
    }
}
