<?php
/**
 * The product text and SEO fields that built-in templates write, by storage key.
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class Product_Fields {
    const COLUMNS = [ 'post_content', 'post_excerpt' ];

    /** @return string[] Field name => post column or meta key. */
    public static function for_template( $template_id ) {
        if ( 'product_description' === $template_id ) {
            return [ 'description' => 'post_content' ];
        }
        if ( 'product_short_description' === $template_id ) {
            return [ 'short_description' => 'post_excerpt' ];
        }
        return 'product_seo' === $template_id ? SEO_Fields::keys() : [];
    }

    public static function label( $key ) {
        $labels = [
            'post_content' => __( 'Description', 'product-data-generator' ),
            'post_excerpt' => __( 'Short description', 'product-data-generator' ),
        ];
        $seo = [
            'meta_title'       => __( 'SEO title', 'product-data-generator' ),
            'meta_description' => __( 'SEO description', 'product-data-generator' ),
            'focus_keyword'    => __( 'Focus keyword', 'product-data-generator' ),
        ];
        foreach ( SEO_Fields::keys() as $field => $meta_key ) {
            $labels[ $meta_key ] = $seo[ $field ];
        }
        return $labels[ $key ] ?? $key;
    }

    /** The stored value, not a cached one. */
    public static function read( $product_id, $key ) {
        if ( in_array( $key, self::COLUMNS, true ) ) {
            clean_post_cache( $product_id );
            return [ 'value' => (string) get_post_field( $key, $product_id, 'raw' ), 'exists' => true ];
        }
        wp_cache_delete( $product_id, 'post_meta' );
        return [ 'value' => (string) get_post_meta( $product_id, $key, true ), 'exists' => metadata_exists( 'post', $product_id, $key ) ];
    }

    /** Empty paragraphs, line breaks and spaces are not text. Anything else, embeds included, is. */
    public static function has_text( $product_id, $key ) {
        $value = self::read( $product_id, $key )['value'];
        return '' !== trim( preg_replace( '~<br\s*/?>|</?p(\s[^>]*)?>|&nbsp;|\xC2\xA0~i', '', $value ) );
    }

    /**
     * Put back an earlier value exactly.
     *
     * @return bool
     */
    public static function restore( $product_id, $key, $value, $existed ) {
        if ( in_array( $key, self::COLUMNS, true ) ) {
            $result = self::update_post( $product_id, [ $key => $value ] );
            if ( is_wp_error( $result ) || ! $result ) {
                return false;
            }
            do_action( 'woocommerce_update_product', $product_id, wc_get_product( $product_id ) );
        } elseif ( $existed ) {
            update_post_meta( $product_id, $key, wp_slash( $value ) );
        } else {
            delete_post_meta( $product_id, $key );
        }
        return self::read( $product_id, $key )['value'] === $value;
    }

    /**
     * wp_update_post() re-saves the title and both texts, and filters them when nobody is signed in.
     * Store the ones being changed as given, and the others exactly as they were.
     *
     * @return int|\WP_Error
     */
    public static function update_post( $product_id, array $changes ) {
        clean_post_cache( $product_id );
        $exact = [];
        foreach ( array_merge( [ 'post_title' ], self::COLUMNS ) as $column ) {
            $exact[ $column ] = array_key_exists( $column, $changes ) ? $changes[ $column ] : (string) get_post_field( $column, $product_id, 'raw' );
        }
        $keep = static function( $data, $postarr ) use ( $product_id, $exact ) {
            return (int) ( $postarr['ID'] ?? 0 ) === (int) $product_id ? array_merge( $data, wp_slash( $exact ) ) : $data;
        };
        add_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX, 2 );
        try {
            return wp_update_post( wp_slash( [ 'ID' => $product_id ] + $changes ), true );
        } finally {
            remove_filter( 'wp_insert_post_data', $keep, PHP_INT_MAX );
        }
    }
}
