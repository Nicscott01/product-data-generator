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
     * A built-in save is checked by reading it back. Any other saver confirms with
     * do_action( 'product_data_generator_content_saved', $template_id, $product_id ).
     *
     * @return array|\WP_Error|null What a built-in save did; null when another saver confirmed.
     */
    public static function run_save( $content, $template_id, $product_id, $only_empty, $history ) {
        self::$run = [
            'only_empty'  => $only_empty,
            'history'     => $history,
            'product_id'  => (int) $product_id,
            'template_id' => $template_id,
            'outcome'     => null,
        ];
        $confirmed = false;
        $confirm = self::confirmation_listener( $template_id, $product_id, $confirmed );
        try {
            do_action( 'product_data_generator_content_generated', $content, $template_id, $product_id );
            if ( null === self::$run['outcome'] && ! $confirmed ) {
                return new \WP_Error( 'pdg_save_unconfirmed', __( 'Nothing confirmed that this step saved its result.', 'product-data-generator' ) );
            }
            return self::$run['outcome'];
        } finally {
            remove_action( 'product_data_generator_content_saved', $confirm, 10 );
            self::$run = null;
        }
    }

    /** Sets $confirmed when a saver acknowledges this template and product. */
    public static function confirmation_listener( $template_id, $product_id, &$confirmed ) {
        $listener = static function( $saved_template, $saved_product ) use ( $template_id, $product_id, &$confirmed ) {
            if ( $saved_template === $template_id && (int) $saved_product === (int) $product_id ) {
                $confirmed = true;
            }
        };
        add_action( 'product_data_generator_content_saved', $listener, 10, 2 );
        return $listener;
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
            $overtaken = false;
            $twice = [];
            foreach ( $keys as $field => $key ) {
                $before = Product_Fields::read( $id, $key );
                if ( $only_empty && ! Product_Fields::is_blank( $before['value'] ) ) {
                    $kept[] = Product_Fields::label( $key );
                    continue;
                }
                if ( ! isset( $value[ $field ] ) ) {
                    continue;
                }
                if ( Product_Fields::is_stored_twice( $id, $key ) ) {
                    $twice[] = Product_Fields::label( $key );
                    continue;
                }
                $new = in_array( $key, Product_Fields::COLUMNS, true ) ? $value[ $field ] : (string) sanitize_meta( $key, $value[ $field ], 'post' );
                if ( '' !== $history ) {
                    $prior = Text_History::before_write( $history, $id, $template_id, $key, $before, $new );
                    if ( is_wp_error( $prior ) ) {
                        return $prior;
                    }
                }
                $outcome = Product_Fields::swap( $id, $key, $before, $new );
                if ( 'changed' === $outcome ) {
                    if ( '' !== $history ) {
                        Text_History::mark_kept( $history, $id, $key );
                    }
                    $kept[] = Product_Fields::label( $key );
                    $overtaken = true;
                    continue;
                }
                if ( 'failed' === $outcome ) {
                    if ( '' !== $history ) {
                        Text_History::forget( $history, $id, $prior );
                    }
                    return self::write_failed();
                }
                $stored = Product_Fields::read( $id, $key )['value'];
                if ( '' !== $history && $stored !== $new && ! Text_History::written( $history, $id, $key, $stored ) ) {
                    return new \WP_Error( 'pdg_undo_unrecorded', __( 'The text was saved, but Undo cannot restore it: its history could not be updated.', 'product-data-generator' ) );
                }
                $saved[ $field ] = $key;
            }
            if ( $twice ) {
                /* translators: %s: field names */
                return new \WP_Error( 'pdg_field_stored_twice', sprintf( __( 'Not written because it is stored more than once on this product: %s. Remove the duplicate, then run again.', 'product-data-generator' ), implode( ', ', $twice ) ) );
            }
            if ( $saved ) {
                return $saved;
            }
            // A skip only when every field has text: an answer that left an empty one unfilled failed.
            foreach ( $keys as $key ) {
                if ( $kept && ! $overtaken && ! Product_Fields::has_text( $id, $key ) ) {
                    return self::nothing_to_save();
                }
            }
            return $kept
                ? new \WP_Error( 'pdg_text_kept', __( 'Kept the existing text.', 'product-data-generator' ), [ 'kept' => $kept ] )
                : self::nothing_to_save();
        } );

        if ( ! is_wp_error( $written ) && array_intersect( $written, Product_Fields::COLUMNS ) ) {
            do_action( 'woocommerce_update_product', $id, wc_get_product( $id ) );
        }
        return $written;
    }

    /** Run under the same lock draft approval takes; wait a moment for another save to finish. */
    public static function locked( $product_id, callable $callback ) {
        return self::locked_key( 'product_' . $product_id, $callback );
    }

    public static function locked_key( $key, callable $callback ) {
        for ( $attempt = 0; $attempt < 25; ++$attempt ) {
            $result = Draft_Store::locked( [ $key ], $callback );
            if ( ! is_wp_error( $result ) || 'pdg_draft_busy' !== $result->get_error_code() ) {
                break;
            }
            usleep( 200000 );
        }
        return $result;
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
