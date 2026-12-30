<?php
/**
 * Admin UI Class
 *
 * Handles admin interface elements for product data generation
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class Admin_UI {

    /**
     * Initialize the admin UI
     */
    public static function init() {
        // Add metabox to product editor
        add_action( 'add_meta_boxes', [ __CLASS__, 'add_metabox' ] );
        
        // Enqueue admin scripts
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );

        // AJAX handlers for generating and applying content
        add_action( 'wp_ajax_pdg_generate_content', [ __CLASS__, 'ajax_generate_content' ] );
        add_action( 'wp_ajax_pdg_apply_content', [ __CLASS__, 'ajax_apply_content' ] );
    }

    /**
     * Add AI Content Generator metabox
     */
    public static function add_metabox() {
        add_meta_box(
            'pdg_ai_generator',
            __( 'AI Content Generator', 'product-data-generator' ),
            [ __CLASS__, 'render_metabox' ],
            'product',
            'side',
            'default'
        );
    }

    /**
     * Render the AI Content Generator metabox
     *
     * @param \WP_Post $post Post object
     */
    public static function render_metabox( $post ) {
        // Get all registered templates
        $templates = Template_Registry::get_all();
        $draft_mode = Settings::is_draft_mode();
        if ( $draft_mode ) {
            $templates = array_intersect_key( $templates, array_flip( Drafts::available_templates() ) );
        } else {
            unset( $templates[ Draft_Fields::IMAGE_TEMPLATE ] );
        }

        if ( empty( $templates ) ) {
            echo '<p>' . esc_html__( 'No templates available.', 'product-data-generator' ) . '</p>';
            return;
        }

        // Get last generation times
        $generation_meta = get_post_meta( $post->ID, '_pdg_generations', true );
        if ( ! is_array( $generation_meta ) ) {
            $generation_meta = [];
        }

        wp_nonce_field( 'pdg_generate_nonce', 'pdg_generate_nonce' );

        ?>
        <div class="pdg-metabox">
            <p class="description">
                <?php echo esc_html( $draft_mode
                    ? __( 'Generated content is saved as drafts for review.', 'product-data-generator' )
                    : __( 'Generate AI-powered content for this product using the templates below.', 'product-data-generator' ) ); ?>
            </p>

            <?php foreach ( $templates as $template ) : 
                $template_id = $template->get_id();
                $last_generated = isset( $generation_meta[ $template_id ] ) ? $generation_meta[ $template_id ] : null;
                ?>
                <div class="pdg-template-item" data-template-id="<?php echo esc_attr( $template_id ); ?>">
                    <div class="pdg-template-header">
                        <strong><?php echo esc_html( $template->get_name() ); ?></strong>
                        <?php if ( $last_generated ) : ?>
                            <span class="pdg-last-generated" title="<?php echo esc_attr( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_generated ) ); ?>">
                                <?php 
                                // translators: %s: human-readable time difference
                                printf( esc_html__( 'Generated %s ago', 'product-data-generator' ), human_time_diff( $last_generated, current_time( 'timestamp' ) ) ); 
                                ?>
                            </span>
                        <?php endif; ?>
                    </div>

                    <?php if ( $template->get_description() ) : ?>
                        <p class="pdg-template-description"><?php echo esc_html( $template->get_description() ); ?></p>
                    <?php endif; ?>

                    <div class="pdg-template-actions">
                        <button type="button" 
                                class="button pdg-generate-btn" 
                                data-template-id="<?php echo esc_attr( $template_id ); ?>"
                                data-product-id="<?php echo esc_attr( $post->ID ); ?>">
                            <span class="dashicons dashicons-admin-customizer"></span>
                            <?php esc_html_e( 'Generate', 'product-data-generator' ); ?>
                        </button>
                        <span class="pdg-status"></span>
                        <span class="spinner"></span>
                    </div>

                    <div class="pdg-result" style="display: none;">
                        <textarea class="pdg-result-content" rows="8"></textarea>
                        <div class="pdg-result-actions">
                            <button type="button" class="button button-primary pdg-apply-btn">
                                <?php esc_html_e( 'Apply to Product', 'product-data-generator' ); ?>
                            </button>
                            <button type="button" class="button pdg-cancel-btn">
                                <?php esc_html_e( 'Cancel', 'product-data-generator' ); ?>
                            </button>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <style>
            .pdg-metabox {
                margin: -12px -12px 0;
            }
            .pdg-metabox > .description {
                padding: 12px 12px 0;
                margin: 0 0 12px;
            }
            .pdg-template-item {
                border-top: 1px solid #dcdcde;
                padding: 12px;
            }
            .pdg-template-item:first-of-type {
                border-top: none;
            }
            .pdg-template-header {
                display: flex;
                justify-content: space-between;
                align-items: center;
                margin-bottom: 6px;
            }
            .pdg-template-header strong {
                font-size: 13px;
            }
            .pdg-last-generated {
                font-size: 11px;
                color: #646970;
            }
            .pdg-template-description {
                font-size: 12px;
                color: #646970;
                margin: 0 0 8px;
            }
            .pdg-template-actions {
                display: flex;
                align-items: center;
                gap: 8px;
            }
            .pdg-generate-btn {
                display: inline-flex;
                align-items: center;
                gap: 4px;
            }
            .pdg-generate-btn .dashicons {
                font-size: 16px;
                width: 16px;
                height: 16px;
            }
            .pdg-generate-btn:disabled {
                opacity: 0.5;
                cursor: not-allowed;
            }
            .pdg-template-actions .spinner {
                float: none;
                margin: 0;
                display: none;
            }
            .pdg-template-item.is-loading .spinner {
                display: block;
                visibility: visible;
            }
            .pdg-status {
                font-size: 12px;
                color: #646970;
            }
            .pdg-status.success {
                color: #00a32a;
            }
            .pdg-status.error {
                color: #d63638;
            }
            .pdg-result {
                margin-top: 12px;
            }
            .pdg-result-content {
                width: 100%;
                font-family: Consolas, Monaco, monospace;
                font-size: 12px;
                margin-bottom: 8px;
            }
            .pdg-result-actions {
                display: flex;
                gap: 8px;
            }
        </style>
        <?php
    }

    /**
     * AJAX handler for generating content
     */
    public static function ajax_generate_content() {
        check_ajax_referer( 'pdg_generate_nonce', 'nonce' );

        $product_id = isset( $_POST['product_id'] ) ? intval( $_POST['product_id'] ) : 0;
        $template_id = isset( $_POST['template_id'] ) ? sanitize_text_field( $_POST['template_id'] ) : '';

        if ( ! $product_id || ! $template_id ) {
            wp_send_json_error( [ 'message' => __( 'Invalid product or template ID.', 'product-data-generator' ) ] );
        }

        if ( ! current_user_can( 'edit_post', $product_id ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to edit this product.', 'product-data-generator' ) ] );
        }

        // Get the template
        $template = Template_Registry::get( $template_id );
        if ( ! $template ) {
            wp_send_json_error( [ 'message' => __( 'Template not found.', 'product-data-generator' ) ] );
        }

        // Get the product
        $product = wc_get_product( $product_id );
        if ( ! $product ) {
            wp_send_json_error( [ 'message' => __( 'Product not found.', 'product-data-generator' ) ] );
        }

        if ( Settings::is_draft_mode() || Draft_Fields::IMAGE_TEMPLATE === $template_id ) {
            if ( ! Drafts::product( $product_id ) ) {
                wp_send_json_error( [ 'message' => Drafts::product_not_found()->get_error_message() ] );
            }
            $drafts = Drafts::generate_for_template( $product, $template_id, '', [ 'source' => 'admin_ajax', 'max_tokens' => 2000 ] );
            if ( is_wp_error( $drafts ) ) {
                wp_send_json_error( [ 'message' => $drafts->get_error_message() ] );
            }
            wp_send_json_success( [ 'draft_mode' => true, 'drafts' => $drafts ] );
        }

        try {
            $built_in = Auto_Save_Handler::is_built_in( $template_id );
            $template = clone $template;
            $template->set_product( $product );
            if ( 'product_seo' === $template_id ) {
                // Ask for the JSON that Apply saves, not page copy.
                $template->set_context( [ 'pdg_draft_seo_fields' => Draft_Fields::for_template( $template_id ) ] );
            }

            // Get the messages for AI
            $messages = $template->get_messages();

            $result = AI_Client_Adapter::generate_text(
                $messages,
                null,
                2000,
                [
                    'source'      => 'admin_ajax',
                    'template_id' => $template_id,
                    'product_id'  => $product_id,
                ]
            );

            if ( is_wp_error( $result ) ) {
                error_log( sprintf(
                    '[Product Data Generator] Manual generation failed | Product #%d - %s | Template: %s | Error Code: %s | Error Message: %s',
                    $product_id,
                    $product->get_name(),
                    $template_id,
                    $result->get_error_code(),
                    $result->get_error_message()
                ) );
                wp_send_json_error( [ 
                    'message' => $result->get_error_message(),
                ] );
            }

            // Built-in fields change only when someone applies the text.
            if ( $built_in ) {
                $clean = Auto_Save_Handler::clean( $template_id, $result );
                if ( is_wp_error( $clean ) ) {
                    wp_send_json_error( [ 'message' => $clean->get_error_message() ] );
                }
                wp_send_json_success( [
                    'content'     => is_array( $clean ) ? wp_json_encode( $clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : $clean,
                    'template_id' => $template_id,
                    'needs_apply' => true,
                ] );
            }

            // Fire action hook for custom handling; a saver throws to report failure, or confirms the save.
            $confirmed = false;
            Auto_Save_Handler::confirmation_listener( $template_id, $product_id, $confirmed );
            try {
                do_action( 'product_data_generator_content_generated', $result, $template_id, $product_id );
            } catch ( \Throwable $e ) {
                throw new \Exception( $e->getMessage(), 0, $e );
            }
            if ( $confirmed || Auto_Save_Handler::is_built_in( $template_id ) ) {
                Auto_Save_Handler::record_generated( $product_id, $template_id );
            }

            wp_send_json_success( [
                'content' => $result,
                'template_id' => $template_id,
                'generated_at' => human_time_diff( current_time( 'timestamp' ), current_time( 'timestamp' ) ),
            ] );

        } catch ( \Exception $e ) {
            error_log( sprintf(
                '[Product Data Generator] Manual generation exception | Product #%d | Template: %s | Error Message: %s',
                $product_id,
                $template_id,
                $e->getMessage()
            ) );
            wp_send_json_error( [ 
                'message' => $e->getMessage(),
            ] );
        }
    }

    /**
     * AJAX handler that saves one built-in field
     */
    public static function ajax_apply_content() {
        check_ajax_referer( 'pdg_generate_nonce', 'nonce' );

        $product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
        $template_id = isset( $_POST['template_id'] ) ? sanitize_text_field( wp_unslash( $_POST['template_id'] ) ) : '';
        $content = isset( $_POST['content'] ) && is_string( $_POST['content'] ) ? wp_unslash( $_POST['content'] ) : '';

        if ( ! $product_id || ! current_user_can( 'edit_post', $product_id ) ) {
            wp_send_json_error( [ 'message' => __( 'You do not have permission to edit this product.', 'product-data-generator' ) ] );
        }
        if ( Settings::is_draft_mode() ) {
            wp_send_json_error( [ 'message' => __( 'Generated content must be approved through the draft review API.', 'product-data-generator' ) ] );
        }
        $product = Drafts::product( $product_id );
        if ( ! $product || ! Auto_Save_Handler::is_built_in( $template_id ) ) {
            wp_send_json_error( [ 'message' => __( 'This content cannot be applied.', 'product-data-generator' ) ] );
        }

        $saved = Auto_Save_Handler::write( $template_id, $product, $content );
        if ( is_wp_error( $saved ) ) {
            wp_send_json_error( [ 'message' => $saved->get_error_message() ] );
        }
        Auto_Save_Handler::record_generated( $product_id, $template_id );

        // Send back what is now stored, so the editor matches and Update keeps it.
        clean_post_cache( $product_id );
        $response = [ 'template_id' => $template_id ];
        if ( 'product_seo' === $template_id ) {
            // Only what was saved, so unsaved text in the other SEO fields survives.
            $response['seo'] = array_intersect_key( SEO_Fields::read( $product_id ), $saved );
            $response['meta_keys'] = $saved;
        } else {
            $response['content'] = get_post_field( 'product_description' === $template_id ? 'post_content' : 'post_excerpt', $product_id, 'raw' );
        }
        wp_send_json_success( $response );
    }

    /**
     * Enqueue admin scripts
     *
     * @param string $hook Current admin page hook
     */
    public static function enqueue_scripts( $hook ) {
        // Only on product edit screen
        if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ] ) ) {
            return;
        }

        $screen = get_current_screen();
        if ( ! $screen || $screen->post_type !== 'product' ) {
            return;
        }

        // Enqueue script for metabox functionality
        wp_enqueue_script(
            'pdg-admin',
            PRODUCT_DATA_GENERATOR_PLUGIN_URL . 'assets/js/admin.js',
            [ 'jquery' ],
            PRODUCT_DATA_GENERATOR_VERSION,
            true
        );

        // Localize script with data
        wp_localize_script( 'pdg-admin', 'pdgAdmin', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'pdg_generate_nonce' ),
            'autoApplyTemplates' => apply_filters( 'product_data_generator_auto_apply_templates', [ 'book_genre' ] ),
            'i18n' => [
                'generating' => __( 'Generating...', 'product-data-generator' ),
                'success' => __( 'Content generated successfully!', 'product-data-generator' ),
                'draftSaved' => __( 'Drafts saved for review.', 'product-data-generator' ),
                'noDrafts' => __( 'No drafts generated.', 'product-data-generator' ),
                'error' => __( 'Error generating content', 'product-data-generator' ),
                'applied' => __( 'Saved to the product.', 'product-data-generator' ),
                'applyError' => __( 'Could not save to the product.', 'product-data-generator' ),
                'confirmApply' => __( 'This will replace existing content. Continue?', 'product-data-generator' ),
            ],
        ] );
    }
}
