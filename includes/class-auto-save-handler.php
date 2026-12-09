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

        // Get the product
        $product = wc_get_product( $product_id );
        
        if ( ! $product ) {
            return;
        }

        // Handle different template types
        switch ( $template_id ) {
            case 'product_description':
                self::save_product_description( $product, $content );
                break;

            case 'product_short_description':
                self::save_product_short_description( $product, $content );
                break;

            case 'product_seo':
                self::save_product_seo( $product, $content );
                break;
        }
    }

    /**
     * Save product description
     *
     * @param \WC_Product $product Product object
     * @param string $content Generated content
     */
    private static function save_product_description( $product, $content ) {
        $product->set_description( $content );
        $product->save();
        
        error_log( sprintf( 
            'PDG Auto-Save: Saved description for product #%d (%s)', 
            $product->get_id(), 
            $product->get_name() 
        ) );
    }

    /**
     * Save product short description
     *
     * @param \WC_Product $product Product object
     * @param string $content Generated content
     */
    private static function save_product_short_description( $product, $content ) {
        $product->set_short_description( $content );
        $product->save();
        
        error_log( sprintf( 
            'PDG Auto-Save: Saved short description for product #%d (%s)', 
            $product->get_id(), 
            $product->get_name() 
        ) );
    }

    /**
     * Save product SEO data
     *
     * @param \WC_Product $product Product object
     * @param string $content Generated content (JSON)
     */
    private static function save_product_seo( $product, $content ) {
        // Parse JSON content
        $seo_data = json_decode( $content, true );
        
        if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $seo_data ) ) {
            error_log( 'PDG Auto-Save: Failed to parse SEO JSON for product #' . $product->get_id() );
            return;
        }

        foreach ( SEO_Fields::keys() as $field => $key ) {
            if ( isset( $seo_data[ $field ] ) && is_string( $seo_data[ $field ] ) ) {
                update_post_meta( $product->get_id(), $key, wp_slash( sanitize_text_field( $seo_data[ $field ] ) ) );
            }
        }
    }
}
