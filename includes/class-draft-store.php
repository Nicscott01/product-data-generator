<?php
/** Keeps draft history outside WooCommerce's product metadata and exports. */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class Draft_Store {
    private const OPTION_PREFIX = 'pdg-drafts-';

    public static function get( $product_id ) {
        $rows = get_option( self::OPTION_PREFIX . $product_id, [] );
        return is_array( $rows ) ? $rows : [];
    }

    public static function get_fresh( $product_id ) {
        wp_cache_delete( self::OPTION_PREFIX . $product_id, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        return self::get( $product_id );
    }

    public static function product_ids( $offset, $limit ) {
        global $wpdb;
        $names = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d OFFSET %d",
            self::OPTION_PREFIX . '%', $limit, $offset
        ) );
        return array_map( static function( $name ) {
            return (int) substr( $name, strlen( self::OPTION_PREFIX ) );
        }, $names );
    }

    public static function delete_for_product( $id, $post ) {
        if ( 'product' === $post->post_type ) {
            delete_option( self::OPTION_PREFIX . $id );
        }
    }

    public static function pending( array $rows ) {
        $pending = [];
        foreach ( $rows as $row ) {
            if ( 'pending' === $row['status'] ) {
                $pending[ Draft_Fields::target_key( $row['field'], $row['attachment_id'] ) ] = $row;
            }
        }
        return $pending;
    }

    public static function save( $product_id, array $rows ) {
        if ( update_option( self::OPTION_PREFIX . $product_id, $rows, false ) || $rows === self::get( $product_id ) ) {
            return true;
        }
        return new \WP_Error( 'pdg_draft_storage_error', __( 'Could not save draft records.', 'product-data-generator' ), [ 'status' => 500 ] );
    }

    /**
     * Serialize the short database write phase. A unique option name prevents
     * parallel inserts and a token keeps a timed-out worker from releasing a newer lock.
     */
    public static function locked( array $keys, callable $callback ) {
        global $wpdb;
        $locks = [];
        sort( $keys, SORT_STRING );
        try {
            foreach ( array_unique( $keys ) as $key ) {
                $name = '_pdg_lock_' . $key;
                $token = ( time() + 300 ) . ':' . wp_generate_uuid4();
                $inserted = $wpdb->query( $wpdb->prepare(
                    "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                    $name, $token
                ) );
                if ( 0 === $inserted ) {
                    $previous = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
                    if ( $previous && (int) $previous <= time() ) {
                        $inserted = $wpdb->query( $wpdb->prepare(
                            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s",
                            $token, $name, $previous
                        ) );
                    }
                }
                if ( 1 !== $inserted ) {
                    return new \WP_Error( 'pdg_draft_busy', __( 'Another operation is updating these drafts. Retry shortly.', 'product-data-generator' ), [ 'status' => 409 ] );
                }
                $locks[ $name ] = $token;
            }
            return $callback();
        } finally {
            foreach ( $locks as $name => $token ) {
                $wpdb->query( $wpdb->prepare(
                    "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                    $name, $token
                ) );
            }
        }
    }
}
