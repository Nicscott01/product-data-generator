<?php
/**
 * Queue Processor
 *
 * Handles background processing of bulk generation queues using Action Scheduler
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator\Queue;

use ProductDataGenerator\AI_Client_Adapter;
use ProductDataGenerator\Auto_Save_Handler;
use ProductDataGenerator\Draft_Fields;
use ProductDataGenerator\Draft_Store;
use ProductDataGenerator\Drafts;
use ProductDataGenerator\Product_Fields;
use ProductDataGenerator\Settings;
use ProductDataGenerator\Template_Registry;
use ProductDataGenerator\Text_History;

defined( 'ABSPATH' ) || exit;

class Queue_Processor {

    const HOOK_PROCESS_BATCH = 'pdg_process_queue_batch';
    const HOOK_PROCESS_PRODUCT = 'pdg_process_queue_product';
    const HOOK_RECONCILE_QUEUE = 'pdg_reconcile_queue';
    const RECONCILIATION_DELAY = 10;
    private const DRAFT_RATE_OPTION = 'pdg_draft_queue_not_before';
    
    /**
     * Initialize the processor
     */
    public static function init() {
        // Register Action Scheduler hooks
        add_action( self::HOOK_PROCESS_BATCH, [ __CLASS__, 'process_batch' ], 10, 1 );
        add_action( self::HOOK_PROCESS_PRODUCT, [ __CLASS__, 'process_product' ], 10, 4 );
        add_action( self::HOOK_RECONCILE_QUEUE, [ __CLASS__, 'reconcile_queue' ], 10, 1 );
    }

    /**
     * Check if there's an active queue processing
     *
     * @return bool
     */
    public static function has_active_queue() {
        $processing = get_posts( [
            'post_type'      => 'pdg_queue',
            'post_status'    => 'pdg_processing',
            'posts_per_page' => 1,
            'fields'         => 'ids',
        ] );

        return ! empty( $processing );
    }

    /**
     * Preview queue without starting it
     *
     * @param int $queue_id Queue post ID
     * @return array|\WP_Error Preview data or error
     */
    public static function preview_queue( $queue_id ) {
        $queue = get_post( $queue_id );
        
        if ( ! $queue || $queue->post_type !== 'pdg_queue' ) {
            return new \WP_Error( 'invalid_queue', __( 'Invalid queue ID.', 'product-data-generator' ) );
        }

        $query_args = Product_Picks::query_args( $queue_id );
        
        if ( is_wp_error( $query_args ) ) {
            return $query_args;
        }

        // Get template config
        $template_config = get_post_meta( $queue_id, '_pdg_template_config', true );
        
        if ( ! is_array( $template_config ) ) {
            return new \WP_Error( 'no_templates', __( 'No template configuration found.', 'product-data-generator' ) );
        }

        // Filter enabled templates
        $enabled_templates = array_filter( $template_config, function( $config ) {
            return isset( $config['enabled'] ) && $config['enabled'];
        } );

        if ( empty( $enabled_templates ) ) {
            return new \WP_Error( 'no_templates', __( 'No templates selected.', 'product-data-generator' ) );
        }

        // Calculate total generations accounting for skip logic
        $total_generations = 0;
        $product_count = 0;
        $preview_products = [];
        $preview_limit = 10;
        $found_products = false;
        $held = 0;
        $draft_mode = Settings::is_draft_mode();
        $rules = self::rules( $queue_id );
        $kept = [];
        $selection = [];
        $confirm = [ 'products' => 0, 'fill_fields' => 0, 'kept_fields' => 0, 'kept_products' => 0, 'replace_fields' => 0, 'custom_steps' => 0, 'drafts' => 0 ];

        foreach ( self::select_products( $query_args, $enabled_templates, $draft_mode, $rules, $found_products, $held, $kept ) as $product_id => $product_generations ) {
            self::count_fields( $confirm, $product_id, $product_generations, $draft_mode, $rules );
            $selection[ $product_id ] = $product_generations;
            $total_generations += count( $product_generations );

            // Add to preview
            if ( $product_count < $preview_limit ) {
                $product = wc_get_product( $product_id );
                
                $preview_products[] = [
                    'id'         => $product_id,
                    'name'       => $product ? $product->get_name() : __( 'Unknown Product', 'product-data-generator' ),
                    'templates'  => $product_generations,
                    'edit_link'  => get_edit_post_link( $product_id ),
                ];
            }
            ++$product_count;
        }

        if ( ! $found_products ) {
            return new \WP_Error( 'no_products', __( 'No products match these picks.', 'product-data-generator' ) );
        }

        foreach ( $kept as $fields ) {
            $confirm['kept_fields'] += count( $fields );
            ++$confirm['kept_products'];
        }
        $confirm['held'] = $held;

        // Cache preview for later use
        $preview_data = [
            'product_count'      => $product_count,
            'template_count'     => count( $enabled_templates ),
            'total_generations'  => $total_generations,
            'preview_products'   => $preview_products,
            'generated_at'       => current_time( 'timestamp' ),
            'confirm'            => $confirm + [
                'lines'       => self::confirmation( $queue_id, $confirm, $draft_mode, $rules ),
                'fingerprint' => self::fingerprint( $queue_id, $rules, $draft_mode, $confirm, $selection ),
            ],
        ];

        update_post_meta( $queue_id, '_pdg_preview_cache', $preview_data );

        return $preview_data;
    }

    /**
     * Start queue processing
     *
     * @param int $queue_id Queue post ID
     * @param string|null $confirmed Fingerprint of the confirmation shown; null when nobody was shown one.
     * @return true|\WP_Error True on success, WP_Error on failure
     */
    public static function start_queue( $queue_id, $confirmed = null ) {
        $queue = get_post( $queue_id );
        
        if ( ! $queue || $queue->post_type !== 'pdg_queue' ) {
            return new \WP_Error( 'invalid_queue', __( 'Invalid queue ID.', 'product-data-generator' ) );
        }

        if ( $queue->post_status === 'pdg_processing' ) {
            return new \WP_Error( 'queue_already_processing', __( 'This queue is already processing.', 'product-data-generator' ) );
        }

        // Check for existing processing queue (excluding this one)
        $processing = get_posts( [
            'post_type'      => 'pdg_queue',
            'post_status'    => 'pdg_processing',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'post__not_in'   => [ $queue_id ],
        ] );

        if ( ! empty( $processing ) ) {
            return new \WP_Error( 'queue_locked', __( 'Another queue is already processing.', 'product-data-generator' ) );
        }

        // Get and validate configuration
        $query_args = Product_Picks::query_args( $queue_id );
        
        if ( is_wp_error( $query_args ) ) {
            return $query_args;
        }

        $template_config = get_post_meta( $queue_id, '_pdg_template_config', true );
        
        if ( ! is_array( $template_config ) ) {
            return new \WP_Error( 'no_templates', __( 'No template configuration found.', 'product-data-generator' ) );
        }

        // Filter enabled templates
        $enabled_templates = array_filter( $template_config, function( $config ) {
            return isset( $config['enabled'] ) && $config['enabled'];
        } );

        if ( empty( $enabled_templates ) ) {
            return new \WP_Error( 'no_templates', __( 'No templates selected.', 'product-data-generator' ) );
        }

        $work_items = [];
        $draft_mode = Settings::is_draft_mode();
        $held = 0;
        $found_products = false;
        $rules = self::rules( $queue_id );
        $kept = [];
        $selection = [];
        $confirm = [ 'products' => 0, 'fill_fields' => 0, 'kept_fields' => 0, 'kept_products' => 0, 'replace_fields' => 0, 'custom_steps' => 0, 'drafts' => 0 ];

        foreach ( self::select_products( $query_args, $enabled_templates, $draft_mode, $rules, $found_products, $held, $kept ) as $product_id => $work ) {
            self::count_fields( $confirm, $product_id, $work, $draft_mode, $rules );
            $selection[ $product_id ] = $work;
            foreach ( $work as $template_id ) {
                $work_items[] = [
                    'product_id'  => $product_id,
                    'template_id' => $template_id,
                ];
            }
        }

        if ( null !== $confirmed ) {
            foreach ( $kept as $fields ) {
                $confirm['kept_fields'] += count( $fields );
                ++$confirm['kept_products'];
            }
            $confirm['held'] = $held;
            if ( $confirmed !== self::fingerprint( $queue_id, $rules, $draft_mode, $confirm, $selection ) ) {
                return new \WP_Error( 'stale_confirmation', __( 'The queue or its products changed. Check the new summary, then start.', 'product-data-generator' ) );
            }
        }

        if ( ! $found_products ) {
            return new \WP_Error( 'no_products', __( 'No products match these picks.', 'product-data-generator' ) );
        }

        if ( empty( $work_items ) ) {
            if ( $held ) {
                return new \WP_Error( 'no_work', __( 'No work to do now. Some items are set aside under "Needs attention" or waiting to be retried.', 'product-data-generator' ) );
            }
            if ( $kept ) {
                return new \WP_Error( 'no_work', __( 'No work to do. Every field these picks would fill already has text.', 'product-data-generator' ) );
            }
            return new \WP_Error( 'no_work', __( 'No work to do. All selected templates may already be generated.', 'product-data-generator' ) );
        }

        // Initialize progress
        $progress = [
            'total'              => count( $work_items ),
            'completed'          => 0,
            'failed'             => 0,
            'skipped'            => 0,
            'started_at'         => current_time( 'timestamp' ),
            'current_product_id' => null,
        ];
        $run_token = wp_generate_password( 12, false, false );

        update_post_meta( $queue_id, '_pdg_progress', $progress );
        update_post_meta( $queue_id, '_pdg_work_items', $work_items );
        update_post_meta( $queue_id, '_pdg_product_states', self::build_product_states( $work_items ) );
        update_post_meta( $queue_id, '_pdg_run_token', $run_token );
        update_post_meta( $queue_id, '_pdg_draft_run', $draft_mode );
        update_post_meta( $queue_id, '_pdg_results', [] );
        update_post_meta( $queue_id, '_pdg_kept', $kept );
        update_post_meta( $queue_id, '_pdg_run_replace', ! $rules['only_empty'] );
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions(
                self::HOOK_RECONCILE_QUEUE,
                [ $queue_id ],
                self::get_queue_group( $queue_id )
            );
        }

        // Update queue status
        wp_update_post( [
            'ID'          => $queue_id,
            'post_status' => 'pdg_processing',
        ] );

        // Schedule first batch
        self::schedule_next_batch( $queue_id );

        do_action( 'product_data_generator_queue_started', $queue_id, count( $work_items ) );

        return true;
    }

    /** Share selection between Preview and Start, counting only eligible products toward a cap. */
    private static function select_products( array $args, array $templates, $draft_mode, array $rules, &$found_products, &$held, array &$kept ) {
        $cap = max( 0, (int) $args['posts_per_page'] );
        $selected = 0;
        foreach ( self::candidate_products( $args, $cap ) as $product_id ) {
            $found_products = true;
            $work = self::work_for_product( $product_id, $templates, $draft_mode, $held );
            if ( ! $draft_mode && ! self::has_something_to_do( $product_id, $work, $rules ) ) {
                // Nothing to fill: no work and no place in the limit, but the results still name it.
                $fields = $rules['only_empty'] ? self::kept_fields( $product_id, $work ) : [];
                if ( $fields ) {
                    $kept[ $product_id ] = $fields;
                }
                $work = [];
            }
            if ( $cap > 0 && ! $work ) {
                continue;
            }
            yield $product_id => $work;
            if ( ++$selected === $cap ) {
                return;
            }
        }
    }

    /** Everything a confirmation was built from: the saved settings and the counted work. */
    private static function fingerprint( $queue_id, array $rules, $draft_mode, array $confirm, array $selection ) {
        $settings = [];
        foreach ( [ '_pdg_template_config', '_pdg_task_options', '_pdg_post_actions', '_pdg_product_picks' ] as $key ) {
            $settings[] = get_post_meta( $queue_id, $key, true );
        }
        return md5( wp_json_encode( [ $settings, $rules, (bool) $draft_mode, $confirm, $selection ] ) );
    }

    /** Read past ineligible products without loading the entire ordered candidate set. */
    private static function candidate_products( array $args, $cap ) {
        $args['fields'] = 'ids';
        if ( ! $cap ) {
            yield from get_posts( $args );
            return;
        }

        $args['posts_per_page'] = 50;
        $args['offset'] = 0;
        do {
            $ids = get_posts( $args );
            yield from $ids;
            $args['offset'] += count( $ids );
        } while ( count( $ids ) === $args['posts_per_page'] );
    }

    /**
     * Work still due for a product, leaving out failures that are set aside or waiting.
     *
     * @param int   $product_id Product ID.
     * @param array $templates Enabled templates.
     * @param bool  $draft_mode Whether drafts are generated.
     * @param int   $held Incremented for each item left out.
     * @return string[]
     */
    private static function work_for_product( $product_id, array $templates, $draft_mode, &$held = 0 ) {
        $work = [];
        foreach ( self::unfinished_work( $product_id, $templates, $draft_mode ) as $work_id ) {
            if ( Failure_Tracker::is_blocked( $product_id, $work_id ) ) {
                ++$held;
            } else {
                $work[] = $work_id;
            }
        }
        return $work;
    }

    /** Text is replaced only when the queue says so. */
    private static function rules( $queue_id ) {
        $tasks = get_post_meta( $queue_id, '_pdg_task_options', true );
        return [
            'only_empty' => ! get_post_meta( $queue_id, '_pdg_replace_text', true ),
            'generate'   => ! is_array( $tasks ) || ! empty( $tasks['generate_content'] ),
            // Tasks that run whether or not a text field needs writing; same default as the worker.
            'other'      => ! is_array( $tasks ) || ! empty( $tasks['fetch_data'] ) || ! empty( $tasks['replace_image'] ),
        ];
    }

    /** Whether a template could write anything: custom steps always might. */
    private static function can_fill( $product_id, $template_id ) {
        $fields = Product_Fields::for_template( $template_id );
        foreach ( $fields as $key ) {
            if ( ! Product_Fields::has_text( $product_id, $key ) ) {
                return true;
            }
        }
        return ! $fields;
    }

    private static function has_something_to_do( $product_id, array $work, array $rules ) {
        if ( ! $rules['only_empty'] || ! $rules['generate'] || $rules['other'] ) {
            return (bool) $work;
        }
        foreach ( $work as $template_id ) {
            if ( self::can_fill( $product_id, $template_id ) ) {
                return true;
            }
        }
        return false;
    }

    /** Labels of the fields these templates would leave because they have text. */
    private static function kept_fields( $product_id, array $templates ) {
        $kept = [];
        foreach ( $templates as $template_id ) {
            foreach ( Product_Fields::for_template( $template_id ) as $key ) {
                if ( Product_Fields::has_text( $product_id, $key ) ) {
                    $kept[] = Product_Fields::label( $key );
                }
            }
        }
        return $kept;
    }

    private static function count_fields( array &$count, $product_id, array $work, $draft_mode, array $rules ) {
        $count['products'] += $work ? 1 : 0;
        if ( $draft_mode ) {
            $count['drafts'] += count( $work );
            return;
        }
        if ( ! $rules['generate'] ) {
            return;
        }
        $kept = 0;
        foreach ( $work as $template_id ) {
            $fields = Product_Fields::for_template( $template_id );
            if ( ! $fields ) {
                ++$count['custom_steps'];
                continue;
            }
            foreach ( $fields as $key ) {
                if ( ! Product_Fields::has_text( $product_id, $key ) ) {
                    ++$count['fill_fields'];
                } elseif ( $rules['only_empty'] ) {
                    ++$kept;
                } else {
                    ++$count['replace_fields'];
                }
            }
        }
        $count['kept_fields'] += $kept;
        $count['kept_products'] += $kept ? 1 : 0;
    }

    /** The sentences shown before Start. */
    private static function confirmation( $queue_id, array $count, $draft_mode, array $rules ) {
        $products = function( $number ) {
            /* translators: %d: number of products */
            return sprintf( _n( '%d product', '%d products', $number, 'product-data-generator' ), $number );
        };
        $fields = function( $number ) {
            /* translators: %d: number of fields */
            return sprintf( _n( '%d field', '%d fields', $number, 'product-data-generator' ), $number );
        };
        $lines = [];
        if ( $draft_mode ) {
            /* translators: 1: number of drafts, 2: number of products */
            $lines[] = sprintf( __( 'Prepares drafts for review: %1$d, for %2$s. No product changes until someone approves a draft.', 'product-data-generator' ), $count['drafts'], $products( $count['products'] ) );
            return $lines;
        }
        $tasks = (array) get_post_meta( $queue_id, '_pdg_task_options', true );
        if ( ! $count['products'] ) {
            $lines[] = __( 'Nothing to do now.', 'product-data-generator' );
        }
        if ( $count['held'] ) {
            /* translators: %d: number of items */
            $lines[] = sprintf( _n( '%d item is left out: set aside, or waiting to be retried.', '%d items are left out: set aside, or waiting to be retried.', $count['held'], 'product-data-generator' ), $count['held'] );
        }
        /* translators: %s: number of products */
        $lines[] = sprintf( __( 'This run works on %s.', 'product-data-generator' ), $products( $count['products'] ) );
        if ( $rules['generate'] ) {
            /* translators: %s: number of fields */
            $lines[] = sprintf( __( 'Empty fields to fill: %s.', 'product-data-generator' ), $fields( $count['fill_fields'] ) );
            if ( $rules['only_empty'] ) {
                /* translators: 1: number of fields, 2: number of products */
                $lines[] = sprintf( __( 'Fields that already have text and are left as they are: %1$s, on %2$s.', 'product-data-generator' ), $fields( $count['kept_fields'] ), $products( $count['kept_products'] ) );
            } else {
                /* translators: %s: number of fields */
                $lines[] = sprintf( __( 'Warning: this run will replace existing text in %s.', 'product-data-generator' ), $fields( $count['replace_fields'] ) );
            }
        }
        if ( $count['custom_steps'] ) {
            /* translators: %d: number of custom steps */
            $lines[] = sprintf( _n( '%d custom step runs under its own rules.', '%d custom steps run under their own rules.', $count['custom_steps'], 'product-data-generator' ), $count['custom_steps'] );
        }
        if ( ! empty( $tasks['replace_image'] ) ) {
            $lines[] = __( 'Warning: the image step is on. Replaced images are deleted.', 'product-data-generator' );
        }
        $actions = get_post_meta( $queue_id, '_pdg_post_actions', true );
        if ( ! empty( $actions['change_post_status']['enabled'] ) ) {
            $lines[] = __( 'Products that succeed have their status changed.', 'product-data-generator' );
        }
        $lines[] = __( 'Undo restores descriptions, short descriptions and SEO fields that nobody has edited since. It does not undo custom steps, images or status changes.', 'product-data-generator' );
        return $lines;
    }

    private static function unfinished_work( $product_id, array $templates, $draft_mode ) {
        $work = [];
        if ( ! $draft_mode ) {
            $generation_meta = get_post_meta( $product_id, '_pdg_generations', true );
            $generation_meta = is_array( $generation_meta ) ? $generation_meta : [];
            foreach ( $templates as $id => $config ) {
                if ( Draft_Fields::IMAGE_TEMPLATE !== $id && ( empty( $config['skip_if_generated'] ) || ! isset( $generation_meta[ $id ] ) ) ) {
                    $work[] = $id;
                }
            }
            return $work;
        }

        $product = Drafts::product( $product_id );
        if ( ! $product ) {
            return [];
        }
        foreach ( array_intersect( array_keys( $templates ), Drafts::available_templates() ) as $id ) {
            // Schedule each image separately so galleries follow the same rate limit.
            $attachments = Draft_Fields::IMAGE_TEMPLATE === $id ? Draft_Fields::image_ids( $product ) : [ null ];
            foreach ( $attachments as $attachment_id ) {
                if ( Drafts::needs_generation( $product, $id, $attachment_id ) ) {
                    $work[] = Draft_Fields::target_key( $id, $attachment_id );
                }
            }
        }
        return $work;
    }

    private static function is_draft_run( $queue_id ) {
        return Settings::is_draft_mode() || (bool) get_post_meta( $queue_id, '_pdg_draft_run', true );
    }

    private static function draft_delay( $queue_id ) {
        return max( 5, (int) get_post_meta( $queue_id, '_pdg_delay', true ) );
    }

    /**
     * Pause queue processing
     *
     * @param int $queue_id Queue post ID
     * @return true|\WP_Error True on success, WP_Error on failure
     */
    public static function pause_queue( $queue_id ) {
        $queue = get_post( $queue_id );
        
        if ( ! $queue || $queue->post_type !== 'pdg_queue' ) {
            return new \WP_Error( 'invalid_queue', __( 'Invalid queue ID.', 'product-data-generator' ) );
        }

        if ( $queue->post_status !== 'pdg_processing' ) {
            return new \WP_Error( 'not_processing', __( 'Queue is not currently processing.', 'product-data-generator' ) );
        }

        // Cancel all pending actions for this queue
        as_unschedule_all_actions( self::HOOK_PROCESS_BATCH, [ $queue_id ] );
        as_unschedule_all_actions( self::HOOK_PROCESS_PRODUCT, null, 'pdg_queue_' . $queue_id );
        as_unschedule_all_actions( self::HOOK_RECONCILE_QUEUE, [ $queue_id ], self::get_queue_group( $queue_id ) );

        // Update status
        wp_update_post( [
            'ID'          => $queue_id,
            'post_status' => 'pdg_paused',
        ] );

        do_action( 'product_data_generator_queue_paused', $queue_id );

        return true;
    }

    /** Pause a run that was started before its queue needed new product picks. */
    private static function stop_if_unpicked( $queue_id ) {
        if ( ! Product_Picks::needs_repick( $queue_id ) ) {
            return false;
        }
        self::pause_queue( $queue_id );
        return true;
    }

    /**
     * Schedule next batch of work
     *
     * @param int $queue_id Queue post ID
     */
    private static function schedule_next_batch( $queue_id, $after = 0 ) {
        $delay = get_post_meta( $queue_id, '_pdg_delay', true );
        if ( empty( $delay ) ) {
            $delay = 2;
        }

        // Schedule batch processing
        as_schedule_single_action(
            time() + max( $delay, $after ),
            self::HOOK_PROCESS_BATCH,
            [ $queue_id ],
            'pdg_queue_' . $queue_id
        );
    }

    /**
     * Process a batch of products
     *
     * @param int $queue_id Queue post ID
     */
    public static function process_batch( $queue_id ) {
        $queue = get_post( $queue_id );
        
        if ( ! $queue || $queue->post_status !== 'pdg_processing' ) {
            return; // Queue was paused or deleted
        }
        if ( self::stop_if_unpicked( $queue_id ) ) {
            return;
        }

        $work_items = get_post_meta( $queue_id, '_pdg_work_items', true );
        $batch_size = get_post_meta( $queue_id, '_pdg_batch_size', true );

        if ( ! is_array( $work_items ) || empty( $work_items ) ) {
            self::schedule_queue_reconciliation( $queue_id );
            return;
        }

        if ( empty( $batch_size ) ) {
            $batch_size = 5;
        }

        // Get next batch
        $batch = array_slice( $work_items, 0, $batch_size );
        $is_draft = self::is_draft_run( $queue_id );
        $spacing = $is_draft ? self::draft_delay( $queue_id ) : 1;
        $draft_run_token = $is_draft ? (string) get_post_meta( $queue_id, '_pdg_run_token', true ) : null;
        
        // Schedule individual product processing
        foreach ( $batch as $index => $item ) {
            self::schedule_product_processing(
                $queue_id, $item['product_id'], $item['template_id'], time() + $index * $spacing, $draft_run_token
            );
        }

        // Remove processed items from work queue
        $remaining = array_slice( $work_items, $batch_size );
        update_post_meta( $queue_id, '_pdg_work_items', $remaining );

        // Schedule next batch if there's more work
        if ( ! empty( $remaining ) ) {
            self::schedule_next_batch( $queue_id, $is_draft ? count( $batch ) * $spacing : 0 );
        } else {
            /*
             * The final batch has been dispatched, but its individual product
             * actions may still be pending or in progress. Reconcile after
             * they finish instead of relying on concurrent workers to update
             * the same progress meta record without losing an increment.
             */
            self::schedule_queue_reconciliation( $queue_id, count( $batch ) * $spacing + self::RECONCILIATION_DELAY );
        }
    }

    /**
     * Process a single product/template combination
     *
     * @param int $queue_id Queue post ID
     * @param int $product_id Product ID
     * @param string $template_id Template ID
     */
    public static function process_product( $queue_id, $product_id, $template_id, $draft_run_token = null ) {
        $queue = get_post( $queue_id );
        
        if ( ! $queue || $queue->post_status !== 'pdg_processing' ) {
            return; // Queue was paused or deleted
        }
        if ( self::stop_if_unpicked( $queue_id ) ) {
            return;
        }
        $run_token = (string) get_post_meta( $queue_id, '_pdg_run_token', true );
        if ( null !== $draft_run_token && $draft_run_token !== $run_token ) {
            return;
        }
        if ( Failure_Tracker::was_recorded_in_run( $product_id, $template_id, $run_token ) ) {
            // Reconciliation can recover a failure whose queue result was lost.
            return;
        }
        if ( Failure_Tracker::is_blocked( $product_id, $template_id ) ) {
            self::log_result( $queue_id, $product_id, $template_id, null, __( 'Skipped (waiting or set aside)', 'product-data-generator' ), true );
            return;
        }

        // Get template config
        $template_config = get_post_meta( $queue_id, '_pdg_template_config', true );
        $config = isset( $template_config[ $template_id ] ) ? $template_config[ $template_id ] : [];

        // Get queue task options
        $task_options = get_post_meta( $queue_id, '_pdg_task_options', true );
        if ( ! is_array( $task_options ) ) {
            $task_options = [
                'fetch_data'      => true,
                'replace_image'   => false,
                'generate_content' => true,
            ];
        }

        if ( null !== $draft_run_token || self::is_draft_run( $queue_id ) ) {
            // Pin an existing run too if draft mode was enabled after it started.
            update_post_meta( $queue_id, '_pdg_draft_run', true );
            self::process_draft( $queue_id, $product_id, $template_id, $template_config, $task_options );
            return;
        }

        // Update current product in progress.
        $progress = get_post_meta( $queue_id, '_pdg_progress', true );
        $progress['current_product_id'] = $product_id;
        update_post_meta( $queue_id, '_pdg_progress', $progress );

        $product_state = self::get_product_state( $queue_id, $product_id );

        // Run pre-generation tasks (only once per product, not per template)
        // Use transient to track across multiple Action Scheduler executions
        $processed_key = 'pdg_processed_' . md5( $queue_id . '|' . $product_id . '|' . $run_token );
        $processing_key = 'pdg_processing_' . md5( $queue_id . '|' . $product_id . '|' . $run_token );
        $already_processed = get_transient( $processed_key );
        
        if ( empty( $product_state['pre_tasks_ran'] ) && ! $already_processed ) {
            if ( ! self::acquire_product_pre_task_lock( $processing_key ) ) {
                self::reschedule_product_processing( $queue_id, $product_id, $template_id );
                return;
            }

            try {
                $pre_task_result = self::run_pre_generation_tasks( $product_id, $task_options, $queue_id );

                $product_state['pre_tasks_ran'] = true;
                $product_state['pre_task_failed'] = is_wp_error( $pre_task_result );
                $product_state['pre_task_message'] = is_wp_error( $pre_task_result ) ? $pre_task_result->get_error_message() : '';
                $product_state['pre_task_do_not_retry'] = is_wp_error( $pre_task_result ) && $pre_task_result->get_error_data();

                self::save_product_state( $queue_id, $product_id, $product_state );

                // Mark as processed for this queue (expires in 1 hour to handle paused/resumed queues)
                set_transient( $processed_key, true, HOUR_IN_SECONDS );
            } finally {
                self::release_product_pre_task_lock( $processing_key );
            }
        } elseif ( empty( $product_state['pre_tasks_ran'] ) ) {
            $product_state = self::get_product_state( $queue_id, $product_id );
        }

        if ( ! empty( $product_state['pre_task_failed'] ) ) {
            /* translators: %s: pre-processing error message */
            self::log_result( $queue_id, $product_id, $template_id, false, sprintf( __( 'Pre-processing failed: %s', 'product-data-generator' ), $product_state['pre_task_message'] ), false, ! empty( $product_state['pre_task_do_not_retry'] ) );
            return;
        }

        // Skip AI generation if not requested
        if ( empty( $task_options['generate_content'] ) ) {
            self::log_result( $queue_id, $product_id, $template_id, true, __( 'Skipped (content generation disabled)', 'product-data-generator' ), true );
            return;
        }

        // Get the template
        $template = Template_Registry::get( $template_id );
        
        if ( ! $template ) {
            self::log_result( $queue_id, $product_id, $template_id, false, __( 'Template not found', 'product-data-generator' ) );
            return;
        }
        $template = clone $template;

        // Get the product
        $product = wc_get_product( $product_id );
        
        if ( ! $product ) {
            self::log_result( $queue_id, $product_id, $template_id, false, __( 'Product not found', 'product-data-generator' ) );
            return;
        }

        // Double-check skip logic (in case product was modified during queue)
        if ( isset( $config['skip_if_generated'] ) && $config['skip_if_generated'] ) {
            $generation_meta = get_post_meta( $product_id, '_pdg_generations', true );
            
            if ( is_array( $generation_meta ) && isset( $generation_meta[ $template_id ] ) ) {
                self::log_result( $queue_id, $product_id, $template_id, true, __( 'Skipped (already generated)', 'product-data-generator' ), true );
                return;
            }
        }

        // A run started before this rule has no setting, so it also keeps existing text.
        $only_empty = ! get_post_meta( $queue_id, '_pdg_run_replace', true );
        if ( $only_empty && ! self::can_fill( $product_id, $template_id ) ) {
            self::log_kept( $queue_id, $product_id, $template_id, self::kept_fields( $product_id, [ $template_id ] ) );
            return;
        }

        try {
            // Set product on template
            $template->set_product( $product );
            if ( 'product_seo' === $template_id ) {
                // Ask for the JSON that is saved, not page copy.
                $template->set_context( [ 'pdg_draft_seo_fields' => Draft_Fields::for_template( $template_id ) ] );
            }

            // Get messages
            $messages = $template->get_messages();

            // Get temperature from config
            $temperature = isset( $config['temperature'] ) ? floatval( $config['temperature'] ) : 0.7;
            $temperature = max( 0, min( 2, $temperature ) );

            $result = AI_Client_Adapter::generate_text(
                $messages,
                $temperature,
                2000,
                [
                    'source'      => 'queue',
                    'queue_id'    => $queue_id,
                    'template_id' => $template_id,
                    'product_id'  => $product_id,
                ]
            );

            if ( is_wp_error( $result ) ) {
                self::log_result( $queue_id, $product_id, $template_id, false, $result->get_error_message() );
                return;
            }

            // A run that has been undone takes nothing more, from any saver.
            if ( Text_History::is_undone( $queue_id, $run_token ) ) {
                return;
            }

            // Built-in fields are saved by the handler on this hook; other savers confirm, or throw.
            $outcome = Auto_Save_Handler::run_save( $result, $template_id, $product_id, $only_empty, Text_History::run_key( $queue_id, $run_token ) );

            if ( is_wp_error( $outcome ) ) {
                if ( 'pdg_text_kept' === $outcome->get_error_code() ) {
                    self::log_kept( $queue_id, $product_id, $template_id, $outcome->get_error_data()['kept'] );
                } elseif ( 'pdg_run_undone' !== $outcome->get_error_code() ) {
                    self::log_result( $queue_id, $product_id, $template_id, false, $outcome->get_error_message() );
                }
                return;
            }

            Auto_Save_Handler::record_generated( $product_id, $template_id );
            self::log_result( $queue_id, $product_id, $template_id, true, __( 'Generated successfully', 'product-data-generator' ), false, false, $outcome['kept'] ?? [] );

        } catch ( \Throwable $e ) {
            self::log_result( $queue_id, $product_id, $template_id, false, $e->getMessage() );
        }
    }

    private static function log_kept( $queue_id, $product_id, $template_id, array $kept ) {
        self::log_result( $queue_id, $product_id, $template_id, true, __( 'Skipped (kept existing text)', 'product-data-generator' ), true, false, $kept );
    }

    private static function process_draft( $queue_id, $product_id, $work_id, $template_config, array $task_options ) {
        $product = Drafts::product( $product_id );
        if ( ! $product ) {
            self::log_result( $queue_id, $product_id, $work_id, false, __( 'Product not found', 'product-data-generator' ) );
            return;
        }
        $parts = explode( ':', $work_id, 2 );
        $template = $parts[0];
        $attachment_id = isset( $parts[1] ) ? (int) $parts[1] : null;

        $retry_at = Draft_Store::locked( [ 'draft_bulk_worker' ], function() use ( $queue_id, $product, $work_id, $template_config, $task_options, $template, $attachment_id ) {
            $product_id = $product->get_id();
            if ( empty( $task_options['generate_content'] ) || ! Drafts::needs_generation( $product, $template, $attachment_id ) ) {
                self::log_result( $queue_id, $product_id, $work_id, true, __( 'Skipped (no draft needs generation)', 'product-data-generator' ), true );
                return 0;
            }

            $now = time();
            wp_cache_delete( self::DRAFT_RATE_OPTION, 'options' );
            wp_cache_delete( 'notoptions', 'options' );
            $next_slot = (int) get_option( self::DRAFT_RATE_OPTION, 0 );
            if ( $next_slot > $now ) {
                return $next_slot;
            }
            update_option( self::DRAFT_RATE_OPTION, $now + self::draft_delay( $queue_id ), false );

            $progress = get_post_meta( $queue_id, '_pdg_progress', true );
            $progress['current_product_id'] = $product_id;
            update_post_meta( $queue_id, '_pdg_progress', $progress );

            $temperature = (float) ( $template_config[ $template ]['temperature'] ?? 0.7 );
            $drafts = Drafts::generate_for_template( $product, $template, '', [
                'source' => 'queue',
                'queue_id' => $queue_id,
                'only_needed' => true,
                'attachment_id' => $attachment_id,
                'temperature' => max( 0, min( 2, $temperature ) ),
                'max_tokens' => 2000,
            ] );
            if ( is_wp_error( $drafts ) ) {
                if ( in_array( $drafts->get_error_code(), [ 'pdg_draft_busy', 'pdg_draft_changed' ], true ) ) {
                    return $now + self::draft_delay( $queue_id );
                }
                self::log_result( $queue_id, $product_id, $work_id, false, $drafts->get_error_message() );
            } else {
                self::log_result( $queue_id, $product_id, $work_id, true, __( 'Drafts ready for review', 'product-data-generator' ), ! $drafts );
            }
            return 0;
        } );

        if ( is_wp_error( $retry_at ) || $retry_at > 0 ) {
            $when = is_wp_error( $retry_at ) ? time() + self::draft_delay( $queue_id ) : max( time() + 1, $retry_at );
            self::schedule_product_processing(
                $queue_id, $product_id, $work_id, $when, (string) get_post_meta( $queue_id, '_pdg_run_token', true )
            );
        }
    }

    /**
     * Acquire an atomic per-product pre-task lock.
     *
     * @param string $lock_key Lock key.
     * @return bool True when the lock was acquired.
     */
    private static function acquire_product_pre_task_lock( $lock_key ) {
        $option_name = self::get_product_pre_task_lock_option_name( $lock_key );
        $now = time();

        if ( add_option( $option_name, $now, '', 'no' ) ) {
            return true;
        }

        $locked_at = (int) get_option( $option_name, 0 );

        if ( $locked_at && ( $now - $locked_at ) > ( 10 * MINUTE_IN_SECONDS ) ) {
            delete_option( $option_name );
            return (bool) add_option( $option_name, $now, '', 'no' );
        }

        return false;
    }

    /**
     * Release a per-product pre-task lock.
     *
     * @param string $lock_key Lock key.
     */
    private static function release_product_pre_task_lock( $lock_key ) {
        delete_option( self::get_product_pre_task_lock_option_name( $lock_key ) );
    }

    /**
     * Get the option name used for a per-product pre-task lock.
     *
     * @param string $lock_key Lock key.
     * @return string
     */
    private static function get_product_pre_task_lock_option_name( $lock_key ) {
        return '_pdg_pre_task_lock_' . md5( $lock_key );
    }

    /**
     * Reschedule a product/template when another worker is still running that product's pre-tasks.
     *
     * @param int    $queue_id Queue post ID.
     * @param int    $product_id Product ID.
     * @param string $template_id Template ID.
     */
    private static function reschedule_product_processing( $queue_id, $product_id, $template_id ) {
        self::schedule_product_processing( $queue_id, $product_id, $template_id, time() + 10 );
    }

    private static function schedule_product_processing( $queue_id, $product_id, $template_id, $when, $draft_run_token = null ) {
        $args = [ $queue_id, $product_id, $template_id ];
        if ( null !== $draft_run_token ) {
            $args[] = $draft_run_token;
        }
        as_schedule_single_action(
            $when,
            self::HOOK_PROCESS_PRODUCT,
            $args,
            'pdg_queue_' . $queue_id
        );
    }

    /**
     * Log result for a product/template
     *
     * @param int $queue_id Queue post ID
     * @param int $product_id Product ID
     * @param string $template_id Template ID
     * @param bool|null $success Whether generation succeeded, or null for a skip that preserves failures
     * @param string $message Result message
     * @param bool $skipped Whether this was skipped
     */
    private static function log_result( $queue_id, $product_id, $template_id, $success, $message, $skipped = false, $do_not_retry = false, array $kept = [] ) {
        $results = get_post_meta( $queue_id, '_pdg_results', true );
        
        if ( ! is_array( $results ) ) {
            $results = [];
        }

        $result_key = $product_id . '_' . $template_id;

        if ( true === $success ) {
            Failure_Tracker::succeeded( $product_id, $template_id );
        } elseif ( false === $success ) {
            $run_token = (string) get_post_meta( $queue_id, '_pdg_run_token', true );
            $message = Failure_Tracker::record( $product_id, $template_id, $run_token, $message, $do_not_retry );
        }
        $success = false !== $success;
        
        $results[ $result_key ] = [
            'product_id'  => $product_id,
            'template_id' => $template_id,
            'success'     => $success,
            'skipped'     => $skipped,
            'message'     => $message,
            'timestamp'   => current_time( 'timestamp' ),
        ];
        if ( $kept ) {
            $results[ $result_key ]['kept'] = $kept;
        }

        update_post_meta( $queue_id, '_pdg_results', $results );

        // Rebuild counters from the result map so duplicate callbacks do not
        // inflate progress. Final completion is handled by the reconciliation
        // action after all worker actions have settled.
        $progress = self::build_progress_from_results( $queue_id, $results );
        update_post_meta( $queue_id, '_pdg_progress', $progress );

        self::record_product_result( $queue_id, $product_id, $template_id, $success, $skipped, $message );

        if ( ! $success ) {
            self::log_failure_to_debug_log( $queue_id, $product_id, $template_id, $message );
        }

        do_action( 'product_data_generator_item_processed', $queue_id, $product_id, $template_id, $success, $message );
    }

    /**
     * Reconcile a processing queue after its product actions have settled.
     *
     * Action Scheduler workers can finish concurrently. Queue progress and
     * product states are stored as single meta values, so a lost write must
     * never leave the queue locked in the processing state forever.
     *
     * @param int $queue_id Queue post ID.
     */
    public static function reconcile_queue( $queue_id ) {
        $queue = get_post( $queue_id );

        if ( ! $queue || $queue->post_status !== 'pdg_processing' ) {
            return;
        }
        if ( self::stop_if_unpicked( $queue_id ) ) {
            return;
        }

        $work_items = get_post_meta( $queue_id, '_pdg_work_items', true );

        if ( is_array( $work_items ) && ! empty( $work_items ) ) {
            if ( ! self::has_scheduled_queue_action( self::HOOK_PROCESS_BATCH, $queue_id ) ) {
                self::schedule_next_batch( $queue_id );
            }

            return;
        }

        if ( self::has_scheduled_queue_action( self::HOOK_PROCESS_BATCH, $queue_id )
            || self::has_scheduled_queue_action( self::HOOK_PROCESS_PRODUCT, $queue_id ) ) {
            self::reschedule_queue_reconciliation( $queue_id );
            return;
        }

        self::reconcile_queue_results( $queue_id );
        self::complete_queue( $queue_id );
    }

    /**
     * Schedule one reconciliation action for a queue.
     *
     * @param int $queue_id Queue post ID.
     * @param int $delay    Seconds to wait before reconciling.
     */
    private static function schedule_queue_reconciliation( $queue_id, $delay = self::RECONCILIATION_DELAY ) {
        if ( ! function_exists( 'as_schedule_single_action' ) ) {
            return;
        }

        if ( self::has_scheduled_queue_action( self::HOOK_RECONCILE_QUEUE, $queue_id ) ) {
            return;
        }

        as_schedule_single_action(
            time() + max( 1, (int) $delay ),
            self::HOOK_RECONCILE_QUEUE,
            [ $queue_id ],
            self::get_queue_group( $queue_id ),
            true
        );
    }

    /**
     * Schedule a follow-up reconciliation from a running reconciliation
     * action. The current action counts as in progress, so it cannot use the
     * normal duplicate guard above.
     *
     * @param int $queue_id Queue post ID.
     */
    private static function reschedule_queue_reconciliation( $queue_id ) {
        if ( ! function_exists( 'as_schedule_single_action' ) ) {
            return;
        }

        as_schedule_single_action(
            time() + self::RECONCILIATION_DELAY,
            self::HOOK_RECONCILE_QUEUE,
            [ $queue_id ],
            self::get_queue_group( $queue_id )
        );
    }

    /**
     * Check for a pending or in-progress Action Scheduler action for a queue.
     *
     * @param string $hook     Action Scheduler hook.
     * @param int    $queue_id Queue post ID.
     * @return bool
     */
    private static function has_scheduled_queue_action( $hook, $queue_id ) {
        if ( ! function_exists( 'as_has_scheduled_action' ) ) {
            return false;
        }

        return as_has_scheduled_action(
            $hook,
            null,
            self::get_queue_group( $queue_id )
        );
    }

    /**
     * Rebuild queue results, per-product state, and progress after workers
     * have stopped. Missing worker results are recorded as failures so a
     * queue can be retried instead of remaining locked indefinitely.
     *
     * @param int $queue_id Queue post ID.
     */
    private static function reconcile_queue_results( $queue_id ) {
        $results = get_post_meta( $queue_id, '_pdg_results', true );
        $states  = get_post_meta( $queue_id, '_pdg_product_states', true );
        $run_token = (string) get_post_meta( $queue_id, '_pdg_run_token', true );

        if ( ! is_array( $results ) ) {
            $results = [];
        }

        if ( ! is_array( $states ) ) {
            $states = [];
        }

        $reconciled_missing = 0;

        foreach ( $states as $product_id => $state ) {
            if ( ! is_array( $state ) ) {
                continue;
            }

            $expected_templates = isset( $state['expected_templates'] ) && is_array( $state['expected_templates'] )
                ? $state['expected_templates']
                : [];

            if ( empty( $expected_templates ) ) {
                continue;
            }

            if ( ! isset( $state['template_results'] ) || ! is_array( $state['template_results'] ) ) {
                $state['template_results'] = [];
            }

            foreach ( $expected_templates as $template_id ) {
                $result_key = $product_id . '_' . $template_id;

                if ( ! isset( $results[ $result_key ] ) ) {
                    if ( isset( $state['template_results'][ $template_id ] )
                        && is_array( $state['template_results'][ $template_id ] ) ) {
                        $state_result = $state['template_results'][ $template_id ];
                        $results[ $result_key ] = [
                            'product_id'  => (int) $product_id,
                            'template_id' => $template_id,
                            'success'     => ! empty( $state_result['success'] ),
                            'skipped'     => ! empty( $state_result['skipped'] ),
                            'message'     => isset( $state_result['message'] ) ? (string) $state_result['message'] : '',
                            'timestamp'   => current_time( 'timestamp' ),
                        ];
                    } else {
                        $message = Failure_Tracker::record(
                            (int) $product_id, $template_id, $run_token,
                            __( 'Queue worker finished without recording a result.', 'product-data-generator' )
                        );
                        $results[ $result_key ] = [
                            'product_id'  => (int) $product_id,
                            'template_id' => $template_id,
                            'success'     => false,
                            'skipped'     => false,
                            'message'     => $message,
                            'timestamp'   => current_time( 'timestamp' ),
                        ];
                        $reconciled_missing++;
                    }
                }

                $result = $results[ $result_key ];
                $state['template_results'][ $template_id ] = [
                    'success' => ! empty( $result['success'] ),
                    'skipped' => ! empty( $result['skipped'] ),
                    'message' => isset( $result['message'] ) ? (string) $result['message'] : '',
                ];
            }

            $states[ $product_id ] = $state;
        }

        update_post_meta( $queue_id, '_pdg_results', $results );
        update_post_meta( $queue_id, '_pdg_product_states', $states );

        foreach ( array_keys( $states ) as $product_id ) {
            self::maybe_finalize_product( $queue_id, $product_id );
        }

        $progress = self::build_progress_from_results( $queue_id, $results );
        $processed = $progress['completed'] + $progress['failed'] + $progress['skipped'];

        if ( $processed < $progress['total'] ) {
            $unaccounted = $progress['total'] - $processed;
            $progress['failed'] += $unaccounted;
            $reconciled_missing += $unaccounted;
        }

        $progress['current_product_id'] = null;

        if ( $reconciled_missing > 0 ) {
            $progress['reconciled_missing'] = $reconciled_missing;
        }

        update_post_meta( $queue_id, '_pdg_progress', $progress );
    }

    /**
     * Calculate queue counters from the result records.
     *
     * @param int   $queue_id Queue post ID.
     * @param array $results  Queue result records.
     * @return array
     */
    private static function build_progress_from_results( $queue_id, array $results ) {
        $progress = get_post_meta( $queue_id, '_pdg_progress', true );

        if ( ! is_array( $progress ) ) {
            $progress = [];
        }

        $completed = 0;
        $failed    = 0;
        $skipped   = 0;

        foreach ( $results as $result ) {
            if ( ! is_array( $result ) ) {
                continue;
            }

            if ( ! empty( $result['skipped'] ) ) {
                $skipped++;
            } elseif ( ! empty( $result['success'] ) ) {
                $completed++;
            } else {
                $failed++;
            }
        }

        $progress['completed'] = $completed;
        $progress['failed']    = $failed;
        $progress['skipped']   = $skipped;

        return $progress;
    }

    /**
     * Get the Action Scheduler group for a queue's worker actions.
     *
     * @param int $queue_id Queue post ID.
     * @return string
     */
    private static function get_queue_group( $queue_id ) {
        return 'pdg_queue_' . $queue_id;
    }

    /**
     * Log queue item failures to the WordPress debug log.
     *
     * @param int    $queue_id Queue post ID.
     * @param int    $product_id Product ID.
     * @param string $template_id Template ID.
     * @param string $message Failure message.
     */
    private static function log_failure_to_debug_log( $queue_id, $product_id, $template_id, $message ) {
        $queue = get_post( $queue_id );
        $product = wc_get_product( $product_id );

        error_log( sprintf(
            '[Product Data Generator] Queue item failed | Queue #%d - %s | Product #%d - %s | Template: %s | Message: %s',
            $queue_id,
            $queue ? $queue->post_title : 'Unknown Queue',
            $product_id,
            $product ? $product->get_name() : 'Unknown Product',
            $template_id,
            $message
        ) );
    }

    /**
     * Complete queue processing
     *
     * @param int $queue_id Queue post ID
     */
    private static function complete_queue( $queue_id ) {
        $progress = get_post_meta( $queue_id, '_pdg_progress', true );
        $progress['completed_at'] = current_time( 'timestamp' );
        update_post_meta( $queue_id, '_pdg_progress', $progress );

        // Make failures visible and, more importantly, release the processing
        // lock so a recurring queue can attempt a later run.
        $failed = isset( $progress['failed'] ) ? $progress['failed'] : 0;
        $status = $failed > 0 ? 'pdg_failed' : 'pdg_completed';

        wp_update_post( [
            'ID'          => $queue_id,
            'post_status' => $status,
        ] );

        do_action( 'product_data_generator_queue_completed', $queue_id, $progress );
    }

    /**
     * Build per-product state records for the queue.
     *
     * @param array $work_items Queue work items.
     * @return array
     */
    private static function build_product_states( $work_items ) {
        $product_states = [];

        foreach ( $work_items as $item ) {
            $product_id = isset( $item['product_id'] ) ? (int) $item['product_id'] : 0;
            $template_id = isset( $item['template_id'] ) ? (string) $item['template_id'] : '';

            if ( ! $product_id || '' === $template_id ) {
                continue;
            }

            if ( ! isset( $product_states[ $product_id ] ) ) {
                $product_states[ $product_id ] = self::create_product_state();
            }

            if ( ! in_array( $template_id, $product_states[ $product_id ]['expected_templates'], true ) ) {
                $product_states[ $product_id ]['expected_templates'][] = $template_id;
            }
        }

        return $product_states;
    }

    /**
     * Create a default product state record.
     *
     * @return array
     */
    private static function create_product_state() {
        return [
            'expected_templates'  => [],
            'template_results'    => [],
            'pre_tasks_ran'       => false,
            'pre_task_failed'     => false,
            'pre_task_message'    => '',
            'post_actions_applied' => false,
            'post_action_failed'  => false,
            'post_action_message' => '',
            'finalized'           => false,
        ];
    }

    /**
     * Get a product state record for a queue.
     *
     * @param int $queue_id Queue post ID.
     * @param int $product_id Product ID.
     * @return array
     */
    private static function get_product_state( $queue_id, $product_id ) {
        $states = get_post_meta( $queue_id, '_pdg_product_states', true );

        if ( ! is_array( $states ) ) {
            return self::create_product_state();
        }

        return isset( $states[ $product_id ] ) && is_array( $states[ $product_id ] )
            ? wp_parse_args( $states[ $product_id ], self::create_product_state() )
            : self::create_product_state();
    }

    /**
     * Save a product state record for a queue.
     *
     * @param int   $queue_id Queue post ID.
     * @param int   $product_id Product ID.
     * @param array $state Product state.
     */
    private static function save_product_state( $queue_id, $product_id, array $state ) {
        $states = get_post_meta( $queue_id, '_pdg_product_states', true );

        if ( ! is_array( $states ) ) {
            $states = [];
        }

        $states[ $product_id ] = $state;

        update_post_meta( $queue_id, '_pdg_product_states', $states );
    }

    /**
     * Run pre-generation tasks for a product.
     *
     * @param int   $product_id Product ID.
     * @param array $task_options Queue task options.
     * @param int   $queue_id Queue post ID.
     * @return true|\WP_Error
     */
    private static function run_pre_generation_tasks( $product_id, $task_options, $queue_id ) {
        try {
            if ( ! empty( $task_options['fetch_data'] ) ) {
                do_action( 'pdg_queue_fetch_data', $product_id, $task_options, $queue_id );
            }

            if ( ! empty( $task_options['replace_image'] ) ) {
                do_action( 'pdg_queue_replace_image', $product_id, $task_options, $queue_id );
            }
        } catch ( \Throwable $throwable ) {
            // A pre-task marks a definite failure with a pdg_do_not_retry() method, so it needs no PDG class.
            $do_not_retry = is_callable( [ $throwable, 'pdg_do_not_retry' ] ) && $throwable->pdg_do_not_retry();
            return new \WP_Error( 'pre_processing_failed', $throwable->getMessage(), $do_not_retry );
        }

        return true;
    }

    /**
     * Record a template result against the owning product.
     *
     * @param int    $queue_id Queue post ID.
     * @param int    $product_id Product ID.
     * @param string $template_id Template ID.
     * @param bool   $success Whether the template succeeded.
     * @param bool   $skipped Whether the template was skipped.
     * @param string $message Result message.
     */
    private static function record_product_result( $queue_id, $product_id, $template_id, $success, $skipped, $message ) {
        $state = self::get_product_state( $queue_id, $product_id );

        if ( ! in_array( $template_id, $state['expected_templates'], true ) ) {
            $state['expected_templates'][] = $template_id;
        }

        $state['template_results'][ $template_id ] = [
            'success' => (bool) $success,
            'skipped' => (bool) $skipped,
            'message' => (string) $message,
        ];

        self::save_product_state( $queue_id, $product_id, $state );
        self::maybe_finalize_product( $queue_id, $product_id );
    }

    /**
     * Finalize product processing once all expected templates are accounted for.
     *
     * @param int $queue_id Queue post ID.
     * @param int $product_id Product ID.
     */
    private static function maybe_finalize_product( $queue_id, $product_id ) {
        $state = self::get_product_state( $queue_id, $product_id );

        if ( ! empty( $state['finalized'] ) || empty( $state['expected_templates'] ) ) {
            return;
        }

        foreach ( $state['expected_templates'] as $template_id ) {
            if ( ! isset( $state['template_results'][ $template_id ] ) ) {
                return;
            }
        }

        $has_failure = ! empty( $state['pre_task_failed'] );
        $successful_items = 0;

        foreach ( $state['template_results'] as $result ) {
            if ( ! empty( $result['skipped'] ) ) {
                continue;
            }

            if ( empty( $result['success'] ) ) {
                $has_failure = true;
            } else {
                $successful_items++;
            }
        }

        if ( ! $has_failure && $successful_items > 0 ) {
            $post_action_result = self::apply_post_actions( $queue_id, $product_id );

            if ( is_wp_error( $post_action_result ) ) {
                $state['post_action_failed'] = true;
                $state['post_action_message'] = $post_action_result->get_error_message();
            } else {
                $state['post_actions_applied'] = true;
            }
        }

        $state['finalized'] = true;
        self::save_product_state( $queue_id, $product_id, $state );
    }

    /**
     * Run configured post-queue actions for a product.
     *
     * @param int $queue_id Queue post ID.
     * @param int $product_id Product ID.
     * @return true|\WP_Error
     */
    private static function apply_post_actions( $queue_id, $product_id ) {
        if ( self::is_draft_run( $queue_id ) ) {
            return true;
        }

        $post_actions = get_post_meta( $queue_id, '_pdg_post_actions', true );

        if ( ! is_array( $post_actions ) ) {
            return true;
        }

        $change_status = isset( $post_actions['change_post_status'] ) && is_array( $post_actions['change_post_status'] )
            ? $post_actions['change_post_status']
            : [];

        if ( empty( $change_status['enabled'] ) ) {
            return true;
        }

        // Do not publish a product while one of this queue's templates is still failing.
        $templates = array_keys( array_filter( (array) get_post_meta( $queue_id, '_pdg_template_config', true ), function( $config ) {
            return ! empty( $config['enabled'] );
        } ) );
        if ( Failure_Tracker::has_failures( $product_id, $templates ) ) {
            return true;
        }

        /**
         * Filters whether the queue's post actions run for a product.
         *
         * @param bool  $apply Whether to run them.
         * @param int   $product_id Product ID.
         * @param int   $queue_id Queue post ID.
         * @param array $post_actions Configured post actions.
         */
        if ( ! apply_filters( 'product_data_generator_queue_apply_post_actions', true, $product_id, $queue_id, $post_actions ) ) {
            return true;
        }

        $target_status = ! empty( $change_status['status'] ) ? sanitize_key( $change_status['status'] ) : 'publish';

        if ( ! get_post_status_object( $target_status ) ) {
            return new \WP_Error( 'invalid_post_action_status', __( 'Configured post status is invalid.', 'product-data-generator' ) );
        }

        if ( get_post_status( $product_id ) === $target_status ) {
            return true;
        }

        // Publishing from cron must not filter the product's own text.
        $result = Product_Fields::update_post( $product_id, [ 'post_status' => $target_status ] );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        /**
         * Fires after post-queue actions have run successfully for a product.
         *
         * @param int $queue_id Queue post ID.
         * @param int $product_id Product ID.
         * @param array $post_actions Configured post actions.
         */
        do_action( 'product_data_generator_queue_post_actions_completed', $queue_id, $product_id, $post_actions );

        return true;
    }
}
