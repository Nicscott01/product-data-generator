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

    /** Names of the fields holding anything sanitize() would drop or change. */
    private static function invalid_fields( $input ) {
        if ( '' === $input ) {
            return []; // Nothing saved.
        }
        if ( ! is_array( $input ) ) {
            return [ __( 'Products', 'product-data-generator' ) ];
        }
        $labels = [
            'statuses'   => __( 'Status', 'product-data-generator' ),
            'categories' => __( 'Categories', 'product-data-generator' ),
            'ids'        => __( 'Specific products', 'product-data-generator' ),
            'stock'      => __( 'Stock', 'product-data-generator' ),
            'meta_key'   => __( 'Custom field name', 'product-data-generator' ),
            'meta_value' => __( 'Custom field value', 'product-data-generator' ),
            'limit'      => __( 'Limit', 'product-data-generator' ),
        ];
        $positive = static function( $value ) {
            return ( is_int( $value ) || is_string( $value ) ) && (string) absint( $value ) === (string) $value && absint( $value ) > 0;
        };
        $invalid = [];
        foreach ( $input as $key => $value ) {
            if ( 'present' === $key || 'invalid' === $key ) {
                continue;
            }
            if ( ! isset( $labels[ $key ] ) ) {
                $invalid[] = sanitize_key( $key );
                continue;
            }
            if ( 'statuses' === $key ) {
                $valid = is_array( $value ) && array_filter( $value, 'is_string' ) === $value && ! array_diff( $value, array_keys( self::statuses() ) );
            } elseif ( 'categories' === $key || 'ids' === $key ) {
                $valid = is_array( $value ) && array_filter( $value, $positive ) === $value;
            } elseif ( 'stock' === $key ) {
                $valid = '' === $value || ( is_string( $value ) && isset( self::stock_statuses()[ $value ] ) );
            } elseif ( 'limit' === $key ) {
                $valid = '' === $value || 0 === $value || $positive( $value ); // 0 is how "no limit" is stored.
            } else {
                $valid = is_scalar( $value ) && wp_check_invalid_utf8( (string) $value ) === (string) $value;
                // Trimming a name of only spaces away would widen the picks.
                if ( $valid && 'meta_key' === $key && '' !== (string) $value && '' === trim( (string) $value ) ) {
                    $valid = false;
                }
            }
            if ( ! $valid ) {
                $invalid[] = $labels[ $key ];
            }
        }
        return $invalid;
    }

    public static function save( $queue_id, $input ) {
        $picks = self::sanitize( $input );
        // Remember what had to be left out, so the queue stays off until it is saved again.
        $invalid = self::invalid_fields( $input );
        if ( $invalid ) {
            $picks['invalid'] = $invalid;
        }
        update_post_meta( $queue_id, self::META, wp_slash( $picks ) );
    }

    /** Why the saved selection cannot be used, or an empty string. */
    public static function invalid_message( $queue_id ) {
        $stored = get_post_meta( $queue_id, self::META, true );
        $invalid = array_merge( self::invalid_fields( $stored ), isset( $stored['invalid'] ) ? (array) $stored['invalid'] : [] );
        if ( ! $invalid ) {
            return '';
        }
        /* translators: %s: product field names */
        return sprintf( __( 'These product fields had a value that is not valid: %s. Check the fields, then update the queue.', 'product-data-generator' ), implode( ', ', array_unique( $invalid ) ) );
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
        $invalid = self::invalid_message( $queue_id );
        if ( '' !== $invalid ) {
            return new \WP_Error( 'invalid_picks', $invalid );
        }
        if ( self::needs_repick( $queue_id ) ) {
            return new \WP_Error( 'choose_products_again', __( 'Choose products again: this queue was saved before the product fields. Pick its products and update the queue.', 'product-data-generator' ) );
        }

        $picks = self::get( $queue_id );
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
