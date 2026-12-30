<?php
/**
 * Bulk runs keep existing text, can be undone, and report results truthfully.
 * Run: PDG_TEST_MODE=success wp --path=/disposable/site eval-file tests/bulk.php
 */
if ( ! defined( 'PDG_COMPAT_TEST' ) || ! PDG_COMPAT_TEST || 'local' !== wp_get_environment_type() || ! isset( $GLOBALS['pdg_test_mode'] ) ) {
    throw new RuntimeException( 'Use the disposable site described in tests/README.md.' );
}

use ProductDataGenerator\Queue\Queue_Admin;
use ProductDataGenerator\Queue\Queue_Processor;
use ProductDataGenerator\Template_Registry;
use ProductDataGenerator\Text_History;

// The Yoast metadata branch, as in wordpress.php.
if ( ! class_exists( 'WPSEO_Meta' ) && ! defined( 'RANK_MATH_VERSION' ) ) {
    class WPSEO_Meta {}
}

function bulk_check( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( 'FAIL: ' . $message );
    }
    $GLOBALS['pdg_bulk_checks'] = ( $GLOBALS['pdg_bulk_checks'] ?? 0 ) + 1;
}
function bulk_product( $name, $description = '', $excerpt = '' ) {
    $product = new WC_Product_Simple();
    $product->set_name( $name );
    $product->set_status( 'draft' );
    $product->set_description( $description );
    $product->set_short_description( $excerpt );
    $id = $product->save();
    $GLOBALS['pdg_bulk_posts'][] = $id;
    return $id;
}
function bulk_queue( array $products, array $templates = [ 'product_description' ], array $meta = [] ) {
    $id = wp_insert_post( [ 'post_type' => 'pdg_queue', 'post_status' => 'pdg_pending', 'post_title' => 'PDG bulk fixture' ] );
    update_post_meta( $id, '_pdg_product_picks', [ 'statuses' => [ 'publish', 'draft' ], 'ids' => $products ] );
    update_post_meta( $id, '_pdg_template_config', array_fill_keys( $templates, [ 'enabled' => true, 'skip_if_generated' => false ] ) );
    update_post_meta( $id, '_pdg_task_options', [ 'generate_content' => true ] );
    update_post_meta( $id, '_pdg_post_actions', [ 'change_post_status' => [ 'enabled' => true, 'status' => 'publish' ] ] );
    foreach ( $meta as $key => $value ) {
        update_post_meta( $id, $key, $value );
    }
    $GLOBALS['pdg_bulk_posts'][] = $id;
    return $id;
}
/** Execute a started queue's stored actions, as cron would: with nobody signed in. */
function bulk_drain( $queue_id ) {
    $user = get_current_user_id();
    wp_set_current_user( 0 );
    $store = ActionScheduler::store();
    for ( $round = 0; $round < 10; ++$round ) {
        foreach ( as_get_scheduled_actions( [ 'group' => 'pdg_queue_' . $queue_id, 'status' => 'pending', 'per_page' => 50 ], 'ids' ) as $action_id ) {
            $action = $store->fetch_action( $action_id );
            $store->log_execution( $action_id );
            $action->execute();
            $store->mark_complete( $action_id );
        }
    }
    Queue_Processor::reconcile_queue( $queue_id );
    wp_set_current_user( $user );
}
function bulk_run( $queue_id ) {
    $started = Queue_Processor::start_queue( $queue_id );
    if ( is_wp_error( $started ) ) {
        return $started;
    }
    bulk_drain( $queue_id );
    return true;
}
function bulk_field( $id, $column = 'post_content' ) {
    clean_post_cache( $id );
    return (string) get_post_field( $column, $id, 'raw' );
}
function bulk_progress( $queue_id ) {
    return get_post_meta( $queue_id, '_pdg_progress', true );
}
function bulk_token( $queue_id ) {
    return get_post_meta( $queue_id, '_pdg_run_token', true );
}
function bulk_generated( $id ) {
    return (array) get_post_meta( $id, '_pdg_generations', true );
}
function bulk_box( $queue_id ) {
    ob_start();
    Queue_Admin::render_progress_metabox( get_post( $queue_id ) );
    return ob_get_clean();
}
/** Replace the fake provider's text answer. */
function bulk_answer( $text ) {
    $GLOBALS['pdg_bulk_answer'] = $text;
}
add_filter( 'pre_http_request', function( $response, $args, $url ) {
    if ( isset( $GLOBALS['pdg_bulk_answer'] ) && false !== strpos( $url, '/messages' ) && is_array( $response ) ) {
        $body = json_decode( $response['body'], true );
        $body['content'][0]['text'] = $GLOBALS['pdg_bulk_answer'];
        $response['body'] = wp_json_encode( $body );
    }
    return $response;
}, 20, 3 );

