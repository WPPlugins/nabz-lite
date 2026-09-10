<?php
namespace Nabz\Crm;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- The query is assembled from a bounded list of %d placeholders and passed through prepare().

/**
 * Free-form manual customer tags (e.g. «صنف طلافروش», «عمده‌فروش»).
 *
 * Tags are the manual counterpart to the automatic RFM segment: the merchant
 * asked to group customers «by line of business», which no fixed rule can know.
 * They are stored as a JSON array in the `nabz_tags` user-meta so they live with
 * the WooCommerce customer and survive RFM recomputes. Guests (no user account)
 * cannot be tagged.
 */
class Tags {
    public const META_KEY = 'nabz_tags';

    /** Request-local caches keep the admin customer table from doing N+1 reads. */
    private static ?array $user_cache = [];
    private static ?array $all_counts_cache = null;

    /** Tags currently on a customer. @return string[] */
    public static function for_user( int $user_id ): array {
        if ( $user_id <= 0 ) {
            return [];
        }
        if ( array_key_exists( $user_id, self::$user_cache ) ) {
            return self::$user_cache[ $user_id ];
        }
        $raw = get_user_meta( $user_id, self::META_KEY, true );
        if ( is_array( $raw ) ) {
            return self::$user_cache[ $user_id ] = array_values( array_filter( array_map( 'strval', $raw ), 'strlen' ) );
        }
        return self::$user_cache[ $user_id ] = [];
    }

    /**
     * Load tags for many users in one usermeta query.
     *
     * The customer dashboard renders up to 25 rows. Calling get_user_meta()
     * once per row turns a cheap page into 25 uncached database requests on a
     * cold object cache, so callers should use this bulk path instead.
     *
     * @param int[] $user_ids
     * @return array<int,string[]>
     */
    public static function for_users( array $user_ids ): array {
        global $wpdb;

        $ids = [];
        foreach ( $user_ids as $id ) {
            $id = (int) $id;
            if ( $id > 0 ) {
                $ids[ $id ] = true;
            }
        }
        $ids = array_keys( $ids );
        if ( empty( $ids ) ) {
            return [];
        }

        $out       = [];
        $uncached  = [];
        foreach ( $ids as $id ) {
            if ( array_key_exists( $id, self::$user_cache ) ) {
                $out[ $id ] = self::$user_cache[ $id ];
            } else {
                $uncached[] = $id;
            }
        }

        if ( ! empty( $uncached ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $uncached ), '%d' ) );
            $sql = "SELECT user_id, meta_value FROM {$wpdb->usermeta}
                    WHERE meta_key = %s AND user_id IN ({$placeholders})";
            $rows = $wpdb->get_results(
                $wpdb->prepare( $sql, array_merge( [ self::META_KEY ], $uncached ) ),
                ARRAY_A
            );
            foreach ( (array) $rows as $row ) {
                $id   = (int) ( $row['user_id'] ?? 0 );
                $tags = maybe_unserialize( $row['meta_value'] ?? '' );
                if ( $id <= 0 || ! is_array( $tags ) ) {
                    continue;
                }
                self::$user_cache[ $id ] = array_values( array_filter( array_map( 'strval', $tags ), 'strlen' ) );
            }
            // A missing meta row is a valid empty tag set; cache it too.
            foreach ( $uncached as $id ) {
                if ( ! array_key_exists( $id, self::$user_cache ) ) {
                    self::$user_cache[ $id ] = [];
                }
                $out[ $id ] = self::$user_cache[ $id ];
            }
        }

        return $out;
    }

    /** Replace the whole tag set for a customer. @param string[] $tags */
    public static function set( int $user_id, array $tags ): void {
        if ( $user_id <= 0 ) {
            return;
        }
        $clean = [];
        foreach ( $tags as $t ) {
            $t = self::normalize( (string) $t );
            if ( $t !== '' && ! in_array( $t, $clean, true ) ) {
                $clean[] = $t;
            }
        }
        if ( $clean ) {
            update_user_meta( $user_id, self::META_KEY, $clean );
        } else {
            delete_user_meta( $user_id, self::META_KEY );
        }
        self::$user_cache[ $user_id ] = $clean;
        self::$all_counts_cache       = null;
    }

    public static function add( int $user_id, string $tag ): void {
        $tag = self::normalize( $tag );
        if ( $tag === '' ) {
            return;
        }
        $tags = self::for_user( $user_id );
        if ( ! in_array( $tag, $tags, true ) ) {
            $tags[] = $tag;
            self::set( $user_id, $tags );
        }
    }

    public static function remove( int $user_id, string $tag ): void {
        $tag  = self::normalize( $tag );
        $tags = array_values( array_filter( self::for_user( $user_id ), static fn ( $t ) => $t !== $tag ) );
        self::set( $user_id, $tags );
    }

    /**
     * Parse a comma/newline separated free-text string into a clean tag list.
     * @return string[]
     */
    public static function parse( string $text ): array {
        $parts = preg_split( '/[,\n،]+/u', $text );
        $out   = [];
        foreach ( (array) $parts as $p ) {
            $p = self::normalize( (string) $p );
            if ( $p !== '' && ! in_array( $p, $out, true ) ) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * Every distinct tag in use, with how many customers carry it. Used to build
     * the tag filter on the CRM dashboard.
     *
     * @return array<string,int> tag => customer count, sorted by count desc.
     */
    public static function all_with_counts(): array {
        if ( is_array( self::$all_counts_cache ) ) {
            return self::$all_counts_cache;
        }
        global $wpdb;
        $rows = $wpdb->get_col( $wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s",
            self::META_KEY
        ) );
        $counts = [];
        foreach ( (array) $rows as $blob ) {
            $tags = maybe_unserialize( $blob );
            if ( ! is_array( $tags ) ) {
                continue;
            }
            foreach ( $tags as $t ) {
                $t = (string) $t;
                if ( $t === '' ) {
                    continue;
                }
                $counts[ $t ] = ( $counts[ $t ] ?? 0 ) + 1;
            }
        }
        arsort( $counts );
        return self::$all_counts_cache = $counts;
    }

    /**
     * User IDs carrying a given tag. The LIKE pre-filter narrows the meta rows;
     * each candidate is then re-checked exactly to avoid substring false matches
     * (the meta value is a serialized array).
     *
     * @return int[]
     */
    public static function user_ids_with( string $tag ): array {
        $tag = self::normalize( $tag );
        if ( $tag === '' ) {
            return [];
        }
        $q = new \WP_User_Query( [
            'meta_key'     => self::META_KEY,
            'meta_value'   => $tag,
            'meta_compare' => 'LIKE',
            'fields'       => 'ID',
            'number'       => 5000,
        ] );
        $out = [];
        $ids = array_map( 'intval', $q->get_results() );
        foreach ( self::for_users( $ids ) as $uid => $tags ) {
            if ( in_array( $tag, $tags, true ) ) {
                $out[] = $uid;
            }
        }
        return $out;
    }

    private static function normalize( string $tag ): string {
        return trim( sanitize_text_field( $tag ) );
    }
}
