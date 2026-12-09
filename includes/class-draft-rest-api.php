<?php
/** Application-password REST routes for product draft review. */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class Draft_REST_API {
    const CAPABILITY = 'pdg_review_drafts';
    const ROLE = 'pdg_draft_reviewer';

    public static function register_role() {
        if ( ! get_role( self::ROLE ) ) {
            add_role( self::ROLE, __( 'Product Draft Reviewer', 'product-data-generator' ), [
                'read' => true,
                self::CAPABILITY => true,
            ] );
        }
    }

    public static function register_routes() {
        self::register( '/drafts', 'GET', 'list_drafts', [
            'product_ids' => [
                'type' => 'array',
                'items' => [ 'type' => 'integer', 'minimum' => 1 ],
                'minItems' => 1,
                'maxItems' => 50,
            ],
            'status' => [
                'type' => 'string',
                'enum' => array_merge( Drafts::STATUSES, [ 'all' ] ),
                'default' => 'pending',
            ],
            'page' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => 1000000,
                'default' => 1,
            ],
        ] );
        $product = '/drafts/(?P<product_id>[1-9]\d*)';
        self::register( $product . '/generate', 'POST', 'generate', [
            'fields' => [
                'type' => 'array',
                'items' => [ 'type' => 'string', 'enum' => array_keys( Draft_Fields::TEMPLATES ) ],
                'minItems' => 1,
                'uniqueItems' => true,
            ],
            'instruction' => [
                'type' => 'string',
                'maxLength' => 2000,
                'default' => '',
            ],
        ] );
        $id = [ 'type' => 'string', 'format' => 'uuid' ];
        self::register( $product . '/edit', 'POST', 'edit', [
            'draft_id' => $id + [ 'required' => true ],
            'text' => [ 'type' => 'string', 'required' => true, 'maxLength' => 50000 ],
        ] );
        $selection = [
            'draft_ids' => [
                'type' => 'array',
                'items' => $id,
                'required' => true,
                'minItems' => 1,
                'uniqueItems' => true,
            ],
        ];
        self::register( $product . '/approve', 'POST', 'approve', $selection );
        self::register( $product . '/reject', 'POST', 'reject', $selection );
    }

    private static function register( $route, $method, $callback, array $args ) {
        register_rest_route( 'product-data-generator/v1', $route, [
            'methods' => $method,
            'callback' => [ __CLASS__, $callback ],
            'permission_callback' => [ __CLASS__, 'check_permission' ],
            'args' => $args,
        ] );
    }

    public static function check_permission() {
        if ( ! is_user_logged_in() || ! rest_get_authenticated_app_password() ) {
            return new \WP_Error( 'pdg_application_password_required', __( 'Authenticate with a WordPress application password.', 'product-data-generator' ), [ 'status' => 401 ] );
        }
        if ( ! current_user_can( self::CAPABILITY ) ) {
            return new \WP_Error( 'pdg_draft_review_forbidden', __( 'This account cannot review product drafts.', 'product-data-generator' ), [ 'status' => 403 ] );
        }
        return true;
    }

    public static function list_drafts( $request ) {
        $ids = $request->get_param( 'product_ids' );
        $next_page = null;
        if ( null === $ids ) {
            $page = $request->get_param( 'page' );
            $ids = Draft_Store::product_ids( ( $page - 1 ) * 50, 51 );
            if ( count( $ids ) > 50 ) {
                array_pop( $ids );
                $next_page = $page + 1;
            }
        }
        return rest_ensure_response( [
            'drafts' => Drafts::find( array_unique( $ids ), $request->get_param( 'status' ) ),
            'next_page' => $next_page,
        ] );
    }

    public static function generate( $request ) {
        $product = Drafts::product( self::product_id( $request ) );
        if ( ! $product ) {
            return Drafts::product_not_found();
        }
        $drafts = Drafts::generate( $product, $request->get_param( 'fields' ) ?? Drafts::default_fields(), $request->get_param( 'instruction' ) );
        return self::respond( $drafts );
    }

    public static function edit( $request ) {
        return self::respond( Drafts::edit( self::product_id( $request ), $request->get_param( 'draft_id' ), $request->get_param( 'text' ) ) );
    }

    public static function approve( $request ) {
        return self::respond( Drafts::review( self::product_id( $request ), $request->get_param( 'draft_ids' ), 'approved' ) );
    }

    public static function reject( $request ) {
        return self::respond( Drafts::review( self::product_id( $request ), $request->get_param( 'draft_ids' ), 'rejected' ) );
    }

    private static function product_id( $request ) {
        return (int) $request->get_url_params()['product_id'];
    }

    private static function respond( $drafts ) {
        return is_wp_error( $drafts ) ? $drafts : rest_ensure_response( [ 'drafts' => $drafts ] );
    }
}
