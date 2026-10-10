<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

final class CampaignObjectives {
    public static function choices(): array {
        return [
            'revenue' => [
                'key' => 'revenue',
                'title' => 'افزایش فروش',
                'description' => 'فرصت‌هایی با ظرفیت درآمد بیشتر در اولویت قرار می‌گیرند.',
            ],
            'second_purchase' => [
                'key' => 'second_purchase',
                'title' => 'خرید دوم',
                'description' => 'تازه‌واردها و مشتریان تک‌خرید در اولویت قرار می‌گیرند.',
            ],
            'reactivation' => [
                'key' => 'reactivation',
                'title' => 'بازگشت مشتری',
                'description' => 'مشتریان در خطر ریزش و غیرفعال در اولویت قرار می‌گیرند.',
            ],
            'retention' => [
                'key' => 'retention',
                'title' => 'حفظ وفاداری',
                'description' => 'مشتریان وفادار و پرارزش در اولویت قرار می‌گیرند.',
            ],
        ];
    }

}
