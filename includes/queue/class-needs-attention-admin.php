<?php
/**
 * Shows staff the products the queue has set aside.
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator\Queue;

defined( 'ABSPATH' ) || exit;

class Needs_Attention_Admin {

    const QUERY_VAR = 'pdg_needs_attention';
    const RETRY_ACTION = 'pdg_retry';
    const LIST_LIMIT = 50;

    public static function init() {
        add_filter( 'views_edit-product', [ __CLASS__, 'add_view' ] );
        add_action( 'pre_get_posts', [ __CLASS__, 'filter_products' ] );
        add_action( 'restrict_manage_posts', [ __CLASS__, 'keep_view_on_search' ] );
        add_filter( 'display_post_states', [ __CLASS__, 'post_states' ], 10, 2 );
        add_filter( 'post_row_actions', [ __CLASS__, 'row_actions' ], 10, 2 );
        add_action( 'admin_post_' . self::RETRY_ACTION, [ __CLASS__, 'retry' ] );
        add_action( 'add_meta_boxes_pdg_queue', [ __CLASS__, 'add_metabox' ] );
    }

    public static function add_view( $views ) {
        $views[ self::QUERY_VAR ] = sprintf(
            '<a href="%s"%s>%s</a>',
            esc_url( self::list_url() ),
            isset( $_GET[ self::QUERY_VAR ] ) ? ' class="current" aria-current="page"' : '',
            esc_html__( 'Needs attention', 'product-data-generator' )
        );
        return $views;
    }

    public static function filter_products( $query ) {
        if ( is_admin() && $query->is_main_query() && isset( $_GET[ self::QUERY_VAR ] ) && 'product' === $query->get( 'post_type' ) ) {
            $meta_query = (array) $query->get( 'meta_query' );
            $meta_query[] = [ 'key' => Failure_Tracker::FLAG, 'compare' => 'EXISTS' ];
            $query->set( 'meta_query', $meta_query );
            $query->set( 'perm', 'readable' );
        }
    }

    /** The list's search and filter form would otherwise drop the view. */
    public static function keep_view_on_search( $post_type ) {
        if ( 'product' === $post_type && isset( $_GET[ self::QUERY_VAR ] ) ) {
            echo '<input type="hidden" name="' . esc_attr( self::QUERY_VAR ) . '" value="1">';
        }
    }

    public static function post_states( $states, $post ) {
        if ( $post && 'product' === $post->post_type && current_user_can( 'read_post', $post->ID ) ) {
            $reasons = Failure_Tracker::reasons( $post->ID );
            if ( $reasons ) {
                /* translators: %s: why the product was set aside */
                $states[ self::QUERY_VAR ] = esc_html( sprintf( __( 'Needs attention: %s', 'product-data-generator' ), implode( '; ', $reasons ) ) );
            }
        }
        return $states;
    }

    public static function row_actions( $actions, $post ) {
        if ( 'product' === $post->post_type && current_user_can( 'read_post', $post->ID ) && current_user_can( 'edit_post', $post->ID ) && Failure_Tracker::reasons( $post->ID ) ) {
            $actions[ self::RETRY_ACTION ] = self::retry_link( $post->ID );
        }
        return $actions;
    }

    public static function retry() {
        $product_id = isset( $_GET['product_id'] ) ? absint( $_GET['product_id'] ) : 0;
        check_admin_referer( self::RETRY_ACTION . '_' . $product_id );
        if ( 'product' !== get_post_type( $product_id ) || ! current_user_can( 'edit_post', $product_id ) ) {
            wp_die( esc_html__( 'You cannot retry this product.', 'product-data-generator' ), 403 );
        }
        Failure_Tracker::clear( $product_id );
        wp_safe_redirect( wp_get_referer() ?: self::list_url() );
        exit;
    }

    public static function add_metabox() {
        add_meta_box( 'pdg_needs_attention', __( 'Needs attention', 'product-data-generator' ), [ __CLASS__, 'render_metabox' ], 'pdg_queue', 'normal' );
    }

    public static function render_metabox() {
        $products = get_posts( [
            'post_type'      => 'product',
            'post_status'    => [ 'publish', 'draft', 'pending', 'private', 'future' ],
            'perm'           => 'readable',
            'posts_per_page' => self::LIST_LIMIT,
            'meta_key'       => Failure_Tracker::FLAG,
        ] );
        $products = array_filter( $products, function( $post ) {
            return current_user_can( 'read_post', $post->ID );
        } );
        if ( ! $products ) {
            echo '<p class="description">' . esc_html__( 'No products are set aside.', 'product-data-generator' ) . '</p>';
            return;
        }

        echo '<p>' . esc_html__( 'Queues skip these products until you choose Retry or save the product.', 'product-data-generator' ) . '</p>';
        echo '<table class="widefat striped"><tbody>';
        foreach ( $products as $product ) {
            $id = $product->ID;
            $title = esc_html( get_the_title( $product ) );
            $edit_url = get_edit_post_link( $id );
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
                $edit_url ? '<a href="' . esc_url( $edit_url ) . '">' . $title . '</a>' : $title,
                esc_html( implode( '; ', Failure_Tracker::reasons( $id ) ) ),
                current_user_can( 'edit_post', $id ) ? self::retry_link( $id ) : ''
            );
        }
        echo '</tbody></table>';
        printf(
            '<p><a href="%s">%s</a></p>',
            esc_url( self::list_url() ),
            esc_html__( 'View all in Products', 'product-data-generator' )
        );
    }

    private static function retry_link( $product_id ) {
        $url = wp_nonce_url(
            admin_url( 'admin-post.php?action=' . self::RETRY_ACTION . '&product_id=' . $product_id ),
            self::RETRY_ACTION . '_' . $product_id
        );
        return '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Retry', 'product-data-generator' ) . '</a>';
    }

    private static function list_url() {
        return admin_url( 'edit.php?post_type=product&' . self::QUERY_VAR . '=1' );
    }
}
