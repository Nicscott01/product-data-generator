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
     * Set while a queue run saves: only_empty, history (run key), product_id, template_id, outcome.
     *
     * @var array|null
     */
    private static $run = null;

    /**
     * Fire the save hook for one queue result under the run's rules.
     *
     * @return array|\WP_Error|null What a built-in save did; null when no built-in save ran.
     */
    public static function run_save( $content, $template_id, $product_id, $only_empty, $history ) {
        self::$run = [
            'only_empty'  => $only_empty,
            'history'     => $history,
            'product_id'  => (int) $product_id,
            'template_id' => $template_id,
            'outcome'     => null,
        ];
        try {
            do_action( 'product_data_generator_content_generated', $content, $template_id, $product_id );
            return self::$run['outcome'];
        } finally {
            self::$run = null;
        }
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

        // A save that a custom step triggers during a run follows the run's rules too.
        $run = self::$run;
        $kept = [];
        $saved = self::write( $template_id, $product, $content, $run && $run['only_empty'], $run ? $run['history'] : '', $kept );
        if ( $run && $run['product_id'] === (int) $product_id && $run['template_id'] === $template_id ) {
            self::$run['outcome'] = is_wp_error( $saved ) ? $saved : [ 'saved' => $saved, 'kept' => $kept ];
        }
        if ( is_wp_error( $saved ) && 'pdg_text_kept' !== $saved->get_error_code() ) {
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
     * @param bool   $only_empty Leave fields that already have text.
     * @param string $history    Run key to record the change under, for Undo.
     * @param array  $kept       Receives the labels of fields left because they had text.
     * @return array|\WP_Error What was written: SEO field => meta key, or field => post column.
     */
    public static function write( $template_id, $product, $content, $only_empty = false, $history = '', &$kept = [] ) {
        $value = self::clean( $template_id, $content );
        if ( is_wp_error( $value ) ) {
            return $value;
        }

        $keys = Product_Fields::for_template( $template_id );
        if ( 'product_seo' !== $template_id ) {
            $value = [ key( $keys ) => $value ];
        } elseif ( ! $keys ) {
            return new \WP_Error( 'pdg_no_seo_plugin', __( 'SEO fields require Rank Math or Yoast.', 'product-data-generator' ) );
        }

        $id = $product->get_id();
        // Emptiness is read under the lock, so text added during generation wins.
        $written = self::locked( $id, static function() use ( $id, $template_id, $keys, $value, $only_empty, $history, &$kept ) {
            $saved = [];
            $kept = [];
            foreach ( array_intersect_key( $keys, $value ) as $field => $key ) {
                if ( $only_empty && Product_Fields::has_text( $id, $key ) ) {
                    $kept[] = Product_Fields::label( $key );
                    continue;
                }
                if ( '' !== $history && ! Text_History::before_write( $history, $id, $template_id, $key ) ) {
                    return self::write_failed();
                }
                $result = self::store( $id, $key, $value[ $field ] );
                if ( '' !== $history ) {
                    Text_History::after_write( $history, $id, $key );
                }
                if ( is_wp_error( $result ) ) {
                    return $result;
                }
                $saved[ $field ] = $key;
            }
            if ( $saved ) {
                return $saved;
            }
            // A skip only when every field has text: an answer that left an empty one unfilled failed.
            foreach ( $keys as $key ) {
                if ( $kept && ! Product_Fields::has_text( $id, $key ) ) {
                    return self::nothing_to_save();
                }
            }
            return $kept
                ? new \WP_Error( 'pdg_text_kept', __( 'Kept the existing text.', 'product-data-generator' ) )
                : self::nothing_to_save();
        } );

        if ( ! is_wp_error( $written ) && array_intersect( $written, Product_Fields::COLUMNS ) ) {
            do_action( 'woocommerce_update_product', $id, wc_get_product( $id ) );
        }
        return $written;
    }

    /** Run under the same lock draft approval takes; wait a moment for another save to finish. */
    public static function locked( $product_id, callable $callback ) {
        for ( $attempt = 0; $attempt < 25; ++$attempt ) {
            $result = Draft_Store::locked( [ 'product_' . $product_id ], $callback );
            if ( ! is_wp_error( $result ) || 'pdg_draft_busy' !== $result->get_error_code() ) {
                break;
            }
            usleep( 200000 );
        }
        return $result;
    }

    /**
     * Change one column or meta value of a product. Saving through the WooCommerce object would
     * also rewrite the other description from whatever was loaded earlier.
     */
    private static function store( $product_id, $key, $value ) {
        $before = Product_Fields::read( $product_id, $key )['value'];
        if ( in_array( $key, Product_Fields::COLUMNS, true ) ) {
            $result = Product_Fields::update_post( $product_id, [ $key => $value ] );
            if ( is_wp_error( $result ) || ! $result
                || ( $before !== $value && Product_Fields::read( $product_id, $key )['value'] === $before ) ) {
                return self::write_failed();
            }
            return true;
        }
        // False also means "unchanged", so it is a failure only if a change was wanted.
        if ( false === update_post_meta( $product_id, $key, wp_slash( $value ) ) && $before !== $value ) {
            return self::write_failed();
        }
        return true;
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
