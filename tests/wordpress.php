<?php
/**
 * Integration checks against real WordPress, WooCommerce, Action Scheduler,
 * and the official Anthropic provider. HTTP responses are offline fixtures.
 * Run: PDG_TEST_MODE=success wp --path=/disposable/site eval-file tests/wordpress.php
 */
if ( ! defined( 'PDG_COMPAT_TEST' ) || true !== PDG_COMPAT_TEST || 'local' !== wp_get_environment_type() || ! isset( $GLOBALS['pdg_test_mode'] ) ) {
    throw new RuntimeException( 'Use only the disposable local compatibility site with the provider fixture.' );
}

use ProductDataGenerator\AI_Generator;
use ProductDataGenerator\Queue\Queue_Processor;

global $pdg_checks, $pdg_test_queues;
$pdg_checks = 0;
function pdg_check( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( 'FAIL: ' . $message );
    }
    ++$GLOBALS['pdg_checks'];
}
function pdg_provider_posts() {
    return array_values( array_filter( $GLOBALS['pdg_test_requests'], function( $request ) {
        return false !== strpos( $request['url'], '/messages' );
    } ) );
}
function pdg_new_queue( $product_id, $templates ) {
    $id = wp_insert_post( [ 'post_type' => 'pdg_queue', 'post_status' => 'pdg_pending', 'post_title' => 'PDG compatibility fixture' ] );
    update_post_meta( $id, '_pdg_product_picks', [ 'ids' => [ $product_id ] ] );
    $config = [];
    foreach ( $templates as $template ) {
        $config[ $template ] = [ 'enabled' => true, 'skip_if_generated' => false, 'temperature' => 4 ];
    }
    update_post_meta( $id, '_pdg_template_config', $config );
    // The fixture product already has text; bulk.php covers leaving it alone.
    update_post_meta( $id, '_pdg_replace_text', 1 );
    update_post_meta( $id, '_pdg_task_options', [ 'fetch_data' => false, 'replace_image' => false, 'generate_content' => true ] );
    $GLOBALS['pdg_test_queues'][] = $id;
    return $id;
}
function pdg_run_queue( $queue_id ) {
    $group = 'pdg_queue_' . $queue_id;
    // Execute real stored Action Scheduler actions, including callbacks and completion status.
    for ( $round = 0; $round < 10; ++$round ) {
        $ids = as_get_scheduled_actions( [ 'group' => $group, 'status' => 'pending', 'per_page' => 50 ], 'ids' );
        if ( empty( $ids ) ) {
            break;
        }
        foreach ( $ids as $action_id ) {
            $store = ActionScheduler::store();
            $action = $store->fetch_action( $action_id );
            $store->log_execution( $action_id );
            try {
                $action->execute();
                $store->mark_complete( $action_id );
            } catch ( Throwable $e ) {
                $store->mark_failure( $action_id );
                throw $e;
            }
        }
    }
    pdg_check( ! as_has_scheduled_action( Queue_Processor::HOOK_PROCESS_PRODUCT, null, $group ), 'Queue workers settle.' );
    Queue_Processor::reconcile_queue( $queue_id );
}

$mode = $GLOBALS['pdg_test_mode'];
// An unrecognised preference leaves the requested token limit alone.
$floor = 'unavailable-preference' === $mode ? 0 : 4000;
$is_success = in_array( $mode, [ 'success', 'unavailable-preference' ], true );
pdg_check( version_compare( get_bloginfo( 'version' ), '7.0', '>=' ), 'Tests use WordPress 7.0 or newer.' );
pdg_check( defined( 'PRODUCT_DATA_GENERATOR_VERSION' ), 'Plugin bootstrapped.' );
pdg_check( function_exists( 'wp_ai_client_prompt' ) && class_exists( 'WP_AI_Client_HTTP_Client' ), 'Core HTTP adapter declaration loads.' );
$request_parameter = ( new ReflectionMethod( 'WP_AI_Client_HTTP_Client', 'sendRequestWithOptions' ) )->getParameters()[0];
pdg_check( 0 === strpos( (string) $request_parameter->getType(), 'WordPress\\AiClientDependencies\\' ), 'HTTP adapter uses scoped interfaces.' );

wp_set_current_user( 1 );
$product = new WC_Product_Simple();
$product->set_name( 'Disposable PDG book' );
$product->set_status( 'publish' );
$product->set_description( 'Original description' );
$product->set_short_description( 'Original excerpt' );
$product_id = $product->save();
$pdg_test_queues = [];
$before = [ 'existing_template' => 1234 ];
update_post_meta( $product_id, '_pdg_generations', $before );
$events = [];
foreach ( [ 'before_generate', 'after_generate', 'before_save', 'after_save', 'content_generated', 'item_processed', 'queue_completed' ] as $event ) {
    add_action( 'product_data_generator_' . $event, function( ...$args ) use ( &$events, $event ) {
        $events[ $event ][] = $args;
    }, 99, 6 );
}
$contexts = [];
add_filter( 'product_data_generator_model_preferences', function( $preferences, $context ) use ( &$contexts ) {
    $contexts[] = $context;
    return $preferences;
}, 99, 2 );
$temperature_contexts = [];
add_filter( 'product_data_generator_send_temperature', function( $send, $temperature, $context ) use ( &$temperature_contexts ) {
    $temperature_contexts[] = [ $temperature, $context ];
    return $send;
}, 99, 3 );