wp_set_current_user( 1 );
$GLOBALS['pdg_bulk_posts'] = [];
$hand = '<p>Hand written.</p><iframe src="https://example.invalid/video"></iframe>';

try {
    // Journey 6: empty fields only, real counts, named kept text, Undo.
    bulk_answer( 'Generated text' );
    $first = bulk_product( 'Empty one' );
    $second = bulk_product( 'Empty two', "<p>&nbsp;</p>\n" );
    wp_set_current_user( 1 );
    $written = bulk_product( 'Hand written' );
    kses_remove_filters();
    wp_update_post( wp_slash( [ 'ID' => $written, 'post_content' => $hand ] ) );
    kses_init();
    $queue = bulk_queue( [ $first, $second, $written ] );

    $preview = Queue_Processor::preview_queue( $queue );
    $confirm = $preview['confirm'];
    bulk_check( 2 === $confirm['products'] && 2 === $confirm['fill_fields'], 'Confirmation counts what will be filled.' );
    bulk_check( 1 === $confirm['kept_products'] && 1 === $confirm['kept_fields'], 'Confirmation counts what keeps its text.' );
    $text = implode( ' ', $confirm['lines'] );
    bulk_check( false !== strpos( $text, 'custom steps' ) && false !== strpos( $text, 'images' ), 'Confirmation says custom steps and images are not undone.' );

    bulk_run( $queue );
    bulk_check( 'Generated text' === trim( wp_strip_all_tags( bulk_field( $first ) ) ) && 'Generated text' === trim( wp_strip_all_tags( bulk_field( $second ) ) ), 'Empty fields are filled.' );
    bulk_check( bulk_field( $written ) === $hand, 'Hand-written text is untouched.' );
    bulk_check( 'publish' === get_post_status( $first ) && 'draft' === get_post_status( $written ), 'A product with every step skipped stays unpublished.' );
    bulk_check( ! isset( bulk_generated( $written )['product_description'] ), 'Kept text is not marked generated.' );
    $box = bulk_box( $queue );
    bulk_check( false !== strpos( $box, 'Hand written' ) && false !== strpos( $box, 'Description' ), 'Results name the field that kept its text.' );

    wp_update_post( [ 'ID' => $second, 'post_content' => 'Edited afterwards' ] );
    $undo = Text_History::undo( $queue, bulk_token( $queue ) );
    bulk_check( '' === bulk_field( $first ) && 1 === $undo['restored'], 'Undo restores the previous text.' );
    bulk_check( 'Edited afterwards' === bulk_field( $second ), 'Undo leaves a later edit alone.' );
    bulk_check( 1 === count( $undo['left'] ) && 'Empty two' === $undo['left'][0]['name'] && 'Description' === $undo['left'][0]['field'], 'Undo names what it left.' );
    bulk_check( ! isset( bulk_generated( $first )['product_description'] ), 'An undone field can be generated again.' );
    bulk_check( 0 === Text_History::undo( $queue, bulk_token( $queue ) )['restored'], 'A run is undone once.' );

    // Text added while the model is answering wins.
    $late = bulk_product( 'Typed during generation' );
    $type = function( $messages ) use ( $late ) {
        wp_update_post( [ 'ID' => $late, 'post_content' => 'Typed meanwhile' ] );
        return $messages;
    };
    add_filter( 'product_data_generator_messages', $type );
    $queue = bulk_queue( [ $late ] );
    bulk_run( $queue );
    remove_filter( 'product_data_generator_messages', $type );
    bulk_check( 'Typed meanwhile' === bulk_field( $late ) && 'draft' === get_post_status( $late ), 'Emptiness is checked again just before writing.' );
    bulk_check( 1 === bulk_progress( $queue )['skipped'] && ! isset( bulk_generated( $late )['product_description'] ), 'That is a skip.' );

    // Writing one column in a cron run must not rewrite hand-written text in another.
    $mixed = bulk_product( 'Keeps its embed' );
    kses_remove_filters();
    wp_update_post( wp_slash( [ 'ID' => $mixed, 'post_content' => $hand ] ) );
    kses_init();
    bulk_run( bulk_queue( [ $mixed ], [ 'product_description', 'product_short_description' ] ) );
    bulk_check( '' !== bulk_field( $mixed, 'post_excerpt' ) && bulk_field( $mixed ) === $hand, 'Other text is byte for byte unchanged, also after publishing.' );
    bulk_check( 'publish' === get_post_status( $mixed ), 'One filled field publishes under the current rule.' );

    // Replacing is an explicit option on the queue.
    $replace = bulk_product( 'Replace me', 'Old words' );
    $queue = bulk_queue( [ $replace ], [ 'product_description' ], [ '_pdg_replace_text' => 1 ] );
    $confirm = Queue_Processor::preview_queue( $queue )['confirm'];
    bulk_check( 1 === $confirm['replace_fields'] && false !== stripos( implode( ' ', $confirm['lines'] ), 'replace' ), 'Replacing is warned about.' );
    bulk_run( $queue );
    bulk_check( false !== strpos( bulk_field( $replace ), 'Generated text' ), 'Replace option replaces.' );
    Text_History::undo( $queue, bulk_token( $queue ) );
    bulk_check( 'Old words' === bulk_field( $replace ), 'Replaced text comes back.' );

    // A product with nothing to fill does not use up the limit.
    $kept = bulk_product( 'Already written', 'Words' );
    $due = bulk_product( 'Still empty' );
    $queue = bulk_queue( [ $kept, $due ] );
    update_post_meta( $queue, '_pdg_product_picks', [ 'statuses' => [ 'draft' ], 'ids' => [ $kept, $due ], 'limit' => 1 ] );
    bulk_run( $queue );
    bulk_check( '' !== bulk_field( $due ), 'The limit counts products with something to fill.' );
    bulk_check( false !== strpos( bulk_box( $queue ), 'Already written' ), 'A product passed over by the limit is still named.' );

    $queue = bulk_queue( [ $kept ] );
    $confirm = Queue_Processor::preview_queue( $queue )['confirm'];
    bulk_check( 0 === $confirm['products'] && 1 === $confirm['kept_fields'] && false !== strpos( implode( ' ', $confirm['lines'] ), 'Nothing to do' ), 'The confirmation says when there is nothing to do.' );
    $none = Queue_Processor::start_queue( $queue );
    bulk_check( is_wp_error( $none ) && false !== strpos( $none->get_error_message(), 'already has text' ), 'Start says why there is nothing to do.' );

    // Journey 7: SEO saves or fails.
    bulk_answer( '{"meta_title":"New title","meta_description":"New description","focus_keyword":"kw"}' );
    $seo = bulk_product( 'SEO partial' );
    update_post_meta( $seo, '_yoast_wpseo_title', 'My title' );
    $GLOBALS['pdg_test_requests'] = [];
    $queue = bulk_queue( [ $seo ], [ 'product_seo' ] );
    bulk_run( $queue );
    bulk_check( false !== strpos( wp_json_encode( $GLOBALS['pdg_test_requests'] ), 'Generate these search metadata fields' ), 'A queue asks for SEO JSON.' );
    bulk_check( 'My title' === get_post_meta( $seo, '_yoast_wpseo_title', true ) && 'New description' === get_post_meta( $seo, '_yoast_wpseo_metadesc', true ), 'Only empty SEO fields are written.' );
    bulk_check( false !== strpos( bulk_box( $queue ), 'SEO title' ), 'The kept SEO field is named.' );
    Text_History::undo( $queue, bulk_token( $queue ) );
    bulk_check( ! metadata_exists( 'post', $seo, '_yoast_wpseo_metadesc' ) && 'My title' === get_post_meta( $seo, '_yoast_wpseo_title', true ), 'Undo removes written SEO values.' );

    // An answer with only the kept field saves nothing that was due.
    bulk_answer( '{"meta_title":"Only a title"}' );
    $short = bulk_product( 'SEO title only' );
    update_post_meta( $short, '_yoast_wpseo_title', 'My title' );
    $queue = bulk_queue( [ $short ], [ 'product_seo' ] );
    bulk_run( $queue );
    bulk_check( 1 === bulk_progress( $queue )['failed'] && 'pdg_failed' === get_post_status( $queue ), 'Empty fields left unfilled are a failure, not a skip.' );

    bulk_answer( 'A plain article, not JSON.' );
    $plain = bulk_product( 'SEO plain text' );
    $queue = bulk_queue( [ $plain ], [ 'product_seo' ] );
    bulk_run( $queue );
    bulk_check( 1 === bulk_progress( $queue )['failed'] && 'pdg_failed' === get_post_status( $queue ), 'A plain-text SEO answer is a failure.' );
    bulk_check( ! isset( bulk_generated( $plain )['product_seo'] ) && 'draft' === get_post_status( $plain ), 'It is not marked generated or published.' );

    $custom = new class() extends ProductDataGenerator\Template {
        public function __construct() { parent::__construct( 'bulk_custom', 'Custom step' ); }
        protected function aggregate_product_data() { return []; }
        protected function build_system_prompt() { return 'System'; }
        protected function build_user_prompt() { return 'User'; }
    };
    Template_Registry::register( $custom );
    $throw = function( $content, $template ) {
        if ( 'bulk_custom' === $template ) {
            throw new TypeError( 'Saver rejected the answer' );
        }
    };
    add_action( 'product_data_generator_content_generated', $throw, 20, 2 );
    $rejected = bulk_product( 'Custom rejected' );
    $queue = bulk_queue( [ $rejected ], [ 'bulk_custom' ] );
    bulk_run( $queue );
    bulk_check( 1 === bulk_progress( $queue )['failed'] && ! isset( bulk_generated( $rejected )['bulk_custom'] ) && 'draft' === get_post_status( $rejected ), 'A throwing saver is a failure.' );
    bulk_check( false !== strpos( bulk_box( $queue ), 'Saver rejected the answer' ), 'Results show the failure reason.' );
    remove_action( 'product_data_generator_content_generated', $throw, 20 );

    // Journey 8: queue honesty.
    bulk_answer( 'Not JSON' );
    $queue = bulk_queue( [ bulk_product( 'Fail one' ), bulk_product( 'Fail two' ) ], [ 'product_seo' ] );
    bulk_run( $queue );
    bulk_check( false !== strpos( bulk_box( $queue ), '2 of 2 failed' ), 'The bar says everything failed.' );
    ob_start();
    Queue_Admin::render_custom_column( 'pdg_progress', $queue );
    $column = ob_get_clean();
    bulk_check( false !== strpos( $column, '2 of 2 failed' ) && false !== strpos( $column, 'pdg-progress-fill-failed' ), 'The list says so too.' );

    foreach ( [ 'pdg_processing', 'pdg_completed', 'pdg_failed', 'pdg_paused' ] as $status ) {
        bulk_check( get_post_status_object( $status )->protected, "$status is listed under All." );
    }
    bulk_answer( 'Generated text' );
    $queue = bulk_queue( [ bulk_product( 'Running' ) ] );
    Queue_Processor::start_queue( $queue );
    wp_update_post( [ 'ID' => $queue, 'post_status' => 'publish', 'post_title' => 'Renamed while running' ] );
    bulk_check( 'pdg_processing' === get_post_status( $queue ), 'Update leaves a running queue running.' );
    $busy = Text_History::undo( $queue, bulk_token( $queue ) );
    bulk_check( is_wp_error( $busy ), 'A running queue cannot be undone.' );
    bulk_drain( $queue );
    wp_update_post( [ 'ID' => $queue, 'post_status' => 'publish' ] );
    bulk_check( 'pdg_completed' === get_post_status( $queue ), 'Update keeps a finished status.' );

    // A custom field name of only spaces must not widen the picks.
    $queue = bulk_queue( [] );
    $_POST = [ 'pdg_queue_nonce' => wp_create_nonce( 'pdg_queue_meta' ), 'pdg_picks' => [ 'statuses' => [ 'draft' ], 'meta_key' => '   ', 'meta_value' => 'a' ] ];
    Queue_Admin::save_queue_meta( $queue, get_post( $queue ) );
    $_POST = [];
    $spaces = Queue_Processor::preview_queue( $queue );
    bulk_check( is_wp_error( $spaces ) && 'invalid_picks' === $spaces->get_error_code(), 'A blank custom field name is invalid.' );
    bulk_check( is_wp_error( Queue_Processor::start_queue( $queue ) ), 'Such a queue will not run.' );

    WP_CLI::success( 'bulk: ' . $GLOBALS['pdg_bulk_checks'] . ' assertions' );
} finally {
    foreach ( $GLOBALS['pdg_bulk_posts'] as $id ) {
        as_unschedule_all_actions( '', [], 'pdg_queue_' . $id );
        wp_delete_post( $id, true );
    }
}
