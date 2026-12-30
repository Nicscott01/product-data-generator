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

    /** More than one stored row: a single-value write or restore cannot tell them apart. */
    public static function is_stored_twice( $product_id, $key ) {
        global $wpdb;
        return ! in_array( $key, self::COLUMNS, true ) && (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $product_id, $key
        ) ) > 1;
    }

    /** Empty paragraphs, line breaks and spaces are not text. Anything else, embeds included, is. */
    public static function has_text( $product_id, $key ) {
        return ! self::is_blank( self::read( $product_id, $key )['value'] );
    }

    public static function is_blank( $value ) {
        return '' === trim( preg_replace( '~<br\s*/?>|</?p(\s[^>]*)?>|&nbsp;|\xC2\xA0~i', '', $value ) );
    }

    /**
     * Write one field, only if it is still stored as it was read, in one statement. No other field
     * is re-saved, so a product edit made in the meantime is never overwritten.
     *
     * @param array  $before What read() returned when the change was decided.
     * @param string $value  The new value, as it should be stored.
     * @param bool   $delete Remove the meta value instead.
     * @return string 'written', 'changed' (someone else saved first) or 'failed'.
     */
    public static function swap( $product_id, $key, array $before, $value, $delete = false ) {
        if ( ! $delete && $before['exists'] && $before['value'] === $value ) {
            return self::read( $product_id, $key ) === $before ? 'written' : 'changed';
        }
        $rows = in_array( $key, self::COLUMNS, true )
            ? self::swap_column( $product_id, $key, $before['value'], $value )
            : self::swap_meta( $product_id, $key, $before, $value, $delete );

        // Trust what is stored, not what the write claimed.
        $now = self::read( $product_id, $key );
        if ( $delete ? ! $now['exists'] : ( $now['exists'] && $now['value'] === $value ) ) {
            return 'written';
        }
        if ( $now !== $before ) {
            return $rows ? 'written' : 'changed';
        }
        return 'failed';
    }

    /** Then tell WordPress, WooCommerce and other plugins what an ordinary update tells them. */
    private static function swap_column( $product_id, $column, $old, $value ) {
        global $wpdb;
        clean_post_cache( $product_id );
        $before = get_post( $product_id );
        if ( ! $before || ! in_array( $column, self::COLUMNS, true ) ) {
            return 0;
        }
        // What an ordinary update offers before it saves: a veto, then notice.
        $data = array_merge( get_object_vars( $before ), [ $column => $value ] );
        if ( apply_filters( 'wp_insert_post_empty_content', false, wp_slash( $data ) ) ) {
            return 0;
        }
        do_action( 'pre_post_update', $product_id, $data );
        $rows = $wpdb->query( $wpdb->prepare(
            // HEX compares the exact bytes, whatever the column's collation.
            "UPDATE {$wpdb->posts} SET {$column} = %s, post_modified = %s, post_modified_gmt = %s WHERE ID = %d AND HEX({$column}) = HEX(%s)",
            $value, current_time( 'mysql' ), current_time( 'mysql', true ), $product_id, $old
        ) );
        if ( ! $rows ) {
            return 0;
        }
        clean_post_cache( $product_id );
        if ( function_exists( 'wc_delete_product_transients' ) ) {
            wc_delete_product_transients( $product_id );
        }
        $after = get_post( $product_id );
        wp_transition_post_status( $after->post_status, $before->post_status, $after );
        do_action( "edit_post_{$after->post_type}", $product_id, $after );
        do_action( 'edit_post', $product_id, $after );
        $after = get_post( $product_id );
        do_action( 'post_updated', $product_id, $after, $before );
        do_action( "save_post_{$after->post_type}", $product_id, $after, true );
        do_action( 'save_post', $product_id, $after, true );
        do_action( 'wp_insert_post', $product_id, $after, true );
        wp_after_insert_post( $after, true, $before );
        return $rows;
    }

    /** The metadata API cannot compare exactly, so write the row here with its filters and actions. */
    private static function swap_meta( $product_id, $key, array $before, $value, $delete ) {
        global $wpdb;
        if ( $delete ) {
            $filtered = apply_filters( 'delete_post_metadata', null, $product_id, $key, '', false );
        } elseif ( $before['exists'] ) {
            $filtered = apply_filters( 'update_post_metadata', null, $product_id, $key, $value, '' );
        } else {
            $filtered = apply_filters( 'add_post_metadata', null, $product_id, $key, $value, false );
        }
        if ( null !== $filtered ) {
            return 0; // Another plugin took the write over; read-back decides whether it saved.
        }

        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT meta_id FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $product_id, $key ) );
        if ( $delete ) {
            do_action( 'delete_post_meta', $ids, $product_id, $key, '' );
            $rows = $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND HEX(meta_value) = HEX(%s)",
                $product_id, $key, $before['value']
            ) );
        } elseif ( $before['exists'] ) {
            foreach ( $ids as $id ) {
                do_action( 'update_post_meta', $id, $product_id, $key, $value );
            }
            $rows = $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND HEX(meta_value) = HEX(%s)",
                $value, $product_id, $key, $before['value']
            ) );
        } else {
            do_action( 'add_post_meta', $product_id, $key, $value );
            $rows = $wpdb->query( $wpdb->prepare(
                "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT %d, %s, %s FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s)",
                $product_id, $key, $value, $product_id, $key
            ) );
            $ids = [ $wpdb->insert_id ];
        }
        wp_cache_delete( $product_id, 'post_meta' );
        if ( $rows && $delete ) {
            do_action( 'deleted_post_meta', $ids, $product_id, $key, '' );
        } elseif ( $rows ) {
            foreach ( $ids as $id ) {
                do_action( $before['exists'] ? 'updated_post_meta' : 'added_post_meta', $id, $product_id, $key, $value );
            }
        }
        return $rows;
    }

    /**
     * wp_update_post() re-saves the title and both texts, and filters them when nobody is signed in.
     * Store them exactly as they were. For changes that are not to these texts, such as status.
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