try {
    $params_filter = function( $params, $generator ) use ( $product_id ) {
        pdg_check( $product_id === $generator->get_product()->get_id(), 'AI parameter filter receives generator.' );
        $params['messages'][1]['content'] = 'Filtered user prompt';
        $params['max_tokens'] = 777;
        return $params;
    };
    add_filter( 'product_data_generator_ai_params', $params_filter, 10, 2 );
    $result = ProductDataGenerator\generate_product_content( $product_id, 'product_description', [ 'auto_save' => true ] );
    remove_filter( 'product_data_generator_ai_params', $params_filter );
    pdg_check( [ 'source' => 'generator', 'template_id' => 'product_description', 'product_id' => $product_id ] === $contexts[0], 'Helper retains original context.' );
    if ( $is_success ) {
        pdg_check( [ 'content', 'raw_content', 'metadata' ] === array_keys( $result ), 'Helper result shape preserved.' );
        pdg_check( [ 'template_id', 'product_id', 'generated_at' ] === array_keys( $result['metadata'] ), 'Metadata shape preserved.' );
        pdg_check( wc_get_product( $product_id )->get_description() === $result['content'], 'Helper auto-save writes description.' );
        $posts = pdg_provider_posts();
        pdg_check( max( 777, $floor ) === $posts[0]['body']['max_tokens'], 'Filtered token limit reaches provider, raised for Claude 5.' );
        pdg_check( 'success' !== $mode || 'claude-sonnet-6' === $posts[0]['body']['model'], 'Without a preference the newest Sonnet is used.' );
        pdg_check( 'Filtered user prompt' === $posts[0]['body']['messages'][0]['content'][0]['text'], 'Filtered messages reach provider.' );
        pdg_check( ! isset( $posts[0]['body']['temperature'] ), 'Default temperature omitted on wire.' );
        pdg_check( ! empty( $events['before_generate'] ) && ! empty( $events['after_generate'] ) && ! empty( $events['before_save'] ) && ! empty( $events['after_save'] ), 'Generation/save actions fire.' );
    } else {
        pdg_check( is_wp_error( $result ), 'Helper returns WP_Error for ' . $mode );
        pdg_check( 'Original description' === wc_get_product( $product_id )->get_description(), 'Failure leaves content unchanged.' );
        pdg_check( empty( $events['after_generate'] ) && empty( $events['after_save'] ), 'Failure emits no success/save hooks.' );
        pdg_check( '' !== $result->get_error_message(), 'Error is actionable.' );
        if ( 'generation-401' === $mode ) {
            pdg_check( 'prompt_client_error' === $result->get_error_code() && 401 === $result->get_error_data()['status'], 'Core credential error code/status preserved.' );
            pdg_check( isset( $result->get_error_data()['exception_class'] ), 'Core error data retained.' );
        } elseif ( 'generation-500' === $mode ) {
            pdg_check( 'prompt_upstream_server_error' === $result->get_error_code() && 500 === $result->get_error_data()['status'], 'Core upstream error preserved.' );
        } else {
            pdg_check( 'pdg_ai_text_generation_unsupported' === $result->get_error_code(), 'Unsupported provider/credential configuration bounded.' );
        }
    }
    pdg_check( $before === get_post_meta( $product_id, '_pdg_generations', true ), 'Helper retains existing timestamp behavior.' );

    $request = new WP_REST_Request( 'POST', '/product-data-generator/v1/generate/' . $product_id );
    $request->set_param( 'template', 'product_short_description' );
    $request->set_param( 'auto_save', true );
    $response = rest_do_request( $request );
    if ( $is_success ) {
        pdg_check( 200 === $response->get_status() && isset( $response->get_data()['raw_content'] ), 'REST response shape preserved.' );
        pdg_check( $response->get_data()['content'] === wc_get_product( $product_id )->get_short_description(), 'REST auto-save writes excerpt.' );
    } else {
        pdg_check( $response->get_status() >= 400 && isset( $response->get_data()['code'] ), 'REST surfaces failure with its code.' );
        pdg_check( 'Original excerpt' === wc_get_product( $product_id )->get_short_description(), 'Failed REST leaves product unchanged.' );
    }
    wp_set_current_user( 0 );
    pdg_check( rest_do_request( $request )->get_status() >= 400, 'REST permission check preserved.' );
    wp_set_current_user( 1 );

    if ( $is_success ) {
        // Test existing metadata field mapping and output filtering through the real generator.
        $decorate = function( $result ) { $result['content'] = 'Filtered saved content'; return $result; };
        add_filter( 'product_data_generator_generated_content', $decorate );
        $mapped = ProductDataGenerator\generate_product_content( $product_id, 'product_description', [ 'auto_save' => true, 'field_mapping' => [ '_pdg_fixture_meta' => 'custom_meta' ] ] );
        remove_filter( 'product_data_generator_generated_content', $decorate );
        pdg_check( 'Filtered saved content' === get_post_meta( $product_id, '_pdg_fixture_meta', true ), 'Filtered content saves through custom field mapping.' );

        $opt_in = function() { return true; };
        $haiku = function() { return [ [ 'anthropic', 'claude-haiku-4-5-20251001' ] ]; };
        add_filter( 'product_data_generator_send_temperature', $opt_in );
        add_filter( 'product_data_generator_model_preferences', $haiku );
        $result = ProductDataGenerator\generate_product_content( $product_id, 'product_short_description', [ 'ai_settings' => [ 'temperature' => 0.4, 'max_tokens' => 200 ] ] );
        remove_filter( 'product_data_generator_send_temperature', $opt_in );
        remove_filter( 'product_data_generator_model_preferences', $haiku );
        $posts = pdg_provider_posts();
        $last = end( $posts );
        pdg_check( ! is_wp_error( $result ) && 0.4 === $last['body']['temperature'], 'Explicit temperature opt-in reaches compatible model.' );
        pdg_check( 'claude-haiku-4-5-20251001' === $last['body']['model'], 'Model preference reaches official provider.' );
        pdg_check( 200 === $last['body']['max_tokens'], 'Older model keeps the requested token limit.' );

        add_filter( 'product_data_generator_send_temperature', $opt_in );
        ProductDataGenerator\generate_product_content( $product_id, 'product_short_description', [ 'ai_settings' => [ 'temperature' => 0.4, 'max_tokens' => 200 ] ] );
        remove_filter( 'product_data_generator_send_temperature', $opt_in );
        $posts = pdg_provider_posts();
        $last = end( $posts );
        pdg_check( 'success' !== $mode || ( 'claude-sonnet-6' === $last['body']['model'] && ! isset( $last['body']['temperature'] ) ), 'Temperature opt-in does not fall back from an auto-selected Claude 5+ model.' );

        // Known limitation: an unavailable first preference hides the Claude 5 model that follows it.
        $retired_first = function() { return [ [ 'anthropic', 'claude-retired' ], [ 'anthropic', 'claude-sonnet-5-6' ] ]; };
        add_filter( 'product_data_generator_model_preferences', $retired_first );
        foreach ( [ false, true ] as $send ) {
            if ( $send ) {
                add_filter( 'product_data_generator_send_temperature', $opt_in );
            }
            ProductDataGenerator\generate_product_content( $product_id, 'product_short_description', [ 'ai_settings' => [ 'temperature' => 0.4, 'max_tokens' => 200 ] ] );
            remove_filter( 'product_data_generator_send_temperature', $opt_in );
            $posts = pdg_provider_posts();
            $last = end( $posts );
            pdg_check( 200 === $last['body']['max_tokens'], 'Unavailable first preference keeps the requested limit.' );
            pdg_check( ( $send ? 'claude-haiku-4-5-20251001' : 'claude-sonnet-5-6' ) === $last['body']['model'], 'Unavailable first preference: effective model.' );
        }
        remove_filter( 'product_data_generator_model_preferences', $retired_first );
    }

    // Yoast's marker activates the plugin's existing SEO metadata save behavior.
    if ( ! class_exists( 'WPSEO_Meta' ) ) {
        class WPSEO_Meta {}
    }
    $templates = [ 'product_description', 'product_short_description', 'product_seo' ];
    $queue_id = pdg_new_queue( $product_id, $templates );
    $preview = Queue_Processor::preview_queue( $queue_id );
    pdg_check( 3 === $preview['total_generations'], 'Queue preview includes each built-in template.' );
    pdg_check( true === Queue_Processor::start_queue( $queue_id ), 'Queue starts through existing workflow.' );
    pdg_run_queue( $queue_id );
    $results = get_post_meta( $queue_id, '_pdg_results', true );
    pdg_check( 3 === count( $results ), 'Every template records a queue outcome.' );
    foreach ( $results as $outcome ) {
        pdg_check( $is_success === $outcome['success'], 'Queue success flag matches actual generation.' );
        pdg_check( [ 'product_id', 'template_id', 'success', 'skipped', 'message', 'timestamp' ] === array_keys( $outcome ), 'Queue result shape preserved.' );
    }
    pdg_check( ( $is_success ? 'pdg_completed' : 'pdg_failed' ) === get_post_status( $queue_id ), 'Reconciliation finalizes success/failure without wedging.' );
    $timestamps = get_post_meta( $product_id, '_pdg_generations', true );
    if ( $is_success ) {
        foreach ( $templates as $template ) {
            pdg_check( isset( $timestamps[ $template ] ), 'Queue success records ' . $template . ' timestamp.' );
        }
        pdg_check( 1234 === $timestamps['existing_template'], 'Unrelated generation metadata preserved.' );
        pdg_check( 'Fixture title' === get_post_meta( $product_id, '_yoast_wpseo_title', true ), 'SEO title metadata saved.' );
        pdg_check( 'Fixture description' === get_post_meta( $product_id, '_yoast_wpseo_metadesc', true ), 'SEO description metadata saved.' );
        pdg_check( 'fixture book' === get_post_meta( $product_id, '_yoast_wpseo_focuskw', true ), 'SEO keyword metadata saved.' );
        $posts = pdg_provider_posts();
        foreach ( array_slice( $posts, -3 ) as $post ) {
            pdg_check( max( 2000, $floor ) === $post['body']['max_tokens'] && ! isset( $post['body']['temperature'] ), 'Queue token limit and default temperature reach provider.' );
            pdg_check( 'pdg-model-that-does-not-exist' !== $post['body']['model'], 'Core selects an available model when preferences are unavailable.' );
        }
    } else {
        pdg_check( $before === $timestamps, 'Failed queue never changes generation timestamps.' );
        pdg_check( empty( $events['content_generated'] ), 'Failed queue never runs product saves.' );
        pdg_check( is_wp_error( Queue_Processor::start_queue( $queue_id ) ), 'Just-failed work waits before its next try.' );
        do_action( 'product_data_generator_clear_failures', $product_id );
        pdg_check( true === Queue_Processor::start_queue( $queue_id ), 'Failed queue can be restarted.' );
        pdg_run_queue( $queue_id );
        pdg_check( 'pdg_failed' === get_post_status( $queue_id ), 'Retry stays bounded and reconciles.' );
    }
    $queue_contexts = array_values( array_filter( $contexts, function( $context ) { return 'queue' === $context['source']; } ) );
    pdg_check( [ 'source' => 'queue', 'queue_id' => $queue_id, 'template_id' => 'product_description', 'product_id' => $product_id ] === $queue_contexts[0], 'Queue retains original filter context.' );
    $queue_temperature = array_values( array_filter( $temperature_contexts, function( $entry ) { return 'queue' === $entry[1]['source']; } ) );
    pdg_check( 2.0 === (float) $queue_temperature[0][0], 'Queue temperature remains clamped.' );
    $progress = get_post_meta( $queue_id, '_pdg_progress', true );
    Queue_Processor::reconcile_queue( $queue_id );
    pdg_check( $progress === get_post_meta( $queue_id, '_pdg_progress', true ), 'Repeated reconciliation is idempotent.' );

    // An interrupted worker must become a failed result, never a phantom success.
    do_action( 'product_data_generator_clear_failures', $product_id );
    $lost_id = pdg_new_queue( $product_id, [ 'product_description' ] );
    pdg_check( true === Queue_Processor::start_queue( $lost_id ), 'Recovery fixture starts.' );
    update_post_meta( $lost_id, '_pdg_work_items', [] );
    foreach ( [ Queue_Processor::HOOK_PROCESS_BATCH, Queue_Processor::HOOK_PROCESS_PRODUCT, Queue_Processor::HOOK_RECONCILE_QUEUE ] as $hook ) {
        as_unschedule_all_actions( $hook, null, 'pdg_queue_' . $lost_id );
    }
    Queue_Processor::reconcile_queue( $lost_id );
    pdg_check( 'pdg_failed' === get_post_status( $lost_id ), 'Missing worker result reconciles to failed queue.' );
    pdg_check( false === get_post_meta( $lost_id, '_pdg_results', true )[ $product_id . '_product_description' ]['success'], 'Missing worker cannot become successful.' );

    WP_CLI::success( $mode . ': ' . $GLOBALS['pdg_checks'] . ' assertions; provider requests=' . count( pdg_provider_posts() ) );
} finally {
    foreach ( $pdg_test_queues as $id ) {
        foreach ( [ Queue_Processor::HOOK_PROCESS_BATCH, Queue_Processor::HOOK_PROCESS_PRODUCT, Queue_Processor::HOOK_RECONCILE_QUEUE ] as $hook ) {
            as_unschedule_all_actions( $hook, null, 'pdg_queue_' . $id );
        }
        wp_delete_post( $id, true );
    }
    wp_delete_post( $product_id, true );
}
