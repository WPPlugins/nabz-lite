<?php
namespace Nabz\Orders;

defined( 'ABSPATH' ) || exit;

/** Resolves one deterministic shipment record from common WooCommerce sources. */
final class TrackingDetails {
    private const TRACKING_ITEMS_META = '_wc_shipment_tracking_items';

    /** Merchant-selected overrides saved with the WooCommerce order. */
    public const SHIPPING_METHOD_META = '_nabz_shipping_method';
    public const TRACKING_URL_META    = '_nabz_tracking_url';

    /**
     * Scalar metadata used by Iranian shipping plugins and common integrations.
     * More structured sources are intentionally evaluated first.
     */
    private const SCALAR_SOURCES = [
        'post_barcode'            => [ 'persian_woocommerce_shipping', '' ],
        '_tracking_number'        => [ 'tracking_number', '' ],
        '_shipping_tracking_number' => [ 'shipping_tracking_number', '' ],
        'tracking_number'         => [ 'tracking_number', '' ],
        '_tracking_code'          => [ 'tracking_code', '' ],
        'tracking_code'           => [ 'tracking_code', '' ],
        '_post_tracking_code'     => [ 'iran_post', 'پست ایران' ],
        'post_tracking_code'      => [ 'iran_post', 'پست ایران' ],
        '_tipax_tracking_code'    => [ 'tipax', 'تیپاکس' ],
        'tipax_tracking_code'     => [ 'tipax', 'تیپاکس' ],
        '_chapar_tracking_code'   => [ 'chapar', 'چاپار' ],
        'chapar_tracking_code'    => [ 'chapar', 'چاپار' ],
        '_mahex_tracking_code'    => [ 'mahex', 'ماهکس' ],
        'mahex_tracking_code'     => [ 'mahex', 'ماهکس' ],
    ];

    /**
     * @return array{tracking_code:string,shipping_method:string,tracking_url:string,source:string}
     */
    public static function resolve( $order ): array {
        $empty = [
            'tracking_code'   => '',
            'shipping_method' => self::order_shipping_method( $order ),
            'tracking_url'    => '',
            'source'          => '',
        ];
        if ( ! self::is_order( $order ) ) {
            return $empty;
        }

        $manual = self::sanitize_code( $order->get_meta( ShipmentNotification::TRACKING_CODE_META, true ) );
        if ( $manual !== '' ) {
            return self::finalized( [
                'tracking_code'   => $manual,
                'shipping_method' => self::order_shipping_method( $order ),
                'tracking_url'    => self::carrier_url( self::order_shipping_method( $order ) ),
                'source'          => 'nabz',
            ], $order );
        }

        $item = self::latest_tracking_item( $order->get_meta( self::TRACKING_ITEMS_META, true ) );
        if ( $item !== null ) {
            $provider = self::provider_label(
                $item['formatted_tracking_provider']
                    ?? $item['custom_tracking_provider']
                    ?? $item['tracking_provider']
                    ?? ''
            );
            $method = $provider !== '' ? $provider : self::order_shipping_method( $order );
            return self::finalized( [
                'tracking_code'   => self::sanitize_code( $item['tracking_number'] ?? '' ),
                'shipping_method' => $method,
                'tracking_url'    => self::item_url( $item, $order ),
                'source'          => 'woocommerce_shipment_tracking',
            ], $order );
        }

        foreach ( self::SCALAR_SOURCES as $meta_key => [ $source, $provider_hint ] ) {
            $code = self::sanitize_code( $order->get_meta( $meta_key, true ) );
            if ( $code === '' ) {
                continue;
            }
            $provider = $provider_hint;
            if ( $provider === '' ) {
                $provider = self::provider_label(
                    $order->get_meta( '_tracking_provider', true )
                        ?: $order->get_meta( 'tracking_provider', true )
                );
            }
            $method = $provider !== '' ? $provider : self::order_shipping_method( $order );
            if ( $method === '' && $meta_key === 'post_barcode' ) {
                $method = 'پست ایران';
            }
            $url = $order->get_meta( '_tracking_link', true )
                ?: $order->get_meta( 'tracking_link', true );
            $url = self::expand_url( $url, $code, $order );
            if ( $url === '' ) {
                $url = self::carrier_url( $method );
            }
            return self::finalized( [
                'tracking_code'   => $code,
                'shipping_method' => $method,
                'tracking_url'    => $url,
                'source'          => $source,
            ], $order );
        }

        return self::finalized( $empty, $order );
    }

