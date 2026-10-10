<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

final class BusinessCategories {
    public static function choices(): array {
        return [
            'home-kitchen'   => 'خانه و آشپزخانه',
            'home-appliance' => 'لوازم خانگی برقی',
            'fashion'        => 'مد و پوشاک',
            'grocery'        => 'مواد غذایی و سوپرمارکت',
            'beauty'         => 'آرایشی و بهداشتی',
            'tools'          => 'ابزارآلات و تجهیزات',
            'automotive'     => 'خودرو و موتورسیکلت',
            'culture-art'    => 'فرهنگی و هنری',
            'books'          => 'کتاب',
            'health-medical' => 'سلامت و پزشکی',
            'digital'        => 'کالای دیجیتال',
            'kids-toys'      => 'کودک و نوزاد و اسباب‌بازی',
            'sports-travel'  => 'ورزش و سفر',
            'gold-jewelry'   => 'طلا و جواهرات',
        ];
    }

}
