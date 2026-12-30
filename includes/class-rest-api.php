<?php
/**
 * REST API Class
 *
 * Handles REST API endpoints for product data generation
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class REST_API {

    /**
     * Initialize REST API
     */
    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    /**
     * Register REST API routes
     */
    public static function register_routes() {
        Draft_REST_API::register_routes();

        // Generate content endpoint
        register_rest_route( 'product-data-generator/v1', '/generate/(?P<id>\d+)', [
            'methods' => 'POST',
            'callback' => [ __CLASS__, 'generate_content' ],
            'permission_callback' => [ __CLASS__, 'check_permission' ],
            'args' => [
                'id' => [
                    'required' => true,
                    'validate_callback' => function( $param ) {
                        return is_numeric( $param );
                    },
                ],
                'template' => [
                    'required' => false,
                    'default' => 'product_description',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'auto_save' => [
                    'required' => false,
                    'default' => false,
                    'sanitize_callback' => 'rest_sanitize_boolean',
                ],
            ],
        ] );
    }

    /**
     * Check user permission, including edit rights to the product.
     *
     * @param \WP_REST_Request $request Request object
     * @return bool|\WP_Error
     */
    public static function check_permission( $request ) {
        if ( ! current_user_can( 'edit_products' ) ) {
            return false;
        }
        if ( ! current_user_can( 'edit_post', (int) $request->get_url_params()['id'] ) ) {
            return new \WP_Error( 'pdg_product_edit_forbidden', __( 'You cannot edit this product.', 'product-data-generator' ), [ 'status' => 403 ] );
        }
        return true;
    }

    /**
     * Generate content
     *
     * @param \WP_REST_Request $request Request object
     * @return \WP_REST_Response|\WP_Error
     */
    public static function generate_content( $request ) {
        $product_id = (int) $request->get_url_params()['id'];
        $template_id = $request->get_param( 'template' );
        $auto_save = $request->get_param( 'auto_save' );

        $config = [
            'auto_save' => $auto_save,
        ];

        $result = generate_product_content( $product_id, $template_id, $config );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return rest_ensure_response( $result );
    }
}