    public static function sanitize_code( $raw ): string {
        $value = strtr( (string) $raw, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ] );
        $value = wp_strip_all_tags( $value, true );
        $value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
        $value = (string) preg_replace( '/[^A-Za-z0-9 _\/.\-]+/u', '', $value );
        $value = (string) preg_replace( '/\s+/u', ' ', trim( $value ) );
        return mb_substr( strtoupper( $value ), 0, 64 );
    }

    public static function sanitize_shipping_method( $raw ): string {
        $value = wp_strip_all_tags( (string) $raw, true );
        $value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
        $value = (string) preg_replace( '/\s+/u', ' ', trim( $value ) );
        return mb_substr( $value, 0, 80 );
    }

    /** Keep only an absolute HTTP(S) URL suitable for a pattern parameter. */
    public static function sanitize_tracking_url( $raw ): string {
        $url = trim( (string) $raw );
        if ( $url === '' ) {
            return '';
        }
        $scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
        $host   = trim( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || $host === '' ) {
            return '';
        }
        return mb_substr( esc_url_raw( $url ), 0, 2048 );
    }

    public static function stored_shipping_method( $order ): string {
        return self::is_order( $order )
            ? self::sanitize_shipping_method( $order->get_meta( self::SHIPPING_METHOD_META, true ) )
            : '';
    }

    public static function stored_tracking_url( $order ): string {
        return self::is_order( $order )
            ? self::sanitize_tracking_url( $order->get_meta( self::TRACKING_URL_META, true ) )
            : '';
    }

    /** @return array<string,mixed>|null */
    private static function latest_tracking_item( $items ): ?array {
        if ( ! is_array( $items ) ) {
            return null;
        }
        $selected = null;
        $selected_score = null;
        foreach ( array_values( $items ) as $index => $item ) {
            if ( ! is_array( $item ) || self::sanitize_code( $item['tracking_number'] ?? '' ) === '' ) {
                continue;
            }
            $date = $item['date_shipped'] ?? 0;
            $timestamp = is_numeric( $date ) ? (int) $date : (int) strtotime( (string) $date );
            $score = [ max( 0, $timestamp ), (int) $index ];
            if ( $selected_score === null || $score > $selected_score ) {
                $selected = $item;
                $selected_score = $score;
            }
        }
        return $selected;
    }

    /** @param array<string,mixed> $item */
    private static function item_url( array $item, $order ): string {
        foreach ( [ 'ast_tracking_link', 'formatted_tracking_link', 'tracking_link', 'custom_tracking_link' ] as $key ) {
            $url = self::expand_url( $item[ $key ] ?? '', self::sanitize_code( $item['tracking_number'] ?? '' ), $order );
            if ( $url !== '' ) {
                return $url;
            }
        }
        $provider = self::provider_label(
            $item['formatted_tracking_provider']
                ?? $item['custom_tracking_provider']
                ?? $item['tracking_provider']
                ?? ''
        );
        return self::carrier_url( $provider );
    }

    private static function expand_url( $raw, string $code, $order ): string {
        $url = trim( (string) $raw );
        if ( $url === '' ) {
            return '';
        }
        $postcode = method_exists( $order, 'get_shipping_postcode' )
            ? (string) $order->get_shipping_postcode()
            : '';
        $country = method_exists( $order, 'get_shipping_country' )
            ? (string) $order->get_shipping_country()
            : '';
        $url = str_replace(
            [ '%1$s', '%2$s', '%3$s', '%s' ],
            [ rawurlencode( $code ), rawurlencode( $postcode ), rawurlencode( $country ), rawurlencode( $code ) ],
            $url
        );
        $scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
        return in_array( $scheme, [ 'http', 'https' ], true ) ? esc_url_raw( $url ) : '';
    }

    private static function provider_label( $raw ): string {
        $value = self::sanitize_shipping_method( $raw );
        if ( $value === '' ) {
            return '';
        }
        $slug = strtolower( str_replace( [ '_', ' ' ], '-', $value ) );
        $map = [
            'tipax'       => 'تیپاکس',
            'tipaxco'     => 'تیپاکس',
            'chapar'      => 'چاپار',
            'mahex'       => 'ماهکس',
            'alopeyk'     => 'الوپیک',
            'iran-post'   => 'پست ایران',
            'iranpost'    => 'پست ایران',
            'post'        => 'پست ایران',
            'pishtaz'     => 'پست پیشتاز',
            'post-pishtaz'=> 'پست پیشتاز',
        ];
        return $map[ $slug ] ?? $value;
    }

    private static function order_shipping_method( $order ): string {
        if ( ! self::is_order( $order ) || ! method_exists( $order, 'get_shipping_method' ) ) {
            return '';
        }
        return self::provider_label( $order->get_shipping_method() );
    }

    private static function carrier_url( string $provider ): string {
        if ( strpos( $provider, 'تیپاکس' ) !== false ) {
            return 'https://tipaxco.com/tracking';
        }
        if ( strpos( $provider, 'چاپار' ) !== false ) {
            return 'https://chaparnet.com/track/';
        }
        if ( strpos( $provider, 'ماهکس' ) !== false ) {
            return 'https://mahex.com/tracking';
        }
        if ( strpos( $provider, 'پست' ) !== false ) {
            return 'https://tracking.post.ir/';
        }
        return '';
    }

    /**
     * @param array{tracking_code:string,shipping_method:string,tracking_url:string,source:string} $details
     * @return array{tracking_code:string,shipping_method:string,tracking_url:string,source:string}
     */
    private static function finalized( array $details, $order ): array {
        // The order-level merchant choice has higher priority than automatic
        // carrier discovery. Integrations still receive the last word through
        // nabz_order_tracking_details below.
        $method_override = self::stored_shipping_method( $order );
        $url_override    = self::stored_tracking_url( $order );
        if ( $method_override !== '' ) {
            $details['shipping_method'] = $method_override;
            $details['tracking_url'] = $url_override !== ''
                ? self::expand_url( $url_override, self::sanitize_code( $details['tracking_code'] ?? '' ), $order )
                : self::carrier_url( $method_override );
        } elseif ( $url_override !== '' ) {
            $details['tracking_url'] = self::expand_url(
                $url_override,
                self::sanitize_code( $details['tracking_code'] ?? '' ),
                $order
            );
        }

        $filtered = apply_filters( 'nabz_order_tracking_details', $details, $order );
        if ( ! is_array( $filtered ) ) {
            $filtered = $details;
        }
        $details['tracking_code'] = self::sanitize_code( $filtered['tracking_code'] ?? $details['tracking_code'] );
        $details['shipping_method'] = self::sanitize_shipping_method(
            $filtered['shipping_method'] ?? $details['shipping_method']
        );
        $details['tracking_url'] = self::expand_url(
            $filtered['tracking_url'] ?? $details['tracking_url'],
            $details['tracking_code'],
            $order
        );
        $details['source'] = sanitize_key( (string) ( $filtered['source'] ?? $details['source'] ) );

        // Pattern 2144 declares all three shipment fields. Ensure a complete,
        // usable payload even for a custom courier with no public tracking site.
        if ( $details['tracking_code'] !== '' ) {
            if ( $details['shipping_method'] === '' ) {
                $details['shipping_method'] = 'روش ارسال فروشگاه';
            }
            if ( $details['tracking_url'] === '' ) {
                $details['tracking_url'] = self::carrier_url( $details['shipping_method'] );
            }
            if ( $details['tracking_url'] === '' ) {
                $details['tracking_url'] = self::order_url( $order );
            }
        }
        return $details;
    }

    private static function order_url( $order ): string {
        $url = method_exists( $order, 'get_view_order_url' )
            ? self::sanitize_tracking_url( $order->get_view_order_url() )
            : '';
        return $url !== '' ? $url : home_url( '/' );
    }

    private static function is_order( $order ): bool {
        return is_object( $order ) && method_exists( $order, 'get_meta' );
    }
}
