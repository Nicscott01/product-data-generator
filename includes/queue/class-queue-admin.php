<?php
/**
 * Queue Admin Interface
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator\Queue;

use ProductDataGenerator\Template_Registry;
use ProductDataGenerator\Draft_Fields;
use ProductDataGenerator\Drafts;
use ProductDataGenerator\Settings;
use ProductDataGenerator\Text_History;

defined( 'ABSPATH' ) || exit;

class Queue_Admin {
    const RUNS_PER_PAGE = 10;


    /**
     * Initialize the queue admin
     */
    public static function init() {
        add_action( 'add_meta_boxes_pdg_queue', [ __CLASS__, 'add_metaboxes' ] );
        add_action( 'save_post_pdg_queue', [ __CLASS__, 'save_queue_meta' ], 10, 2 );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_scripts' ] );
        add_action( 'wp_ajax_pdg_search_products', [ __CLASS__, 'ajax_search_products' ] );
        add_action( 'wp_ajax_pdg_preview_queue', [ __CLASS__, 'ajax_preview_queue' ] );
        add_action( 'wp_ajax_pdg_start_queue', [ __CLASS__, 'ajax_start_queue' ] );
        add_action( 'wp_ajax_pdg_pause_queue', [ __CLASS__, 'ajax_pause_queue' ] );
        add_action( 'wp_ajax_pdg_check_queue_lock', [ __CLASS__, 'ajax_check_queue_lock' ] );
        add_action( 'wp_ajax_pdg_undo_run', [ __CLASS__, 'ajax_undo_run' ] );
        
        // Custom columns in list table
        add_filter( 'manage_pdg_queue_posts_columns', [ __CLASS__, 'custom_columns' ] );
        add_action( 'manage_pdg_queue_posts_custom_column', [ __CLASS__, 'render_custom_column' ], 10, 2 );
    }

    /**
     * Add metaboxes to queue editor
     */
    public static function add_metaboxes() {
        add_meta_box(
            'pdg_queue_query',
            __( 'Products', 'product-data-generator' ),
            [ __CLASS__, 'render_query_metabox' ],
            'pdg_queue',
            'normal',
            'high'
        );

        add_meta_box(
            'pdg_queue_tasks',
            __( 'Tasks to Run', 'product-data-generator' ),
            [ __CLASS__, 'render_tasks_metabox' ],
            'pdg_queue',
            'normal',
            'high'
        );

        add_meta_box(
            'pdg_queue_templates',
            __( 'Generation Settings', 'product-data-generator' ),
            [ __CLASS__, 'render_templates_metabox' ],
            'pdg_queue',
            'normal',
            'high'
        );

        add_meta_box(
            'pdg_queue_options',
            __( 'Queue Options', 'product-data-generator' ),
            [ __CLASS__, 'render_options_metabox' ],
            'pdg_queue',
            'side',
            'default'
        );

        add_meta_box(
            'pdg_queue_cron',
            __( 'Cron Queue', 'product-data-generator' ),
            [ __CLASS__, 'render_cron_metabox' ],
            'pdg_queue',
            'side',
            'default'
        );

        add_meta_box(
            'pdg_queue_post_actions',
            __( 'Post-Queue Actions', 'product-data-generator' ),
            [ __CLASS__, 'render_post_actions_metabox' ],
            'pdg_queue',
            'side',
            'default'
        );

        add_meta_box(
            'pdg_queue_preview',
            __( 'Preview & Start', 'product-data-generator' ),
            [ __CLASS__, 'render_preview_metabox' ],
            'pdg_queue',
            'side',
            'default'
        );

        add_meta_box(
            'pdg_queue_progress',
            __( 'Progress', 'product-data-generator' ),
            [ __CLASS__, 'render_progress_metabox' ],
            'pdg_queue',
            'normal',
            'default'
        );
    }

    /**
     * Render product picking fields
     */
    public static function render_query_metabox( $post ) {
        $picks = Product_Picks::get( $post->ID );
        $old_text = Product_Picks::old_text( $post->ID );
        $needs_repick = Product_Picks::needs_repick( $post->ID );
        $categories = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
        $categories = is_wp_error( $categories ) ? [] : $categories;
        $known = wp_list_pluck( $categories, 'term_id' );

        wp_nonce_field( 'pdg_queue_meta', 'pdg_queue_nonce' );
        ?>
        <div class="pdg-picks">
            <?php if ( $needs_repick ) : ?>
                <div class="notice notice-warning inline">
                    <p><strong><?php esc_html_e( 'Choose products again.', 'product-data-generator' ); ?></strong>
                    <?php esc_html_e( 'This queue was saved before the product fields. It will not preview, start or run on a schedule until you pick its products and update it.', 'product-data-generator' ); ?></p>
                </div>
            <?php endif; ?>

            <?php $invalid = Product_Picks::invalid_message( $post->ID ); ?>
            <?php if ( '' !== $invalid ) : ?>
                <div class="notice notice-error inline"><p><?php echo esc_html( $invalid ); ?></p></div>
            <?php endif; ?>

            <?php if ( '' !== $old_text ) : ?>
                <details class="pdg-old-picks" <?php echo $needs_repick ? 'open' : ''; ?>>
                    <summary><?php esc_html_e( 'Previous product selection text (kept for reference, no longer used)', 'product-data-generator' ); ?></summary>
                    <textarea class="large-text code" rows="6" readonly aria-label="<?php esc_attr_e( 'Previous product selection text', 'product-data-generator' ); ?>"><?php echo esc_textarea( $old_text ); ?></textarea>
                </details>
            <?php endif; ?>

            <p><?php esc_html_e( 'Products must match every field you fill in. If you fill in none, no products are picked. Save the queue before previewing.', 'product-data-generator' ); ?></p>
            <input type="hidden" name="pdg_picks[present]" value="1">

            <style>
                /* Long category and product names must not widen a phone screen. */
                @media screen and (max-width: 782px) {
                    .pdg-picks .form-table { table-layout: fixed; width: 100%; }
                    .pdg-picks .select2-container { max-width: 100%; }
                    .pdg-picks .select2-selection__choice { max-width: 100%; white-space: normal; }
                }
            </style>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e( 'Status', 'product-data-generator' ); ?></th>
                    <td>
                        <fieldset>
                            <legend class="screen-reader-text"><?php esc_html_e( 'Product status', 'product-data-generator' ); ?></legend>
                            <?php foreach ( Product_Picks::statuses() as $status => $label ) : ?>
                                <label><input type="checkbox" name="pdg_picks[statuses][]" value="<?php echo esc_attr( $status ); ?>" <?php checked( in_array( $status, $picks['statuses'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>&ensp;
                            <?php endforeach; ?>
                        </fieldset>
                        <p class="description"><?php esc_html_e( 'With none ticked, only published products are picked.', 'product-data-generator' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="pdg-pick-categories"><?php esc_html_e( 'Categories', 'product-data-generator' ); ?></label></th>
                    <td>
                        <select id="pdg-pick-categories" name="pdg_picks[categories][]" class="wc-enhanced-select" multiple style="width: 100%;" data-placeholder="<?php esc_attr_e( 'Any category', 'product-data-generator' ); ?>">
                            <?php foreach ( $categories as $category ) : ?>
                                <option value="<?php echo esc_attr( $category->term_id ); ?>" <?php selected( in_array( $category->term_id, $picks['categories'], true ) ); ?>><?php echo esc_html( $category->name ); ?></option>
                            <?php endforeach; ?>
                            <?php foreach ( array_diff( $picks['categories'], $known ) as $missing ) : ?>
                                <option value="<?php echo esc_attr( $missing ); ?>" selected><?php /* translators: %d: term ID */ printf( esc_html__( 'Deleted category #%d', 'product-data-generator' ), (int) $missing ); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php esc_html_e( 'A product in any of these, or their subcategories.', 'product-data-generator' ); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="pdg-pick-ids"><?php esc_html_e( 'Specific products', 'product-data-generator' ); ?></label></th>
                    <td>
                        <select id="pdg-pick-ids" name="pdg_picks[ids][]" class="wc-product-search" multiple style="width: 100%;" data-action="pdg_search_products" data-sortable="true" data-placeholder="<?php esc_attr_e( 'Search by name, SKU or ID', 'product-data-generator' ); ?>">
                            <?php foreach ( $picks['ids'] as $id ) : ?>
                                <?php $product = wc_get_product( $id ); ?>
                                <option value="<?php echo esc_attr( $id ); ?>" selected><?php echo esc_html( $product ? wp_strip_all_tags( $product->get_formatted_name() ) : '#' . $id ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="pdg-pick-stock"><?php esc_html_e( 'Stock', 'product-data-generator' ); ?></label></th>
                    <td>
                        <select id="pdg-pick-stock" name="pdg_picks[stock]">
                            <option value=""><?php esc_html_e( 'Any stock status', 'product-data-generator' ); ?></option>
                            <?php foreach ( Product_Picks::stock_statuses() as $stock => $label ) : ?>
                                <option value="<?php echo esc_attr( $stock ); ?>" <?php selected( $picks['stock'], $stock ); ?>><?php echo esc_html( $label ); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e( 'Custom field equals', 'product-data-generator' ); ?></th>
                    <td>
                        <input type="text" name="pdg_picks[meta_key]" value="<?php echo esc_attr( $picks['meta_key'] ); ?>" placeholder="<?php esc_attr_e( 'Field name', 'product-data-generator' ); ?>" aria-label="<?php esc_attr_e( 'Custom field name', 'product-data-generator' ); ?>">
                        =
                        <input type="text" name="pdg_picks[meta_value]" value="<?php echo esc_attr( $picks['meta_value'] ); ?>" placeholder="<?php esc_attr_e( 'Value', 'product-data-generator' ); ?>" aria-label="<?php esc_attr_e( 'Custom field value', 'product-data-generator' ); ?>">
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="pdg-pick-limit"><?php esc_html_e( 'Limit', 'product-data-generator' ); ?></label></th>
                    <td>
                        <input type="number" id="pdg-pick-limit" name="pdg_picks[limit]" value="<?php echo esc_attr( $picks['limit'] ? $picks['limit'] : '' ); ?>" min="1" step="1" class="small-text">
                        <p class="description"><?php esc_html_e( 'At most this many products with work due per run. Blank means all.', 'product-data-generator' ); ?></p>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }

    /**
     * Render tasks selection metabox
     */
    public static function render_tasks_metabox( $post ) {
        $task_options = get_post_meta( $post->ID, '_pdg_task_options', true );
        
        // Default all tasks enabled
        if ( ! is_array( $task_options ) ) {
            $task_options = [
                'fetch_data'       => true,
                'replace_image'    => false,
                'generate_content' => true,
            ];
        }
        ?>
        <div class="pdg-task-options">
            <p class="description" style="margin-bottom: 16px;">
                <?php esc_html_e( 'Select which tasks to run for each product. Tasks are executed in the order shown.', 'product-data-generator' ); ?>
            </p>

            <div class="pdg-task-list">
                <p class="pdg-task-item">
                    <label>
                        <input 
                            type="checkbox" 
                            name="pdg_task_fetch_data" 
                            value="1"
                            <?php checked( ! empty( $task_options['fetch_data'] ) ); ?>>
                        <strong><?php esc_html_e( 'Fetch Product Data', 'product-data-generator' ); ?></strong>
                    </label>
                    <br>
                    <span class="description" style="margin-left: 24px;">
                        <?php esc_html_e( 'Run product-specific data fetchers (e.g., book data from ISBNdb, manufacturer data from CSV). Plugins can hook into this task.', 'product-data-generator' ); ?>
                    </span>
                </p>

                <p class="pdg-task-item">
                    <label>
                        <input 
                            type="checkbox" 
                            name="pdg_task_replace_image" 
                            value="1"
                            <?php checked( ! empty( $task_options['replace_image'] ) ); ?>>
                        <strong><?php esc_html_e( 'Replace Featured Image', 'product-data-generator' ); ?></strong>
                    </label>
                    <br>
                    <span class="description" style="margin-left: 24px;">
                        <?php esc_html_e( 'Update product featured images with higher resolution versions. Old images are deleted from media library.', 'product-data-generator' ); ?>
                    </span>
                </p>

                <p class="pdg-task-item">
                    <label>
                        <input 
                            type="checkbox" 
                            name="pdg_task_generate_content" 
                            value="1"
                            <?php checked( ! empty( $task_options['generate_content'] ) ); ?>>
                        <strong><?php esc_html_e( 'Generate AI Content', 'product-data-generator' ); ?></strong>
                    </label>
                    <br>
                    <span class="description" style="margin-left: 24px;">
                        <?php esc_html_e( 'Generate content using selected templates below. Uses AI credits.', 'product-data-generator' ); ?>
                    </span>
                </p>
            </div>

            <div class="pdg-task-note" style="margin-top: 16px; padding: 12px; background: #f0f6fc; border-left: 4px solid #2271b1; border-radius: 4px;">
                <p style="margin: 0;">
                    <strong><?php esc_html_e( 'Tip:', 'product-data-generator' ); ?></strong>
                    <?php esc_html_e( 'For data maintenance (updating images, extracting metadata), uncheck "Generate AI Content" to avoid using AI credits.', 'product-data-generator' ); ?>
                </p>
            </div>
        </div>

        <style>
            .pdg-task-options {
                margin: -6px -12px -12px;
                padding: 12px;
            }
            .pdg-task-list {
                margin-bottom: 12px;
            }
            .pdg-task-item {
                margin: 0 0 16px;
                padding-bottom: 16px;
                border-bottom: 1px solid #dcdcde;
            }
            .pdg-task-item:last-child {
                border-bottom: none;
                margin-bottom: 0;
                padding-bottom: 0;
            }
            .pdg-task-item label {
                cursor: pointer;
            }
            .pdg-task-item input[type="checkbox"] {
                margin-right: 6px;
            }
        </style>
        <?php
    }

    /**
     * Render templates metabox
     */
    public static function render_templates_metabox( $post ) {
        $templates = Template_Registry::get_all();
        $draft_mode = Settings::is_draft_mode();
        if ( $draft_mode ) {
            $templates = array_intersect_key( $templates, array_flip( Drafts::available_templates() ) );
        } else {
            unset( $templates[ Draft_Fields::IMAGE_TEMPLATE ] );
        }
        $template_config = get_post_meta( $post->ID, '_pdg_template_config', true );
        
        if ( ! is_array( $template_config ) ) {
            $template_config = [];
        }

        ?>
        <div class="pdg-templates-config">
            <p class="description">
                <?php echo esc_html( $draft_mode
                    ? __( 'This run prepares missing or stale drafts. It skips product pre-tasks and post-run changes.', 'product-data-generator' )
                    : __( 'Select which templates to generate, and whether each should be skipped when it already has generated content.', 'product-data-generator' ) ); ?>
            </p>

            <table class="pdg-templates-table">
                <thead>
                    <tr>
                        <th class="check-column"></th>
                        <th><?php esc_html_e( 'Template', 'product-data-generator' ); ?></th>
                        <?php if ( ! $draft_mode ) : ?>
                            <th><?php esc_html_e( 'Skip if Generated', 'product-data-generator' ); ?></th>
                        <?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ( $templates as $template ) : 
                        $template_id = $template->get_id();
                        $config = isset( $template_config[ $template_id ] ) ? $template_config[ $template_id ] : [];
                        $enabled = isset( $config['enabled'] ) ? $config['enabled'] : false;
                        $skip_if_generated = isset( $config['skip_if_generated'] ) ? $config['skip_if_generated'] : true;
                        ?>
                        <tr class="pdg-template-row <?php echo $enabled ? 'is-enabled' : ''; ?>">
                            <td class="check-column">
                                <input 
                                    type="checkbox" 
                                    name="pdg_templates[<?php echo esc_attr( $template_id ); ?>][enabled]"
                                    value="1"
                                    <?php checked( $enabled ); ?>
                                    class="pdg-template-checkbox"
                                    id="pdg-template-<?php echo esc_attr( $template_id ); ?>">
                            </td>
                            <td class="pdg-template-name">
                                <label for="pdg-template-<?php echo esc_attr( $template_id ); ?>">
                                    <strong><?php echo esc_html( $template->get_name() ); ?></strong>
                                    <?php if ( $template->get_description() ) : ?>
                                        <br><span class="description"><?php echo esc_html( $template->get_description() ); ?></span>
                                    <?php endif; ?>
                                </label>
                            </td>
                            <td class="pdg-template-skip" <?php if ( $draft_mode ) { echo 'hidden'; } ?>>
                                <label>
                                    <input 
                                        type="checkbox" 
                                        name="pdg_templates[<?php echo esc_attr( $template_id ); ?>][skip_if_generated]"
                                        value="1"
                                        <?php checked( $skip_if_generated ); ?>
                                        <?php disabled( ! $enabled ); ?>>
                                    <?php esc_html_e( 'Skip', 'product-data-generator' ); ?>
                                </label>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <?php if ( ! $draft_mode ) : ?>
                <p class="pdg-replace-option">
                    <label><input type="checkbox" name="pdg_replace_text" value="1" <?php checked( (bool) get_post_meta( $post->ID, '_pdg_replace_text', true ) ); ?>>
                    <strong><?php esc_html_e( 'Replace existing text', 'product-data-generator' ); ?></strong></label><br>
                    <span class="description"><?php esc_html_e( 'Warning: with this ticked, a run overwrites descriptions, short descriptions and SEO fields, including text written by hand. Left unticked, only empty fields are filled.', 'product-data-generator' ); ?></span>
                </p>
            <?php endif; ?>
        </div>

        <style>
            .pdg-templates-config {
                margin: -6px -12px -12px;
                padding: 12px;
            }
            .pdg-templates-config .description {
                margin: 0 0 12px;
            }
            .pdg-templates-table {
                width: 100%;
                border-collapse: collapse;
                background: #fff;
                border: 1px solid #c3c4c7;
            }
            .pdg-templates-table thead th {
                background: #f6f7f7;
                padding: 8px 12px;
                text-align: left;
                font-weight: 600;
                font-size: 12px;
                border-bottom: 1px solid #c3c4c7;
            }
            .pdg-templates-table thead .check-column {
                width: 40px;
            }
            .pdg-templates-table tbody td {
                padding: 12px;
                border-bottom: 1px solid #dcdcde;
            }
            .pdg-template-row:last-child td {
                border-bottom: none;
            }
            .pdg-template-row:not(.is-enabled) {
                opacity: 0.5;
            }
            .pdg-template-name label {
                cursor: pointer;
            }
            .pdg-template-name .description {
                font-size: 12px;
                color: #646970;
                font-weight: normal;
            }
            .pdg-template-skip label {
                font-size: 12px;
            }
        </style>

        <script>
            jQuery(document).ready(function($) {
                // Enable/disable dependent fields when template checkbox changes
                $('.pdg-template-checkbox').on('change', function() {
                    var $row = $(this).closest('tr');
                    var isEnabled = $(this).is(':checked');
                    
                    $row.toggleClass('is-enabled', isEnabled);
                    $row.find('input[type="checkbox"]:not(.pdg-template-checkbox)').prop('disabled', !isEnabled);
                });
            });
        </script>
        <?php
    }

    /**
     * Render options metabox
     */
    public static function render_options_metabox( $post ) {
        $batch_size = get_post_meta( $post->ID, '_pdg_batch_size', true );
        $delay = get_post_meta( $post->ID, '_pdg_delay', true );

        if ( empty( $batch_size ) ) {
            $batch_size = 5;
        }
        if ( empty( $delay ) ) {
            $delay = 2;
        }
        ?>
        <div class="pdg-queue-options">
            <p class="pdg-option-row">
                <label for="pdg-batch-size">
                    <strong><?php esc_html_e( 'Batch Size', 'product-data-generator' ); ?></strong><br>
                    <input 
                        type="number" 
                        id="pdg-batch-size"
                        name="pdg_batch_size" 
                        value="<?php echo esc_attr( $batch_size ); ?>"
                        min="1"
                        max="50"
                        class="small-text">
                    <span class="description"><?php esc_html_e( 'Products per batch', 'product-data-generator' ); ?></span>
                </label>
            </p>

            <p class="pdg-option-row">
                <label for="pdg-delay">
                    <strong><?php esc_html_e( 'Delay Between Batches', 'product-data-generator' ); ?></strong><br>
                    <input 
                        type="number" 
                        id="pdg-delay"
                        name="pdg_delay" 
                        value="<?php echo esc_attr( $delay ); ?>"
                        min="0"
                        max="60"
                        step="1"
                        class="small-text">
                    <span class="description"><?php esc_html_e( 'seconds', 'product-data-generator' ); ?></span>
                </label>
            </p>
        </div>

        <style>
            .pdg-queue-options {
                margin: -6px -12px -12px;
                padding: 12px;
            }
            .pdg-option-row {
                margin: 0 0 12px;
                padding: 0;
            }
            .pdg-option-row:last-child {
                margin-bottom: 0;
            }
            .pdg-option-row label {
                display: block;
            }
            .pdg-option-row .description {
                display: block;
                margin-top: 4px;
                font-size: 12px;
                color: #646970;
            }
        </style>
        <?php
    }

    /**
     * Render cron configuration metabox.
     */
    public static function render_cron_metabox( $post ) {
        $settings = Queue_Cron::get_settings( $post->ID );
        $next_run = Queue_Cron::get_next_run( $post->ID );
        $last_run = get_post_meta( $post->ID, '_pdg_cron_last_run', true );
        $last_result = get_post_meta( $post->ID, '_pdg_cron_last_result', true );
        ?>
        <div class="pdg-cron-settings">
            <p class="pdg-option-row">
                <label for="pdg-cron-enabled">
                    <input
                        type="checkbox"
                        id="pdg-cron-enabled"
                        name="pdg_cron_enabled"
                        value="1"
                        <?php checked( ! empty( $settings['enabled'] ) ); ?>>
                    <?php esc_html_e( 'Enable recurring cron runs', 'product-data-generator' ); ?>
                </label>
            </p>

            <p class="pdg-option-row">
                <label for="pdg-cron-interval">
                    <strong><?php esc_html_e( 'Run Every', 'product-data-generator' ); ?></strong><br>
                    <input
                        type="number"
                        id="pdg-cron-interval"
                        name="pdg_cron_interval_minutes"
                        value="<?php echo esc_attr( $settings['interval_minutes'] ); ?>"
                        min="1"
                        step="1"
                        class="small-text">
                    <span class="description"><?php esc_html_e( 'minutes', 'product-data-generator' ); ?></span>
                </label>
            </p>

            <div class="pdg-cron-note">
                <p>
                    <strong><?php esc_html_e( 'How it works:', 'product-data-generator' ); ?></strong>
                    <?php esc_html_e( 'The queue definition stays reusable. Each scheduled run uses this queue’s current rules and skips products that no longer need work.', 'product-data-generator' ); ?>
                </p>
            </div>

            <?php if ( $next_run ) : ?>
                <p class="description">
                    <strong><?php esc_html_e( 'Next run:', 'product-data-generator' ); ?></strong>
                    <?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_run ) ); ?>
                </p>
            <?php endif; ?>

            <?php if ( $last_run ) : ?>
                <p class="description">
                    <strong><?php esc_html_e( 'Last attempt:', 'product-data-generator' ); ?></strong>
                    <?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last_run ) ); ?>
                </p>
            <?php endif; ?>

            <?php if ( $last_result ) : ?>
                <p class="description">
                    <strong><?php esc_html_e( 'Last result:', 'product-data-generator' ); ?></strong>
                    <?php echo esc_html( $last_result ); ?>
                </p>
            <?php endif; ?>
        </div>

        <style>
            .pdg-cron-settings {
                margin: -6px -12px -12px;
                padding: 12px;
            }
            .pdg-cron-note {
                margin: 12px 0;
                padding: 12px;
                background: #f6f7f7;
                border-left: 4px solid #2271b1;
                border-radius: 4px;
            }
            .pdg-cron-note p {
                margin: 0;
            }
        </style>
        <?php
    }

    /**
     * Render post-queue actions metabox.
     */
    public static function render_post_actions_metabox( $post ) {
        $post_actions = get_post_meta( $post->ID, '_pdg_post_actions', true );

        if ( ! is_array( $post_actions ) ) {
            $post_actions = [];
        }

        $change_status = isset( $post_actions['change_post_status'] ) && is_array( $post_actions['change_post_status'] )
            ? $post_actions['change_post_status']
            : [];
        $is_enabled = ! empty( $change_status['enabled'] );
        $target_status = ! empty( $change_status['status'] ) ? $change_status['status'] : 'publish';
        ?>
        <div class="pdg-post-actions">
            <p class="description">
                <?php esc_html_e( 'These actions only run after every enabled, non-skipped step succeeds for a product.', 'product-data-generator' ); ?>
            </p>

            <p class="pdg-option-row">
                <label for="pdg-post-action-status-enabled">
                    <input
                        type="checkbox"
                        id="pdg-post-action-status-enabled"
                        name="pdg_post_action_change_status_enabled"
                        value="1"
                        <?php checked( $is_enabled ); ?>>
                    <?php esc_html_e( 'Change product post status', 'product-data-generator' ); ?>
                </label>
            </p>

            <p class="pdg-option-row">
                <label for="pdg-post-action-status">
                    <strong><?php esc_html_e( 'Target Status', 'product-data-generator' ); ?></strong><br>
                    <select
                        id="pdg-post-action-status"
                        name="pdg_post_action_change_status"
                        <?php disabled( ! $is_enabled ); ?>>
                        <option value="publish" <?php selected( $target_status, 'publish' ); ?>><?php esc_html_e( 'Publish', 'product-data-generator' ); ?></option>
                        <option value="draft" <?php selected( $target_status, 'draft' ); ?>><?php esc_html_e( 'Draft', 'product-data-generator' ); ?></option>
                        <option value="pending" <?php selected( $target_status, 'pending' ); ?>><?php esc_html_e( 'Pending Review', 'product-data-generator' ); ?></option>
                        <option value="private" <?php selected( $target_status, 'private' ); ?>><?php esc_html_e( 'Private', 'product-data-generator' ); ?></option>
                    </select>
                </label>
            </p>
        </div>

        <script>
            jQuery(document).ready(function($) {
                $('#pdg-post-action-status-enabled').on('change', function() {
                    $('#pdg-post-action-status').prop('disabled', !$(this).is(':checked'));
                });
            });
        </script>
        <?php
    }

    /**
     * Render preview metabox
     */
    public static function render_preview_metabox( $post ) {
        $status = $post->post_status;
        $is_processing = $status === 'pdg_processing';
        $is_completed = $status === 'pdg_completed';
        $can_start = ! in_array( $status, [ 'pdg_processing' ], true );

        ?>
        <div class="pdg-queue-preview">
            <div id="pdg-preview-loading" style="display: none;">
                <p><span class="spinner is-active" style="float: none; margin: 0;"></span> <?php esc_html_e( 'Loading preview...', 'product-data-generator' ); ?></p>
            </div>

            <div id="pdg-start-message" class="notice notice-warning inline" role="alert" style="display: none;"><p></p></div>

            <div id="pdg-confirm" role="group" aria-labelledby="pdg-confirm-title" tabindex="-1" style="display: none;">
                <p><strong id="pdg-confirm-title"><?php esc_html_e( 'Start this run?', 'product-data-generator' ); ?></strong></p>
                <ul></ul>
                <p>
                    <button type="button" class="button button-primary" id="pdg-confirm-start"><?php esc_html_e( 'Start now', 'product-data-generator' ); ?></button>
                    <button type="button" class="button" id="pdg-confirm-cancel"><?php esc_html_e( 'Cancel', 'product-data-generator' ); ?></button>
                </p>
            </div>

            <div id="pdg-preview-content" style="display: none;">
                <div class="pdg-preview-stats">
                    <div class="pdg-stat">
                        <strong class="pdg-stat-label"><?php esc_html_e( 'Products:', 'product-data-generator' ); ?></strong>
                        <span class="pdg-stat-value" id="pdg-preview-products">-</span>
                    </div>
                    <div class="pdg-stat">
                        <strong class="pdg-stat-label"><?php esc_html_e( 'Templates:', 'product-data-generator' ); ?></strong>
                        <span class="pdg-stat-value" id="pdg-preview-templates">-</span>
                    </div>
                    <div class="pdg-stat pdg-stat-total">
                        <strong class="pdg-stat-label"><?php esc_html_e( 'Total Generations:', 'product-data-generator' ); ?></strong>
                        <span class="pdg-stat-value" id="pdg-preview-total">-</span>
                    </div>
                </div>

                <div class="pdg-preview-table-wrapper" style="display: none;">
                    <table class="pdg-preview-table">
                        <thead>
                            <tr>
                                <th><?php esc_html_e( 'Product', 'product-data-generator' ); ?></th>
                                <th><?php esc_html_e( 'Templates', 'product-data-generator' ); ?></th>
                            </tr>
                        </thead>
                        <tbody id="pdg-preview-tbody"></tbody>
                    </table>
                    <p class="pdg-preview-note">
                        <?php esc_html_e( 'Showing first 10 products', 'product-data-generator' ); ?>
                    </p>
                </div>
            </div>

            <div class="pdg-queue-actions">
                <button 
                    type="button" 
                    id="pdg-preview-btn" 
                    class="button button-secondary button-large"
                    data-queue-id="<?php echo esc_attr( $post->ID ); ?>">
                    <?php esc_html_e( 'Preview Queue', 'product-data-generator' ); ?>
                </button>

                <button 
                    type="button" 
                    id="pdg-start-btn" 
                    class="button button-primary button-large"
                    data-queue-id="<?php echo esc_attr( $post->ID ); ?>"
                    data-unsaved="<?php echo esc_attr( 'auto-draft' === $status ? '1' : '' ); ?>"
                    <?php disabled( ! $can_start ); ?>>
                    <?php esc_html_e( 'Start Queue', 'product-data-generator' ); ?>
                </button>

                <?php if ( $is_processing ) : ?>
                    <button 
                        type="button" 
                        id="pdg-pause-btn" 
                        class="button button-secondary button-large">
                        <?php esc_html_e( 'Pause Queue', 'product-data-generator' ); ?>
                    </button>
                <?php endif; ?>
            </div>

            <?php if ( $is_processing ) : ?>
                <div class="notice notice-info inline">
                    <p><?php esc_html_e( 'This queue is currently processing. Check the Progress section below for details. Changes to its settings are not saved until it finishes or is paused.', 'product-data-generator' ); ?></p>
                </div>
            <?php endif; ?>

            <?php if ( 'pdg_failed' === $status ) : ?>
                <div class="notice notice-error inline">
                    <p><?php esc_html_e( 'This queue finished with failures. See Progress for the reasons.', 'product-data-generator' ); ?></p>
                </div>
            <?php endif; ?>

            <?php if ( $is_completed ) : ?>
                <div class="notice notice-success inline">
                    <p><?php esc_html_e( 'This queue has completed processing. You can start it again to reprocess.', 'product-data-generator' ); ?></p>
                </div>
            <?php endif; ?>
        </div>

        <style>
            .pdg-queue-preview {
                margin: -6px -12px -12px;
                padding: 12px;
            }
            .pdg-preview-stats {
                background: #f6f7f7;
                border: 1px solid #c3c4c7;
                border-radius: 4px;
                padding: 12px;
                margin-bottom: 12px;
            }
            .pdg-stat {
                display: flex;
                justify-content: space-between;
                align-items: center;
                padding: 4px 0;
                font-size: 13px;
            }
            .pdg-stat-total {
                margin-top: 8px;
                padding-top: 8px;
                border-top: 1px solid #c3c4c7;
                font-size: 14px;
            }
            .pdg-stat-value {
                font-weight: 600;
                color: #2271b1;
            }
            .pdg-preview-table-wrapper {
                max-height: 300px;
                overflow-y: auto;
                border: 1px solid #c3c4c7;
                border-radius: 4px;
                margin-bottom: 12px;
            }
            .pdg-preview-table {
                width: 100%;
                border-collapse: collapse;
                background: #fff;
            }
            .pdg-preview-table thead th {
                position: sticky;
                top: 0;
                background: #f6f7f7;
                padding: 8px;
                text-align: left;
                font-size: 12px;
                font-weight: 600;
                border-bottom: 1px solid #c3c4c7;
            }
            .pdg-preview-table tbody td {
                padding: 8px;
                font-size: 12px;
                border-bottom: 1px solid #dcdcde;
            }
            .pdg-preview-table tbody tr:last-child td {
                border-bottom: none;
            }
            .pdg-preview-note {
                font-size: 11px;
                color: #646970;
                font-style: italic;
                text-align: center;
                margin: 8px 0 0;
            }
            #pdg-confirm { border: 1px solid #c3c4c7; border-left: 4px solid #dba617; background: #fff; padding: 0 12px; margin-bottom: 12px; }
            #pdg-confirm ul { list-style: disc; padding-left: 18px; }
            .pdg-queue-actions {
                display: flex;
                flex-direction: column;
                gap: 8px;
                margin-bottom: 12px;
            }
            .pdg-queue-actions .button {
                width: 100%;
            }
        </style>
        <?php
    }

    /**
     * Render progress metabox
     */
    public static function render_progress_metabox( $post ) {
        $progress = get_post_meta( $post->ID, '_pdg_progress', true );
        
        if ( ! is_array( $progress ) || empty( $progress ) ) {
            echo '<p class="description">' . esc_html__( 'No progress data available yet. Start the queue to see progress.', 'product-data-generator' ) . '</p>';
            return;
        }

        $counts = self::counts( $progress );
        $current_product = isset( $progress['current_product_id'] ) ? $progress['current_product_id'] : 0;

        ?>
        <div class="pdg-queue-progress">
            <div class="pdg-progress-bar-wrapper">
                <div class="pdg-progress-bar">
                    <?php self::render_bar( $counts, '' ); ?>
                </div>
                <div class="pdg-progress-text"><?php echo esc_html( self::summary( $counts ) ); ?></div>
            </div>

            <div class="pdg-progress-stats">
                <?php
                $stats = [
                    [ __( 'Completed:', 'product-data-generator' ), $counts['completed'], 'pdg-success' ],
                    [ __( 'Failed:', 'product-data-generator' ), $counts['failed'], 'pdg-error' ],
                    [ __( 'Skipped:', 'product-data-generator' ), $counts['skipped'], '' ],
                    [ __( 'Remaining:', 'product-data-generator' ), max( 0, $counts['total'] - $counts['processed'] ), '' ],
                ];
                foreach ( $stats as list( $label, $value, $class ) ) {
                    printf( '<div class="pdg-progress-stat"><span class="pdg-progress-stat-label">%s</span><span class="pdg-progress-stat-value %s">%d</span></div>', esc_html( $label ), esc_attr( $class ), (int) $value );
                }
                ?>
            </div>

            <?php if ( $current_product ) : 
                $product = wc_get_product( $current_product );
                if ( $product ) :
                ?>
                <div class="pdg-current-product">
                    <strong><?php esc_html_e( 'Currently Processing:', 'product-data-generator' ); ?></strong><br>
                    <a href="<?php echo esc_url( get_edit_post_link( $current_product ) ); ?>" target="_blank">
                        <?php echo esc_html( $product->get_name() ); ?>
                    </a>
                </div>
            <?php 
                endif;
            endif; 

            self::render_results( $post->ID );
            self::render_undo( $post );
            ?>
        </div>

        <style>
            .pdg-queue-progress {
                margin: -6px -12px -12px;
                padding: 12px;
                overflow-wrap: anywhere;
            }
            .pdg-progress-bar-wrapper {
                margin-bottom: 16px;
            }
            .pdg-progress-bar {
                display: flex;
                height: 24px;
                background: #f0f0f1;
                border-radius: 4px;
                overflow: hidden;
                margin-bottom: 4px;
            }
            .pdg-progress-bar span { height: 100%; }
            .pdg-progress-fill { background: #2271b1; }
            .pdg-progress-fill-failed { background: #d63638; }
            .pdg-progress-fill-skipped { background: #a7aaad; }
            .pdg-progress-text {
                font-size: 13px;
                text-align: center;
            }
            .pdg-progress-stats {
                display: flex;
                justify-content: space-around;
                padding: 12px;
                background: #f6f7f7;
                border-radius: 4px;
                margin-bottom: 12px;
            }
            .pdg-progress-stat {
                text-align: center;
                font-size: 13px;
            }
            .pdg-progress-stat-label {
                display: block;
                color: #646970;
                margin-bottom: 4px;
            }
            .pdg-progress-stat-value {
                display: block;
                font-size: 18px;
                font-weight: 600;
            }
            .pdg-progress-stat-value.pdg-success {
                color: #00a32a;
            }
            .pdg-progress-stat-value.pdg-error {
                color: #d63638;
            }
            .pdg-current-product {
                padding: 12px;
                background: #f0f6fc;
                border-left: 4px solid #2271b1;
                border-radius: 4px;
                font-size: 13px;
            }
            .pdg-current-product a {
                text-decoration: none;
            }
            .pdg-results h3, .pdg-undo h3 { margin: 16px 0 8px; font-size: 13px; }
        </style>
        <?php
    }

    private static function counts( array $progress ) {
        $counts = [];
        foreach ( [ 'total', 'completed', 'failed', 'skipped' ] as $key ) {
            $counts[ $key ] = isset( $progress[ $key ] ) ? (int) $progress[ $key ] : 0;
        }
        $counts['processed'] = $counts['completed'] + $counts['failed'] + $counts['skipped'];
        return $counts;
    }

    /** Failures are never counted as done. */
    private static function summary( array $counts ) {
        if ( $counts['failed'] && $counts['failed'] === $counts['total'] ) {
            /* translators: 1: failed count, 2: total count */
            return sprintf( __( '%1$d of %2$d failed', 'product-data-generator' ), $counts['failed'], $counts['total'] );
        }
        /* translators: 1: completed count, 2: total count */
        $parts = [ sprintf( __( '%1$d of %2$d completed', 'product-data-generator' ), $counts['completed'], $counts['total'] ) ];
        if ( $counts['failed'] ) {
            /* translators: %d: failed count */
            $parts[] = sprintf( __( '%d failed', 'product-data-generator' ), $counts['failed'] );
        }
        if ( $counts['skipped'] ) {
            /* translators: %d: skipped count */
            $parts[] = sprintf( __( '%d skipped', 'product-data-generator' ), $counts['skipped'] );
        }
        return implode( ', ', $parts );
    }

    private static function render_bar( array $counts, $suffix ) {
        foreach ( [ 'completed' => 'pdg-progress-fill', 'failed' => 'pdg-progress-fill-failed', 'skipped' => 'pdg-progress-fill-skipped' ] as $key => $class ) {
            if ( $counts[ $key ] && $counts['total'] ) {
                printf( '<span class="%s%s" style="width: %s%%;"></span>', esc_attr( $class ), esc_attr( $suffix ), esc_attr( round( 100 * $counts[ $key ] / $counts['total'], 2 ) ) );
            }
        }
    }

    /** Failures, and every product whose text was kept, by name. */
    private static function render_results( $queue_id ) {
        $rows = [];
        foreach ( (array) get_post_meta( $queue_id, '_pdg_results', true ) as $result ) {
            if ( ! is_array( $result ) ) {
                continue;
            }
            $failed = empty( $result['success'] );
            $kept = $result['kept'] ?? [];
            if ( $failed ) {
                /* translators: 1: template ID, 2: error message */
                $rows[ $result['product_id'] ]['failed'][] = sprintf( __( 'Failed (%1$s): %2$s', 'product-data-generator' ), $result['template_id'], $result['message'] );
            }
            foreach ( $kept as $label ) {
                $rows[ $result['product_id'] ]['kept'][] = $label;
            }
        }
        foreach ( (array) get_post_meta( $queue_id, '_pdg_kept', true ) as $product_id => $labels ) {
            foreach ( (array) $labels as $label ) {
                $rows[ $product_id ]['kept'][] = $label;
            }
        }
        if ( ! $rows ) {
            return;
        }

        echo '<div class="pdg-results"><h3>' . esc_html__( 'Failed and kept', 'product-data-generator' ) . '</h3><table class="widefat striped"><tbody>';
        foreach ( array_slice( $rows, 0, 200, true ) as $product_id => $row ) {
            $notes = array_map( 'esc_html', $row['failed'] ?? [] );
            if ( ! empty( $row['failed'] ) ) {
                $notes = array_map( static function( $note ) {
                    return '<span class="pdg-progress-stat-value pdg-error" style="display:inline;font-size:13px;">' . $note . '</span>';
                }, $notes );
            }
            if ( ! empty( $row['kept'] ) ) {
                /* translators: %s: field names */
                $notes[] = esc_html( sprintf( __( 'Kept existing text: %s', 'product-data-generator' ), implode( ', ', array_unique( $row['kept'] ) ) ) );
            }
            echo '<tr><td>' . self::product_link( $product_id ) . '</td><td>' . implode( '<br>', $notes ) . '</td></tr>';
        }
        echo '</tbody></table>';
        if ( count( $rows ) > 200 ) {
            /* translators: %d: number of products not listed */
            echo '<p class="description">' . esc_html( sprintf( __( 'And %d more products.', 'product-data-generator' ), count( $rows ) - 200 ) ) . '</p>';
        }
        echo '</div>';
    }

    private static function product_link( $product_id ) {
        $title = get_the_title( $product_id );
        $title = esc_html( '' !== $title ? $title : '#' . (int) $product_id );
        $url = get_edit_post_link( $product_id );
        return $url ? '<a href="' . esc_url( $url ) . '">' . $title . '</a>' : $title;
    }

    private static function render_undo( $post ) {
        $undone = Text_History::reports( $post->ID );
        $format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
        $items = [];
        $runs = array_reverse( Text_History::runs( $post->ID ), true );
        $pages = max( 1, (int) ceil( count( $runs ) / self::RUNS_PER_PAGE ) );
        $page = max( 1, min( $pages, isset( $_GET['pdg_runs_page'] ) ? (int) $_GET['pdg_runs_page'] : 1 ) );
        foreach ( array_slice( $runs, ( $page - 1 ) * self::RUNS_PER_PAGE, self::RUNS_PER_PAGE, true ) as $token => $started ) {
            $changed = Text_History::changed_products( $post->ID, $token );
            $report = $undone[ $token ] ?? null;
            if ( ! $changed && ! $report ) {
                continue;
            }
            /* translators: 1: date and time, 2: number of products */
            $item = '<p><strong>' . esc_html( sprintf( __( 'Run of %1$s', 'product-data-generator' ), date_i18n( $format, $started ) ) ) . '</strong> ';
            if ( $changed ) {
                /* translators: %d: number of products */
                $item .= esc_html( $changed >= 500
                    ? __( 'changed 500 or more products.', 'product-data-generator' )
                    : sprintf( _n( 'changed %d product.', 'changed %d products.', $changed, 'product-data-generator' ), $changed ) );
                if ( 'pdg_processing' !== $post->post_status ) {
                    $item .= ' <button type="button" class="button pdg-undo-btn" data-queue-id="' . esc_attr( $post->ID ) . '" data-run="' . esc_attr( $token ) . '">' . esc_html__( 'Undo this run', 'product-data-generator' ) . '</button>';
                }
            }
            $item .= '</p>';
            // A refused attempt changed nothing, so it has nothing to report.
            if ( $report && ( $report['restored'] || empty( $report['unfinished'] ) || array_filter( array_intersect_key( $report, array_flip( [ 'left', 'failed', 'denied', 'duplicate' ] ) ) ) ) ) {
                /* translators: %d: number of fields */
                $item .= '<p>' . esc_html( sprintf( _n( 'Undo restored %d field.', 'Undo restored %d fields.', $report['restored'], 'product-data-generator' ), $report['restored'] ) ) . '</p>';
                $lists = [
                    'left'   => __( 'Left alone because they were changed after the run:', 'product-data-generator' ),
                    'failed' => __( 'Could not be restored. Choose Undo this run to try again:', 'product-data-generator' ),
                    'denied' => __( 'Not restored because you cannot edit these products. Their history is kept:', 'product-data-generator' ),
                    'duplicate' => __( 'Not restored because the field is stored more than once on the product. Remove the duplicate, then choose Undo this run again:', 'product-data-generator' ),
                ];
                foreach ( $lists as $key => $heading ) {
                    if ( empty( $report[ $key ] ) ) {
                        continue;
                    }
                    $item .= '<p>' . esc_html( $heading ) . '</p><ul class="ul-disc">';
                    foreach ( $report[ $key ] as $row ) {
                        $item .= '<li>' . self::product_link( $row['product_id'] ) . ': ' . esc_html( $row['field'] ) . '</li>';
                    }
                    $item .= '</ul>';
                }
            }
            $items[] = $item;
        }
        if ( $pages > 1 ) {
            $links = [];
            if ( $page > 1 ) {
                $links[] = '<a href="' . esc_url( add_query_arg( 'pdg_runs_page', $page - 1 ) ) . '">' . esc_html__( 'Newer runs', 'product-data-generator' ) . '</a>';
            }
            if ( $page < $pages ) {
                $links[] = '<a href="' . esc_url( add_query_arg( 'pdg_runs_page', $page + 1 ) ) . '">' . esc_html__( 'Older runs', 'product-data-generator' ) . '</a>';
            }
            $items[] = '<p>' . implode( ' | ', $links ) . '</p>';
        }
        if ( $items ) {
            /* translators: %d: number of days */
            $kept_for = sprintf( _n( 'Undo history is kept for %d day.', 'Undo history is kept for %d days.', Text_History::days(), 'product-data-generator' ), Text_History::days() );
            echo '<div class="pdg-undo"><h3>' . esc_html__( 'Undo', 'product-data-generator' ) . '</h3><p class="description">' . esc_html__( 'Restores descriptions, short descriptions and SEO fields that nobody has edited since the run. Custom steps, images and status changes are not undone.', 'product-data-generator' ) . ' ' . esc_html( $kept_for ) . '</p>' . implode( '', $items ) . '</div>';
        }
    }

    /**
     * AJAX handler for undoing a run, some products at a time.
     */
    public static function ajax_undo_run() {
        check_ajax_referer( 'pdg_queue_nonce', 'nonce' );

        $queue_id = isset( $_POST['queue_id'] ) ? intval( $_POST['queue_id'] ) : 0;
        $token = isset( $_POST['run'] ) ? sanitize_text_field( wp_unslash( $_POST['run'] ) ) : '';

        if ( ! current_user_can( 'manage_woocommerce' ) || 'pdg_queue' !== get_post_type( $queue_id ) || ! isset( Text_History::runs( $queue_id )[ $token ] ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid queue or permissions.', 'product-data-generator' ) ] );
        }

        $after = isset( $_POST['after'] ) ? (string) absint( $_POST['after'] ) : '0';
        $result = Text_History::undo( $queue_id, $token, 50, '0' === $after ? '' : $after );
        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ] );
        }

        if ( $result['busy'] && '' === $result['next'] ) {
            wp_send_json_error( [ 'message' => __( 'Some products were being saved. Choose Undo again to finish.', 'product-data-generator' ) ] );
        }
        wp_send_json_success( [ 'next' => $result['next'] ] );
    }

    /**
     * Save queue meta
     */
    public static function save_queue_meta( $post_id, $post ) {
        // Check nonce
        if ( ! isset( $_POST['pdg_queue_nonce'] ) || ! wp_verify_nonce( $_POST['pdg_queue_nonce'], 'pdg_queue_meta' ) ) {
            return;
        }

        // Check autosave
        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }

        // Check permissions
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }

        // Don't save if processing
        if ( $post->post_status === 'pdg_processing' ) {
            return;
        }

        // Save product picks
        if ( isset( $_POST['pdg_picks'] ) ) {
            Product_Picks::save( $post_id, wp_unslash( $_POST['pdg_picks'] ) );
        }

        update_post_meta( $post_id, '_pdg_replace_text', isset( $_POST['pdg_replace_text'] ) );

        // Save template config
        if ( isset( $_POST['pdg_templates'] ) && is_array( $_POST['pdg_templates'] ) ) {
            $template_config = [];
            
            foreach ( $_POST['pdg_templates'] as $template_id => $config ) {
                $template_config[ $template_id ] = [
                    'enabled'           => isset( $config['enabled'] ) ? true : false,
                    'skip_if_generated' => isset( $config['skip_if_generated'] ) ? true : false,
                ];
            }
            
            update_post_meta( $post_id, '_pdg_template_config', $template_config );
        }

        // Save task options
        $task_options = [
            'fetch_data'       => isset( $_POST['pdg_task_fetch_data'] ) ? true : false,
            'replace_image'    => isset( $_POST['pdg_task_replace_image'] ) ? true : false,
            'generate_content' => isset( $_POST['pdg_task_generate_content'] ) ? true : false,
        ];
        update_post_meta( $post_id, '_pdg_task_options', $task_options );

        // Save options
        if ( isset( $_POST['pdg_batch_size'] ) ) {
            update_post_meta( $post_id, '_pdg_batch_size', absint( $_POST['pdg_batch_size'] ) );
        }

        if ( isset( $_POST['pdg_delay'] ) ) {
            update_post_meta( $post_id, '_pdg_delay', absint( $_POST['pdg_delay'] ) );
        }

        $cron_settings = [
            'enabled'          => isset( $_POST['pdg_cron_enabled'] ),
            'interval_minutes' => isset( $_POST['pdg_cron_interval_minutes'] ) ? max( 1, absint( $_POST['pdg_cron_interval_minutes'] ) ) : 15,
        ];
        update_post_meta( $post_id, '_pdg_cron_settings', $cron_settings );

        $post_actions = [
            'change_post_status' => [
                'enabled' => isset( $_POST['pdg_post_action_change_status_enabled'] ),
                'status'  => isset( $_POST['pdg_post_action_change_status'] ) ? sanitize_key( wp_unslash( $_POST['pdg_post_action_change_status'] ) ) : 'publish',
            ],
        ];
        update_post_meta( $post_id, '_pdg_post_actions', $post_actions );
    }

    /**
     * WooCommerce's product search, also finding the statuses a queue can pick.
     */
    public static function ajax_search_products() {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( -1, 403 );
        }
        add_filter( 'woocommerce_search_products_post_statuses', static function() {
            return array_keys( Product_Picks::statuses() );
        } );
        // Checks WooCommerce's search nonce and hides products the user cannot read.
        \WC_AJAX::json_search_products();
    }

    /**
     * AJAX handler for preview queue
     */
    public static function ajax_preview_queue() {
        check_ajax_referer( 'pdg_queue_nonce', 'nonce' );

        $queue_id = isset( $_POST['queue_id'] ) ? intval( $_POST['queue_id'] ) : 0;

        if ( ! $queue_id || ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid queue or permissions.', 'product-data-generator' ) ] );
        }

        $preview = Queue_Processor::preview_queue( $queue_id );

        if ( is_wp_error( $preview ) ) {
            wp_send_json_error( [ 'message' => $preview->get_error_message() ] );
        }

        wp_send_json_success( $preview );
    }

    /**
     * AJAX handler for starting queue
     */
    public static function ajax_start_queue() {
        check_ajax_referer( 'pdg_queue_nonce', 'nonce' );

        $queue_id = isset( $_POST['queue_id'] ) ? intval( $_POST['queue_id'] ) : 0;

        if ( ! $queue_id || ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid queue or permissions.', 'product-data-generator' ) ] );
        }

        // Check for existing processing queue
        $existing = get_posts( [
            'post_type'      => 'pdg_queue',
            'post_status'    => 'pdg_processing',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'post__not_in'   => [ $queue_id ],
        ] );

        if ( ! empty( $existing ) ) {
            wp_send_json_error( [ 
                'message' => __( 'Another queue is already processing. Please wait for it to complete.', 'product-data-generator' ),
            ] );
        }

        $fingerprint = isset( $_POST['fingerprint'] ) ? sanitize_text_field( wp_unslash( $_POST['fingerprint'] ) ) : '';
        $result = Queue_Processor::start_queue( $queue_id, $fingerprint );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message(), 'code' => $result->get_error_code() ] );
        }

        wp_send_json_success( [ 
            'message' => __( 'Queue started successfully!', 'product-data-generator' ),
        ] );
    }

    /**
     * AJAX handler for pausing queue
     */
    public static function ajax_pause_queue() {
        check_ajax_referer( 'pdg_queue_nonce', 'nonce' );

        $queue_id = isset( $_POST['queue_id'] ) ? intval( $_POST['queue_id'] ) : 0;

        if ( ! $queue_id || ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'message' => __( 'Invalid queue or permissions.', 'product-data-generator' ) ] );
        }

        $result = Queue_Processor::pause_queue( $queue_id );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'message' => $result->get_error_message() ] );
        }

        wp_send_json_success( [ 
            'message' => __( 'Queue paused successfully!', 'product-data-generator' ),
        ] );
    }

    /**
     * AJAX handler to check queue lock status
     */
    public static function ajax_check_queue_lock() {
        check_ajax_referer( 'pdg_queue_nonce', 'nonce' );

        $has_lock = Queue_Processor::has_active_queue();

        wp_send_json_success( [ 'has_lock' => $has_lock ] );
    }

    /**
     * Enqueue admin scripts
     */
    public static function enqueue_scripts( $hook ) {
        global $typenow;

        // Enqueue CSS on list table
        if ( $typenow === 'pdg_queue' ) {
            wp_enqueue_style(
                'pdg-queue-admin',
                PRODUCT_DATA_GENERATOR_PLUGIN_URL . 'assets/css/queue-admin.css',
                [],
                PRODUCT_DATA_GENERATOR_VERSION
            );
        }

        if ( ! in_array( $hook, [ 'post.php', 'post-new.php' ] ) ) {
            return;
        }

        $screen = get_current_screen();
        if ( ! $screen || $screen->post_type !== 'pdg_queue' ) {
            return;
        }

        // WooCommerce's product search and enhanced select fields.
        wp_enqueue_script( 'wc-enhanced-select' );
        wp_enqueue_style( 'woocommerce_admin_styles' );

        wp_enqueue_script(
            'pdg-queue-admin',
            PRODUCT_DATA_GENERATOR_PLUGIN_URL . 'assets/js/queue-admin.js',
            [ 'jquery' ],
            PRODUCT_DATA_GENERATOR_VERSION,
            true
        );

        wp_localize_script( 'pdg-queue-admin', 'pdgQueue', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( 'pdg_queue_nonce' ),
            'i18n'    => [
                'error'           => __( 'Error', 'product-data-generator' ),
                'previewError'    => __( 'Failed to load preview', 'product-data-generator' ),
                'startError'      => __( 'Failed to start queue', 'product-data-generator' ),
                'pauseError'      => __( 'Failed to pause queue', 'product-data-generator' ),
                'noTemplates'     => __( 'Please select at least one template.', 'product-data-generator' ),
                'unsaved'         => __( 'Save the queue first. Start uses the saved settings, and this screen has changes that are not saved.', 'product-data-generator' ),
                'undoError'       => __( 'Undo failed', 'product-data-generator' ),
                'confirmUndo'     => __( 'Put back the previous text for this run? Text edited since the run is left alone. Custom steps, images and status changes are not undone.', 'product-data-generator' ),
                'undoing'         => __( 'Undoing…', 'product-data-generator' ),
                'confirmPause'    => __( 'Are you sure you want to pause this queue?', 'product-data-generator' ),
            ],
        ] );
    }

    /**
     * Add custom columns to list table
     */
    public static function custom_columns( $columns ) {
        $new_columns = [];
        
        foreach ( $columns as $key => $label ) {
            $new_columns[ $key ] = $label;
            
            if ( $key === 'title' ) {
                $new_columns['pdg_progress'] = __( 'Progress', 'product-data-generator' );
                $new_columns['pdg_products'] = __( 'Products', 'product-data-generator' );
                $new_columns['pdg_templates'] = __( 'Templates', 'product-data-generator' );
            }
        }
        
        return $new_columns;
    }

    /**
     * Render custom column content
     */
    public static function render_custom_column( $column, $post_id ) {
        switch ( $column ) {
            case 'pdg_progress':
                $progress = get_post_meta( $post_id, '_pdg_progress', true );
                
                if ( is_array( $progress ) && ! empty( $progress ) ) {
                    $counts = self::counts( $progress );
                    echo '<div class="pdg-progress-mini"><div class="pdg-progress-bar-mini">';
                    self::render_bar( $counts, '-mini' );
                    echo '</div><span class="pdg-progress-text-mini">' . esc_html( self::summary( $counts ) ) . '</span></div>';
                } else {
                    echo '<span class="pdg-progress-text-mini">—</span>';
                }
                break;
            case 'pdg_products':
                $preview = get_post_meta( $post_id, '_pdg_preview_cache', true );
                
                if ( is_array( $preview ) && isset( $preview['product_count'] ) ) {
                    echo esc_html( $preview['product_count'] );
                } else {
                    echo '—';
                }
                break;

            case 'pdg_templates':
                $template_config = get_post_meta( $post_id, '_pdg_template_config', true );
                
                if ( is_array( $template_config ) ) {
                    $enabled = array_filter( $template_config, function( $config ) {
                        return isset( $config['enabled'] ) && $config['enabled'];
                    } );
                    echo esc_html( count( $enabled ) );
                } else {
                    echo '—';
                }
                break;
        }
    }
}
