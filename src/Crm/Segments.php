<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

/**
 * The RFM segment catalog + the rule-based classifier.
 *
 * Scores (r_score / f_score / m_score) are 1..5 values assigned by
 * {@see RfmScoring}: higher is always better. R follows the shop/customer
 * repurchase cycle; F and M are tie-safe ranks. Rule order encodes business
 * priority, so an overdue valuable buyer is rescued before being called a
 * current high-value customer.
 */
class Segments {
    /**
     * Static metadata for every segment key: Persian label, accent color, icon
     * key (from {@see \Nabz\Support\Icons}) and a short description shown on the
     * dashboard cards and the profile panel.
     *
     * @return array<string,array{label:string,color:string,icon:string,desc:string}>
     */
    public static function catalog(): array {
        return [
            'whale' => [
                'label' => 'نهنگ (پرارزش)',
                'color' => '#7c3aed',
                'icon'  => 'gift',
                'desc'  => 'مشتریان تکراری، فعال و جزو بالاترین سطح مبلغ خرید فروشگاه.',
            ],
            'loyal' => [
                'label' => 'مشتری وفادار',
                'color' => '#16a34a',
                'icon'  => 'heart',
                'desc'  => 'به‌تازگی و به‌دفعات خرید می‌کنند؛ ستون فقرات فروش.',
            ],
            'newcomer' => [
                'label' => 'تازه‌وارد',
                'color' => '#2563eb',
                'icon'  => 'play',
                'desc'  => 'اولین خریدشان هنوز داخل چرخهٔ طبیعی بازخرید فروشگاه است.',
            ],
            'at_risk' => [
                'label' => 'در خطر ریزش',
                'color' => '#f59e0b',
                'icon'  => 'warning',
                'desc'  => 'خرید تکراری داشته‌اند اما از چرخهٔ معمول بازخرید عقب افتاده‌اند.',
            ],
            'dormant' => [
                'label' => 'غیرفعال / از‌دست‌رفته',
                'color' => '#dc2626',
                'icon'  => 'clock',
                'desc'  => 'بیش از ۲٫۵ چرخهٔ خرید غایب‌اند و سابقهٔ فعالی ندارند.',
            ],
            'one_time' => [
                'label' => 'تک‌خرید',
                'color' => '#0891b2',
                'icon'  => 'cart',
                'desc'  => 'یک خرید داشته‌اند؛ زمان مناسب برای ترغیب هدفمند به خرید دوم.',
            ],
            'active' => [
                'label' => 'مشتری عادی',
                'color' => '#64748b',
                'icon'  => 'check-circle',
                'desc'  => 'مشتریان فعالی که در هیچ دسته‌ی خاصی نمی‌گنجند.',
            ],
        ];
    }

    public static function icon( string $key ): string {
        return self::catalog()[ $key ]['icon'] ?? 'dot';
    }

    /**
     * Plain-Persian explanation of the rule that puts a customer in each segment,
     * kept in sync with {@see classify()} (same priority order). Shown in the
     * «معیار دسته‌بندی» modal on the CRM dashboard.
     *
     * @return array<string,string>
     */
    public static function criteria(): array {
        return [
            'whale'    => 'مشتری تکراری و هنوز فعال است (R حداقل ۳)، مبلغ خریدش در بالاترین رده (M = ۵) و دفعاتش متوسط به بالا است (F حداقل ۳).',
            'loyal'    => 'مشتری تکراری هنوز داخل یا نزدیک چرخهٔ خرید است (R حداقل ۳) و دفعات خرید بالایی دارد (F برابر ۴ یا ۵).',
            'newcomer' => 'دقیقاً یک سفارش معتبر دارد و هنوز بیش از یک چرخهٔ طبیعی فروشگاه از آن نگذشته است (R برابر ۴ یا ۵).',
            'at_risk'  => 'حداقل دو خرید معتبر داشته اما از چرخهٔ معمول بازخرید عقب افتاده است (R = ۲)، یا در R = ۱ هنوز سابقهٔ مبلغ/دفعات قابل‌توجهی دارد.',
            'dormant'  => 'بیش از ۲٫۵ برابر چرخهٔ مورد انتظار خرید نکرده (R = ۱) و سابقه‌اش برای گروه «در خطر» کافی نیست.',
            'one_time' => 'دقیقاً یک سفارش معتبر دارد؛ دیگر تازه‌وارد نیست ولی هنوز به مرز غیرفعال نرسیده است (R برابر ۲ یا ۳).',
            'active'   => 'مشتریان فعالی که در هیچ‌کدام از دسته‌های بالا قرار نگرفتند (حالت پیش‌فرض).',
        ];
    }

    public static function criterion( string $key ): string {
        return self::criteria()[ $key ] ?? '';
    }

    /** Ordered segment keys (priority order, highest first). */
    public static function keys(): array {
        return array_keys( self::catalog() );
    }

    public static function label( string $key ): string {
        return self::catalog()[ $key ]['label'] ?? $key;
    }

    public static function color( string $key ): string {
        return self::catalog()[ $key ]['color'] ?? '#64748b';
    }

    public static function exists( string $key ): bool {
        return isset( self::catalog()[ $key ] );
    }

    /**
     * Classify one customer into a segment key from its RFM scores and raw
     * frequency. First matching rule wins.
     *
     * @param int $r         Recency score 1..5 (5 = most recent).
     * @param int $f         Frequency score 1..5.
     * @param int $m         Monetary score 1..5.
     * @param int $frequency Raw order count (distinguishes one-time buyers).
     */
    public static function classify( int $r, int $f, int $m, int $frequency ): string {
        // Lapsed customers need rescue before any value/loyalty badge.
        if ( $frequency >= 2 && $r <= 2 && ( $r === 2 || $f >= 3 || $m >= 4 ) ) {
            return 'at_risk';
        }
        if ( $r === 1 ) {
            return 'dormant';
        }

        // Current, repeat high-value buyers outrank the broader loyal group.
        if ( $frequency >= 2 && $r >= 3 && $m === 5 && $f >= 3 ) {
            return 'whale';
        }
        if ( $frequency >= 2 && $r >= 3 && $f >= 4 ) {
            return 'loyal';
        }

        if ( $frequency === 1 && $r >= 4 ) {
            return 'newcomer';
        }
        if ( $frequency === 1 ) {
            return 'one_time';
        }
        return 'active';
    }
}
