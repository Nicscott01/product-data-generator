<?php
/**
 * What a queue run changed, per product, so it can be undone.
 *
 * One option per queue, run and product, outside product data like drafts.
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class Text_History {
    const OPTION_PREFIX = 'pdg-history-';

    public static function init() {
        add_action( 'deleted_post', [ __CLASS__, 'delete_for_post' ], 10, 2 );
    }

    /** Every history option of one run starts with this; the product ID completes it. */
    public static function run_key( $queue_id, $run_token ) {
        return self::OPTION_PREFIX . (int) $queue_id . '-' . $run_token . '-';
    }

    /**
     * Record a field's text before it is written. Call under the product lock.
     *
     * @return bool False when it could not be stored, so the field must not be written.
     */
    public static function before_write( $run_key, $product_id, $template_id, $field ) {
        $record = self::record( $run_key . $product_id );
        $current = Product_Fields::read( $product_id, $field );
        $entry = $record['fields'][ $field ] ?? null;
        // A second write in one run keeps the text from before the run, unless someone edited in between.
        if ( ! $entry || $entry['written'] !== $current['value'] ) {
            $record['fields'][ $field ] = [
                'previous' => $current['value'],
                'existed'  => $current['exists'],
                'written'  => $current['value'],
                'template' => $template_id,
            ];
        }
        if ( ! isset( $record['templates'] ) || ! array_key_exists( $template_id, $record['templates'] ) ) {
            $generations = get_post_meta( $product_id, '_pdg_generations', true );
            $record['templates'][ $template_id ] = is_array( $generations ) ? ( $generations[ $template_id ] ?? null ) : null;
        }
        return self::store( $run_key . $product_id, $record );
    }

    /** Record what is now stored, which is what Undo compares against. */
    public static function after_write( $run_key, $product_id, $field ) {
        $record = self::record( $run_key . $product_id );
        if ( isset( $record['fields'][ $field ] ) ) {
            $record['fields'][ $field ]['written'] = Product_Fields::read( $product_id, $field )['value'];
            self::store( $run_key . $product_id, $record );
        }
    }

    /** Number of products a run changed and that have not been undone. */
    public static function changed_products( $queue_id, $run_token ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
            $wpdb->esc_like( self::run_key( $queue_id, $run_token ) ) . '%'
        ) );
    }

    /**
     * Restore each field whose live text is still what the run wrote.
     *
     * @param int $limit Products to handle now.
     * @return array|\WP_Error Restored field count, fields left alone, and products still to do.
     */
    public static function undo( $queue_id, $run_token, $limit = 50 ) {
        global $wpdb;
        if ( 'pdg_processing' === get_post_status( $queue_id ) ) {
            return new \WP_Error( 'pdg_undo_busy', __( 'Wait for the queue to finish, or pause it, before undoing.', 'product-data-generator' ) );
        }

        $run_key = self::run_key( $queue_id, $run_token );
        $names = $wpdb->get_col( $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name LIMIT %d",
            $wpdb->esc_like( $run_key ) . '%', $limit
        ) );
        $result = [ 'restored' => 0, 'left' => [], 'remaining' => 0 ];
        $busy = 0;

        foreach ( $names as $name ) {
            $product_id = (int) substr( $name, strlen( $run_key ) );
            $done = Auto_Save_Handler::locked( $product_id, static function() use ( $name, $product_id ) {
                return self::undo_product( $name, $product_id );
            } );
            if ( is_wp_error( $done ) ) {
                ++$busy; // The record stays, so Undo can be run again.
                continue;
            }
            $result['restored'] += $done['restored'];
            $result['left'] = array_merge( $result['left'], $done['left'] );
        }
        $result['remaining'] = self::changed_products( $queue_id, $run_token ) - $busy;
        $result['busy'] = $busy;
        return $result;
    }

    private static function undo_product( $name, $product_id ) {
        $record = self::record( $name );
        $result = [ 'restored' => 0, 'left' => [] ];
        $product = get_post( $product_id );
        $allowed = $product && current_user_can( 'edit_post', $product_id );
        $restored_templates = [];
        $kept_templates = [];

        foreach ( $record['fields'] ?? [] as $field => $entry ) {
            $live = Product_Fields::read( $product_id, $field )['value'];
            if ( $live === $entry['previous'] ) {
                continue; // Nothing was changed, or it already reads as before.
            }
            if ( $allowed && $live === $entry['written'] && Product_Fields::restore( $product_id, $field, $entry['previous'], $entry['existed'] ) ) {
                ++$result['restored'];
                $restored_templates[] = $entry['template'];
                continue;
            }
            $kept_templates[] = $entry['template'];
            $result['left'][] = [
                'product_id' => $product_id,
                'name'       => $product ? $product->post_title : '#' . $product_id,
                'field'      => Product_Fields::label( $field ),
            ];
        }

        // An undone template can be generated again.
        $generations = get_post_meta( $product_id, '_pdg_generations', true );
        if ( is_array( $generations ) ) {
            foreach ( array_diff( array_unique( $restored_templates ), $kept_templates ) as $template_id ) {
                if ( isset( $record['templates'][ $template_id ] ) ) {
                    $generations[ $template_id ] = $record['templates'][ $template_id ];
                } else {
                    unset( $generations[ $template_id ] );
                }
            }
            update_post_meta( $product_id, '_pdg_generations', $generations );
        }

        delete_option( $name );
        return $result;
    }

    public static function delete_for_post( $post_id, $post ) {
        global $wpdb;
        if ( 'pdg_queue' === $post->post_type ) {
            $like = $wpdb->esc_like( self::OPTION_PREFIX . (int) $post_id . '-' ) . '%';
        } elseif ( 'product' === $post->post_type ) {
            $like = $wpdb->esc_like( self::OPTION_PREFIX ) . '%' . $wpdb->esc_like( '-' . (int) $post_id );
        } else {
            return;
        }
        foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $like ) ) as $name ) {
            delete_option( $name );
        }
    }

    private static function record( $name ) {
        // A long-running worker must not act on its cached copy.
        wp_cache_delete( $name, 'options' );
        wp_cache_delete( 'notoptions', 'options' );
        $record = get_option( $name, [] );
        return is_array( $record ) ? $record : [];
    }

    private static function store( $name, array $record ) {
        return update_option( $name, $record, false ) || $record === self::record( $name );
    }
}
