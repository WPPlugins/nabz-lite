<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

final class StoreIndustry {
    private const WOOCOMMERCE_INDUSTRIES = [
        'fashion-apparel-accessories' => 'fashion',
        'health-beauty' => 'beauty',
        'electronics-computers' => 'digital',
        'food-drink' => 'grocery',
        'home-furniture-garden' => 'home-kitchen',
        'sports-and-recreation' => 'sports-travel',
        'arts-and-crafts' => 'culture-art',
    ];

    private const CATALOGUE_TERMS = [
        'home-kitchen' => [ 'لوازم آشپزخانه', 'خانه و آشپزخانه', 'ظروف', 'قمقمه', 'تابه', 'قابلمه', 'kitchenware', 'cookware' ],
        'home-appliance' => [ 'لوازم خانگی برقی', 'یخچال', 'لباسشویی', 'ظرفشویی', 'جاروبرقی', 'مایکروویو', 'home appliance', 'home appliances' ],
        'fashion' => [ 'پوشاک', 'لباس', 'پیراهن', 'شلوار', 'مانتو', 'کفش', 'پوشیدنی', 'fashion', 'clothing', 'apparel', 'shoes' ],
        'grocery' => [ 'مواد غذایی', 'سوپرمارکت', 'خوراکی', 'قهوه', 'برنج', 'ادویه', 'grocery', 'food', 'coffee' ],
        'beauty' => [ 'لوازم آرایشی', 'آرایشی و بهداشتی', 'مراقبت پوست', 'شامپو', 'عطر', 'رژ لب', 'beauty', 'cosmetics', 'skincare' ],
        'tools' => [ 'ابزارآلات', 'ابزار برقی', 'دریل', 'پیچ گوشتی', 'چکش', 'tools', 'drill' ],
        'automotive' => [ 'لوازم خودرو', 'قطعات خودرو', 'لوازم یدکی', 'موتورسیکلت', 'روغن موتور', 'automotive', 'car parts' ],
        'culture-art' => [ 'فرهنگی و هنری', 'صنایع دستی', 'نقاشی', 'لوازم هنری', 'خوشنویسی', 'arts and crafts', 'art supplies' ],
        'books' => [ 'کتاب', 'کتاب کودک', 'رمان', 'ناشر', 'books', 'book', 'novel' ],
        'health-medical' => [ 'تجهیزات پزشکی', 'سلامت و پزشکی', 'فشارسنج', 'تب سنج', 'مکمل غذایی', 'medical', 'medical supplies' ],
        'digital' => [ 'کالای دیجیتال', 'گوشی موبایل', 'لپ تاپ', 'کامپیوتر', 'تبلت', 'هدفون', 'الکترونیک', 'electronics', 'laptop' ],
        'kids-toys' => [ 'اسباب بازی', 'سیسمونی', 'نوزاد', 'عروسک', 'toddler', 'toys', 'baby gear' ],
        'sports-travel' => [ 'ورزش و سفر', 'تجهیزات ورزشی', 'لوازم کمپینگ', 'دومیدانی', 'چمدان', 'کوهنوردی', 'camping', 'sporting goods' ],
        'gold-jewelry' => [ 'طلا', 'جواهر', 'جواهرات', 'گردنبند', 'شمش', 'jewelry', 'jewellery', 'gold' ],
    ];

    /** Infer an industry locally from the WooCommerce profile or catalogue. */
    public static function detect(): string {
        $profile = get_option( 'woocommerce_onboarding_profile', [] );
        $industries = is_array( $profile ) ? (array) ( $profile['industry'] ?? [] ) : [];
        $matches = [];
        foreach ( $industries as $industry ) {
            if ( is_string( $industry ) && isset( self::WOOCOMMERCE_INDUSTRIES[ $industry ] ) ) {
                $matches[ self::WOOCOMMERCE_INDUSTRIES[ $industry ] ] = true;
            }
        }
        if ( count( $matches ) === 1 ) {
            return array_key_first( $matches );
        }
        if ( ! taxonomy_exists( 'product_cat' ) ) {
            return '';
        }

        $products = get_posts( [
            'post_type' => 'product',
            'post_status' => 'publish',
            'numberposts' => 80,
            'orderby' => 'ID',
            'order' => 'DESC',
            'update_post_meta_cache' => false,
        ] );
        $counts = [];
        foreach ( $products as $product ) {
            $terms = get_the_terms( $product, 'product_cat' );
            $category = is_array( $terms )
                ? self::match_labels( array_merge( wp_list_pluck( $terms, 'name' ), wp_list_pluck( $terms, 'slug' ) ) )
                : '';
            if ( $category === '' ) {
                $category = self::match_labels( [ $product->post_title ] );
            }
            if ( $category !== '' ) {
                $counts[ $category ] = ( $counts[ $category ] ?? 0 ) + 1;
            }
        }
        arsort( $counts );
        $leader = array_key_first( $counts );
        // A mixed or mostly unrecognized catalog uses the general suggestions.
        return $leader !== null && $counts[ $leader ] * 2 > count( $products ) ? $leader : '';
    }

    private static function match_labels( array $labels ): string {
        $normalized = [];
        foreach ( $labels as $label ) {
            $label = strtolower( strtr( rawurldecode( (string) $label ), [ 'ي' => 'ی', 'ك' => 'ک' ] ) );
            $normalized[] = ' ' . trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $label ) ) . ' ';
        }
        $matches = [];
        foreach ( self::CATALOGUE_TERMS as $category => $keywords ) {
            foreach ( $keywords as $keyword ) {
                foreach ( $normalized as $label ) {
                    if ( strpos( $label, ' ' . $keyword . ' ' ) !== false ) {
                        $matches[ $category ] = true;
                    }
                }
            }
            if ( count( $matches ) > 1 ) {
                return '';
            }
        }
        return array_key_first( $matches ) ?? '';
    }
}
