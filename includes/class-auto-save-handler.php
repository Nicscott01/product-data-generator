<?php
/**
 * Auto-save handler for built-in templates
 *
 * Automatically saves generated content for product_description and product_short_description
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class Auto_Save_Handler {

    /**
     * Initialize the auto-save handler
     */
    public static function init() {
        add_action( 'product_data_generator_content_generated', [ __CLASS__, 'handle_auto_save' ], 10, 3 );
    }

    /**
     * Handle auto-saving for specific templates
     *
     * @param string $content Generated content
     * @param string $template_id Template ID
     * @param int $product_id Product ID
     */
    public static function handle_auto_save( $content, $template_id, $product_id ) {
        if ( Settings::is_draft_mode() ) {
            return;
        }

        $product = wc_get_product( $product_id );

        if ( ! $product || ! self::is_built_in( $template_id ) ) {
            return;
        }

        $saved = self::write( $template_id, $product, $content );
        if ( is_wp_error( $saved ) ) {
            error_log( sprintf( 'PDG Auto-Save: %s (product #%d, %s)', $saved->get_error_message(), $product_id, $template_id ) );
        }
    }

    /** Built-in templates write product text or SEO fields; other templates save themselves. */
    public static function is_built_in( $template_id ) {
        return Draft_Fields::IMAGE_TEMPLATE !== $template_id && in_array( $template_id, Draft_Fields::TEMPLATES, true );
    }

    /**
     * Clean a model answer for a built-in field, using the draft review rules.
     *
     * @return string|array|\WP_Error Text, or SEO values by field name.
     */
    public static function clean( $template_id, $content ) {
        if ( 'product_seo' !== $template_id ) {
            $text = Draft_Fields::sanitize( 'description', (string) $content );
            return '' === $text ? self::nothing_to_save() : $text;
        }

        // Decode first: HTML cleaning would damage the JSON itself.
        $data = json_decode( preg_replace( '/\A```(?:json)?\s*(.*?)\s*```\z/is', '$1', trim( (string) $content ) ), true );
        if ( ! is_array( $data ) ) {
            return new \WP_Error( 'pdg_seo_not_json', __( 'The SEO answer was not in the expected format. Generate it again.', 'product-data-generator' ) );
        }
        $values = [];
        foreach ( Draft_Fields::for_template( 'product_seo' ) as $field ) {
            $value = isset( $data[ $field ] ) && is_string( $data[ $field ] ) ? Draft_Fields::sanitize( $field, $data[ $field ] ) : '';
            if ( '' !== $value ) {
                $values[ $field ] = $value;
            }
        }
        return $values ? $values : self::nothing_to_save();
    }

    /**
     * Clean and save one built-in field. Never blanks a field.
     *
     * @return array|\WP_Error What was written: SEO field => meta key, or field => post column.
     */
    public static function write( $template_id, $product, $content ) {
        $value = self::clean( $template_id, $content );
        if ( is_wp_error( $value ) ) {
            return $value;
        }

        if ( 'product_seo' === $template_id ) {
            $keys = SEO_Fields::keys();
            if ( ! $keys ) {
                return new \WP_Error( 'pdg_no_seo_plugin', __( 'SEO fields require Rank Math or Yoast.', 'product-data-generator' ) );
            }
            $saved = array_intersect_key( $keys, $value );
            foreach ( $saved as $field => $key ) {
                $id = $product->get_id();
                $before = (string) get_post_meta( $id, $key, true );
                $result = update_post_meta( $id, $key, wp_slash( $value[ $field ] ) );
                // False also means "unchanged", so it is a failure only if a change was wanted.
                if ( false === $result && $before !== $value[ $field ] ) {
                    return self::write_failed();
                }
            }
            return $saved ? $saved : self::nothing_to_save();
        }

        $column = 'product_description' === $template_id ? 'post_content' : 'post_excerpt';
        return self::write_column( $product->get_id(), $column, $value );
    }

    /**
     * Change one column of a product. Saving through the WooCommerce object would
     * also rewrite the other description from whatever was loaded earlier.
     */
    private static function write_column( $product_id, $column, $value ) {
        $write = static function() use ( $product_id, $column, $value ) {
            // wp_update_post() fills the other columns from cache, so read them again under the lock.
            clean_post_cache( $product_id );
            $before = (string) get_post_field( $column, $product_id, 'raw' );
            $result = wp_update_post( wp_slash( [ 'ID' => $product_id, $column => $value ] ), true );
            if ( is_wp_error( $result ) || ! $result
                || ( $before !== $value && (string) get_post_field( $column, $product_id, 'raw' ) === $before ) ) {
                return self::write_failed();
            }
            return [ $column => $column ];
        };

        // The same lock draft approval takes; wait a moment for another save to finish.
        for ( $attempt = 0; $attempt < 25; ++$attempt ) {
            $written = Draft_Store::locked( [ 'product_' . $product_id ], $write );
            if ( ! is_wp_error( $written ) || 'pdg_draft_busy' !== $written->get_error_code() ) {
                break;
            }
            usleep( 200000 );
        }
        if ( ! is_wp_error( $written ) ) {
            do_action( 'woocommerce_update_product', $product_id, wc_get_product( $product_id ) );
        }
        return $written;
    }

    private static function write_failed() {
        return new \WP_Error( 'pdg_write_failed', __( 'The product could not be saved. Try again.', 'product-data-generator' ) );
    }

    public static function record_generated( $product_id, $template_id ) {
        $generations = get_post_meta( $product_id, '_pdg_generations', true );
        $generations = is_array( $generations ) ? $generations : [];
        $generations[ $template_id ] = current_time( 'timestamp' );
        update_post_meta( $product_id, '_pdg_generations', $generations );
    }

    private static function nothing_to_save() {
        return new \WP_Error( 'pdg_nothing_to_save', __( 'There is no text to save.', 'product-data-generator' ) );
    }
}
