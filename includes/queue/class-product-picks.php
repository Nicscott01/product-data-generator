<?php
/**
 * The products a queue picks, stored as plain values.
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator\Queue;

defined( 'ABSPATH' ) || exit;

class Product_Picks {

    const META = '_pdg_product_picks';
    /** Text saved by releases before the product fields. Read for display only, never used. */
    const OLD_META = '_pdg_query_args';

    public static function statuses() {
        return [
            'publish' => __( 'Published', 'product-data-generator' ),
            'draft'   => __( 'Draft', 'product-data-generator' ),
            'pending' => __( 'Pending review', 'product-data-generator' ),
            'private' => __( 'Private', 'product-data-generator' ),
            'future'  => __( 'Scheduled', 'product-data-generator' ),
        ];
    }

    public static function stock_statuses() {
        return [
            'instock'     => __( 'In stock', 'product-data-generator' ),
            'outofstock'  => __( 'Out of stock', 'product-data-generator' ),
            'onbackorder' => __( 'On backorder', 'product-data-generator' ),
        ];
    }

    /** Reduce any input to the fixed set of fields and values. */
    public static function sanitize( $input ) {
        $input = is_array( $input ) ? $input : [];
        $text = static function( $key ) use ( $input ) {
            return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? wp_check_invalid_utf8( (string) $input[ $key ] ) : '';
        };
        $ids = static function( $key ) use ( $input ) {
            $values = isset( $input[ $key ] ) && is_array( $input[ $key ] ) ? $input[ $key ] : [];
            return array_values( array_unique( array_filter( array_map( 'absint', array_filter( $values, 'is_numeric' ) ) ) ) );
        };
        $statuses = isset( $input['statuses'] ) && is_array( $input['statuses'] ) ? $input['statuses'] : [];
        $stock = $text( 'stock' );

        return [
            'statuses'   => array_values( array_intersect( array_keys( self::statuses() ), $statuses ) ),
            'categories' => $ids( 'categories' ),
            'ids'        => $ids( 'ids' ),
            'stock'      => isset( self::stock_statuses()[ $stock ] ) ? $stock : '',
            'meta_key'   => trim( $text( 'meta_key' ) ),
            'meta_value' => $text( 'meta_value' ),
            'limit'      => absint( $text( 'limit' ) ),
        ];
    }

    public static function get( $queue_id ) {
        return self::sanitize( get_post_meta( $queue_id, self::META, true ) );
    }

    public static function save( $queue_id, $input ) {
        update_post_meta( $queue_id, self::META, wp_slash( self::sanitize( $input ) ) );
    }

    public static function old_text( $queue_id ) {
        return (string) get_post_meta( $queue_id, self::OLD_META, true );
    }

    /** A limit on its own picks nothing. */
    private static function is_empty( array $picks ) {
        unset( $picks['limit'] );
        return ! array_filter( $picks, static function( $value ) {
            return [] !== $value && '' !== $value;
        } );
    }

    /** A queue from an earlier release stays off until its products are picked again. */
    public static function needs_repick( $queue_id ) {
        return '' !== self::old_text( $queue_id ) && self::is_empty( self::get( $queue_id ) );
    }

    /**
     * Product query for a queue. Anything unclear is refused rather than widened.
     *
     * @return array|\WP_Error
     */
    public static function query_args( $queue_id ) {
        if ( self::needs_repick( $queue_id ) ) {
            return new \WP_Error( 'choose_products_again', __( 'Choose products again: this queue was saved before the product fields. Pick its products and update the queue.', 'product-data-generator' ) );
        }

        $stored = get_post_meta( $queue_id, self::META, true );
        $picks = self::sanitize( $stored );
        foreach ( $picks as $key => $value ) {
            if ( ! empty( $stored[ $key ] ) && ( [] === $value || '' === $value ) ) {
                return new \WP_Error( 'invalid_picks', __( 'A saved product field is not valid. Pick the products again and update the queue.', 'product-data-generator' ) );
            }
        }
        if ( '' === $picks['meta_key'] && '' !== $picks['meta_value'] ) {
            return new \WP_Error( 'incomplete_picks', __( 'Enter the custom field name that goes with the value.', 'product-data-generator' ) );
        }
        if ( self::is_empty( $picks ) ) {
            return new \WP_Error( 'no_picks', __( 'No products picked. Choose at least one product field and update the queue.', 'product-data-generator' ) );
        }

        $args = [
            'post_type'      => 'product',
            'post_status'    => $picks['statuses'] ? $picks['statuses'] : [ 'publish' ],
            'posts_per_page' => $picks['limit'] ? $picks['limit'] : -1,
            'orderby'        => [ 'date' => 'DESC', 'ID' => 'DESC' ],
        ];
        if ( $picks['ids'] ) {
            $args['post__in'] = $picks['ids'];
            $args['orderby'] = 'post__in';
        }
        if ( $picks['categories'] ) {
            $args['tax_query'] = [ [ 'taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => $picks['categories'] ] ];
        }
        $meta = [];
        if ( '' !== $picks['stock'] ) {
            $meta[] = [ 'key' => '_stock_status', 'value' => $picks['stock'] ];
        }
        if ( '' !== $picks['meta_key'] ) {
            $meta[] = [ 'key' => $picks['meta_key'], 'value' => $picks['meta_value'], 'compare' => '=' ];
        }
        if ( $meta ) {
            $args['meta_query'] = $meta;
        }

        return $args;
    }
}
