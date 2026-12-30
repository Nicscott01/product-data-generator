<?php
/**
 * Guarantees of bulk writes, Undo and reporting under failures and interleaved edits.
 * Every check runs and failures are collected.
 * Run: PDG_TEST_MODE=success wp --path=/disposable/site eval-file tests/guards.php
 */
if ( ! defined( 'PDG_COMPAT_TEST' ) || ! PDG_COMPAT_TEST || 'local' !== wp_get_environment_type() || ! isset( $GLOBALS['pdg_test_mode'] ) ) {
    throw new RuntimeException( 'Use the disposable site described in tests/README.md.' );
}

use ProductDataGenerator\Queue\Queue_Processor;
use ProductDataGenerator\Template_Registry;
use ProductDataGenerator\Text_History;

if ( ! class_exists( 'WPSEO_Meta' ) && ! defined( 'RANK_MATH_VERSION' ) ) {
    class WPSEO_Meta {}
}
$GLOBALS['pdg_guard'] = [ 'passed' => 0, 'failed' => [], 'posts' => [] ];

function guard_check( $condition, $message ) {
    if ( $condition ) {
        ++$GLOBALS['pdg_guard']['passed'];
    } else {
        $GLOBALS['pdg_guard']['failed'][] = $message;
    }
}
function guard_product( $description = '' ) {
    $product = new WC_Product_Simple();
    $product->set_name( 'Guard product' );
    $product->set_status( 'draft' );
    $product->set_description( $description );
    $id = $product->save();
    $GLOBALS['pdg_guard']['posts'][] = $id;
    return $id;
}
function guard_queue( array $products, array $templates = [ 'product_description' ], array $meta = [] ) {
    $id = wp_insert_post( [ 'post_type' => 'pdg_queue', 'post_status' => 'pdg_pending', 'post_title' => 'PDG guard fixture' ] );
    update_post_meta( $id, '_pdg_product_picks', [ 'statuses' => [ 'publish', 'draft' ], 'ids' => $products ] );
    update_post_meta( $id, '_pdg_template_config', array_fill_keys( $templates, [ 'enabled' => true, 'skip_if_generated' => false ] ) );
    update_post_meta( $id, '_pdg_task_options', [ 'generate_content' => true ] );
    foreach ( $meta as $key => $value ) {
        update_post_meta( $id, $key, $value );
    }
    $GLOBALS['pdg_guard']['posts'][] = $id;
    return $id;
}
function guard_drain( $queue_id ) {
    for ( $round = 0; $round < 10; ++$round ) {
        foreach ( as_get_scheduled_actions( [ 'group' => 'pdg_queue_' . $queue_id, 'status' => 'pending', 'per_page' => 50 ], 'ids' ) as $action_id ) {
            ActionScheduler::runner()->process_action( $action_id );
        }
    }
    Queue_Processor::reconcile_queue( $queue_id );
}
function guard_run( $queue_id ) {
    Queue_Processor::start_queue( $queue_id );
    guard_drain( $queue_id );
}
function guard_field( $id, $column = 'post_content' ) {
    clean_post_cache( $id );
    return (string) get_post_field( $column, $id, 'raw' );
}
function guard_token( $queue_id ) {
    return (string) get_post_meta( $queue_id, '_pdg_run_token', true );
}
function guard_result( $queue_id, $product_id, $template = 'product_description' ) {
    $results = (array) get_post_meta( $queue_id, '_pdg_results', true );
    return $results[ $product_id . '_' . $template ] ?? [];
}
function guard_generated( $id, $template = 'product_description' ) {
    $generations = (array) get_post_meta( $id, '_pdg_generations', true );
    return isset( $generations[ $template ] );
}
function guard_records( $queue_id ) {
    global $wpdb;
    return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'pdg-history-' . $queue_id . '-' ) . '%' ) );
}
/** Run $callback once, just before the first query matching $pattern. */
function guard_before_query( $pattern, callable $callback ) {
    $done = false;
    $hook = static function( $query ) use ( $pattern, $callback, &$done ) {
        if ( ! $done && preg_match( $pattern, $query ) ) {
            $done = true;
            $callback();
        }
        return $query;
    };
    add_filter( 'query', $hook );
    return $hook;
}
/** Make every matching write fail while the hook is installed. */
function guard_fail_queries( $pattern ) {
    global $wpdb;
    $wpdb->suppress_errors( true );
    $hook = static function( $query ) use ( $pattern ) {
        return preg_match( $pattern, $query ) ? 'UPDATE pdg_no_such_table SET a = 1' : $query;
    };
    add_filter( 'query', $hook );
    return $hook;
}
function guard_edit( $id, $column, $value ) {
    global $wpdb;
    $wpdb->update( $wpdb->posts, [ $column => $value ], [ 'ID' => $id ] );
    clean_post_cache( $id );
}
add_filter( 'pre_http_request', function( $response, $args, $url ) {
    if ( isset( $GLOBALS['pdg_guard_answer'] ) && false !== strpos( $url, '/messages' ) && is_array( $response ) ) {
        $body = json_decode( $response['body'], true );
        $body['content'][0]['text'] = $GLOBALS['pdg_guard_answer'];
        $response['body'] = wp_json_encode( $body );
    }
    return $response;
}, 20, 3 );

$content_write = static function( $id ) {
    return '/^\\s*UPDATE\\s+`?\\w*posts`?\\s+SET\\b.*post_content.*\\bID`?\\s*=\\s*\'?' . (int) $id . '\\b/is';
};
wp_set_current_user( 1 );
$checks = [];

Template_Registry::register( new class() extends ProductDataGenerator\Template {
    public function __construct() { parent::__construct( 'guard_custom', 'Guard step' ); }
    protected function aggregate_product_data() { return []; }
    protected function build_system_prompt() { return 'System'; }
    protected function build_user_prompt() { return 'User'; }
} );

$checks['F-1'] = function() use ( $content_write ) {
    $GLOBALS['pdg_guard_answer'] = 'Generated text';
    $id = guard_product();
    $queue = guard_queue( [ $id ] );
    guard_run( $queue );
    $fail = guard_fail_queries( $content_write( $id ) );
    $undo = Text_History::undo( $queue, guard_token( $queue ) );
    remove_filter( 'query', $fail );
    guard_check( 1 === count( $undo['failed'] ?? [] ) && ! $undo['left'], 'F-1: a failed restore is reported as failed, not as edited.' );
    Text_History::undo( $queue, guard_token( $queue ) );
    guard_check( '' === guard_field( $id ), 'F-1: the record survives, so Undo can be run again.' );

    $id = guard_product();
    $queue = guard_queue( [ $id ] );
    $fail = guard_fail_queries( '/^\s*(INSERT|UPDATE).*pdg-history-/is' );
    guard_run( $queue );
    remove_filter( 'query', $fail );
    guard_check( '' === guard_field( $id ) && false === ( guard_result( $queue, $id )['success'] ?? null ), 'F-1: without a record nothing is written, and the run says so.' );
};

$checks['F-2'] = function() {
    $GLOBALS['pdg_guard_answer'] = 'Generated text';
    $first = guard_product();
    $late = guard_product();
    $queue = guard_queue( [ $first, $late ] );
    $calls = 0;
    $interleave = static function( $messages ) use ( &$calls, $queue ) {
        if ( 2 === ++$calls ) {
            Queue_Processor::pause_queue( $queue );
            Text_History::undo( $queue, guard_token( $queue ) );
        }
        return $messages;
    };
    add_filter( 'product_data_generator_messages', $interleave );
    guard_run( $queue );
    remove_filter( 'product_data_generator_messages', $interleave );
    guard_check( 2 === $calls && '' === guard_field( $late ), 'F-2: a late worker does not write into a closed run.' );
    Text_History::undo( $queue, guard_token( $queue ) );
    guard_check( '' === guard_field( $first ) && 0 === guard_records( $queue ), 'F-2: once it has finished, Undo restores everything.' );

    // While a custom saver is running.
    $id = guard_product();
    $queue = guard_queue( [ $id ], [ 'product_description', 'guard_custom' ] );
    $during = null;
    $saver = static function( $content, $template, $product_id ) use ( $queue, &$during ) {
        if ( 'guard_custom' === $template ) {
            Queue_Processor::pause_queue( $queue );
            $during = Text_History::undo( $queue, guard_token( $queue ) );
            do_action( 'product_data_generator_content_saved', $template, $product_id );
        }
    };
    add_action( 'product_data_generator_content_generated', $saver, 10, 3 );
    guard_run( $queue );
    remove_action( 'product_data_generator_content_generated', $saver, 10 );
    guard_check( is_wp_error( $during ) && 'pdg_run_finishing' === $during->get_error_code() && 'Generated text' === guard_field( $id ), 'F-2: Undo restores nothing while a custom saver runs.' );
    Text_History::undo( $queue, guard_token( $queue ) );
    guard_check( '' === guard_field( $id ), 'F-2: and restores afterwards.' );

    // While a built-in save is between its history and its write.
    $first = guard_product();
    $second = guard_product();
    $queue = guard_queue( [ $first, $second ] );
    $during = null;
    $midwrite = static function( $post_id ) use ( $queue, $second, &$during ) {
        if ( $post_id === $second && null === $during ) {
            Queue_Processor::pause_queue( $queue );
            $during = Text_History::undo( $queue, guard_token( $queue ) );
        }
    };
    add_action( 'pre_post_update', $midwrite );
    guard_run( $queue );
    remove_action( 'pre_post_update', $midwrite );
    guard_check( is_wp_error( $during ) && 'Generated text' === guard_field( $first ), 'F-2: Undo restores nothing while a built-in save is under way.' );

    // A worker that died stops counting after the scheduler's own failure period.
    $id = guard_product();
    $queue = guard_queue( [ $id ] );
    guard_run( $queue );
    $dead = as_schedule_single_action( time(), Queue_Processor::HOOK_PROCESS_PRODUCT, [ $queue, $id, 'product_description' ], 'pdg_queue_' . $queue );
    ActionScheduler::store()->log_execution( $dead );
    guard_check( is_wp_error( Text_History::undo( $queue, guard_token( $queue ) ) ), 'F-2: a running worker blocks Undo.' );
    $expired = static function() { return 0; };
    add_filter( 'action_scheduler_failure_period', $expired );
    guard_check( ! is_wp_error( Text_History::undo( $queue, guard_token( $queue ) ) ) && '' === guard_field( $id ), 'F-2: a dead one does not.' );
    remove_filter( 'action_scheduler_failure_period', $expired );
    ActionScheduler::store()->mark_complete( $dead );
};

$checks['F-3'] = function() {
    $GLOBALS['pdg_guard_answer'] = 'Generated text';
    $id = guard_product( 'Hand written' );
    $empty = guard_product();
    $queue = guard_queue( [ $id, $empty ] );
    $seen = Queue_Processor::preview_queue( $queue )['confirm']['fingerprint'] ?? 'none';
    update_post_meta( $queue, '_pdg_replace_text', 1 );
    $started = Queue_Processor::start_queue( $queue, $seen );
    guard_check( is_wp_error( $started ) && 'stale_confirmation' === $started->get_error_code(), 'F-3: Start refuses a confirmation for other settings.' );
    guard_drain( $queue );
    guard_check( 'Hand written' === guard_field( $id ), 'F-3: nothing was replaced.' );
    delete_post_meta( $queue, '_pdg_replace_text' );
    Queue_Processor::pause_queue( $queue );
    $seen = Queue_Processor::preview_queue( $queue )['confirm']['fingerprint'] ?? 'none';
    guard_check( true === Queue_Processor::start_queue( $queue, $seen ), 'F-3: a current confirmation starts.' );
    Queue_Processor::pause_queue( $queue );
};

$checks['F-4'] = function() use ( $content_write ) {
    $GLOBALS['pdg_guard_answer'] = 'Generated text';
    $id = guard_product();
    $queue = guard_queue( [ $id ] );
    $hook = guard_before_query( $content_write( $id ), static function() use ( $id ) {
        guard_edit( $id, 'post_content', 'Saved by staff' );
        guard_edit( $id, 'post_excerpt', 'Sibling by staff' );
    } );
    guard_run( $queue );
    remove_filter( 'query', $hook );
    guard_check( 'Saved by staff' === guard_field( $id ) && 'Sibling by staff' === guard_field( $id, 'post_excerpt' ), 'F-4: an edit between check and write wins, siblings too.' );
    $kept = guard_result( $queue, $id );
    guard_check( ! empty( $kept['skipped'] ) && [ 'Description' ] === ( $kept['kept'] ?? [] ), 'F-4: the run records the field as kept.' );
    $undo = Text_History::undo( $queue, guard_token( $queue ) );
    guard_check( 'Saved by staff' === guard_field( $id ) && 1 === count( $undo['left'] ), 'F-4: Undo leaves it and names it.' );

    $id = guard_product();
    $queue = guard_queue( [ $id ] );
    guard_run( $queue );
    $hook = guard_before_query( $content_write( $id ), static function() use ( $id ) {
        guard_edit( $id, 'post_content', 'Edited during Undo' );
    } );
    $undo = Text_History::undo( $queue, guard_token( $queue ) );
    remove_filter( 'query', $hook );
    guard_check( 'Edited during Undo' === guard_field( $id ) && 1 === count( $undo['left'] ), 'F-4: an edit between check and restore wins.' );
};

$checks['F-4 rows'] = function() {
    $GLOBALS['pdg_guard_answer'] = '{"meta_title":"New title","meta_description":"New description","focus_keyword":"kw"}';
    $id = guard_product();
    add_post_meta( $id, '_yoast_wpseo_title', 'Original' );
    add_post_meta( $id, '_yoast_wpseo_title', 'Original' );
    $queue = guard_queue( [ $id ], [ 'product_seo' ], [ '_pdg_replace_text' => 1 ] );
    guard_run( $queue );
    $result = guard_result( $queue, $id, 'product_seo' );
    guard_check( [ 'Original', 'Original' ] === get_post_meta( $id, '_yoast_wpseo_title' ), 'F-4: a field stored twice is not written.' );
    guard_check( false === ( $result['success'] ?? null ) && false !== strpos( $result['message'], 'more than once' ), 'F-4: and the reason is given.' );

    $id = guard_product();
    $queue = guard_queue( [ $id ], [ 'product_seo' ] );
    guard_run( $queue );
    add_post_meta( $id, '_yoast_wpseo_title', 'Second copy' );
    update_post_meta( $id, '_yoast_wpseo_metadesc', '' );
    $undo = Text_History::undo( $queue, guard_token( $queue ) );
    guard_check( 2 === count( get_post_meta( $id, '_yoast_wpseo_title' ) ) && 1 === count( $undo['duplicate'] ?? [] ), 'F-4: a field stored twice is not restored.' );
    guard_check( metadata_exists( 'post', $id, '_yoast_wpseo_metadesc' ) && [ 'SEO description' ] === wp_list_pluck( $undo['left'], 'field' ), 'F-4: present but empty is not the same as absent.' );
};

$checks['F-5'] = function() {
    $GLOBALS['pdg_guard_answer'] = '{"meta_title":"New title","meta_description":"New description","focus_keyword":"kw"}';
    $id = guard_product();
    $queue = guard_queue( [ $id ], [ 'product_seo' ] );
    $swallow = static function( $check, $post_id, $key ) {
        return '_yoast_wpseo_metadesc' === $key ? true : $check;
    };
    add_filter( 'update_post_metadata', $swallow, 10, 3 );
    add_filter( 'add_post_metadata', $swallow, 10, 3 );
    guard_run( $queue );
    remove_filter( 'update_post_metadata', $swallow, 10 );
    remove_filter( 'add_post_metadata', $swallow, 10 );
    guard_check( false === ( guard_result( $queue, $id, 'product_seo' )['success'] ?? null ) && ! guard_generated( $id, 'product_seo' ), 'F-5: a save that stored nothing fails.' );

    $GLOBALS['pdg_guard_answer'] = 'Same words';
    $id = guard_product();
    $queue = guard_queue( [ $id ], [ 'product_description' ], [ '_pdg_replace_text' => 1 ] );
    guard_run( $queue );
    guard_run( $queue );
    guard_check( true === ( guard_result( $queue, $id )['success'] ?? null ) && empty( guard_result( $queue, $id )['skipped'] ), 'F-5: replacing with identical text is not a failure.' );

    $quiet = guard_product();
    $queue = guard_queue( [ $quiet ], [ 'guard_custom' ], [ '_pdg_post_actions' => [ 'change_post_status' => [ 'enabled' => true, 'status' => 'publish' ] ] ] );
    guard_run( $queue );
    $result = guard_result( $queue, $quiet, 'guard_custom' );
    guard_check( false === ( $result['success'] ?? null ) && ! guard_generated( $quiet, 'guard_custom' ) && 'draft' === get_post_status( $quiet ), 'F-5: a custom step nobody acknowledged fails.' );
    guard_check( metadata_exists( 'post', $quiet, '_pdg_failure_guard_custom' ), 'F-5: and counts toward the retry limit.' );

    $saved = guard_product();
    $saver = static function( $content, $template, $product_id ) {
        if ( 'guard_custom' === $template ) {
            update_post_meta( $product_id, '_guard_value', $content );
            do_action( 'product_data_generator_content_saved', $template, $product_id );
        }
    };
    add_action( 'product_data_generator_content_generated', $saver, 10, 3 );
    $queue = guard_queue( [ $saved ], [ 'guard_custom' ] );
    guard_run( $queue );
    remove_action( 'product_data_generator_content_generated', $saver, 10 );
    guard_check( true === ( guard_result( $queue, $saved, 'guard_custom' )['success'] ?? null ) && guard_generated( $saved, 'guard_custom' ), 'F-5: an acknowledged custom step succeeds.' );
};

$checks['F-7'] = function() {
    $GLOBALS['pdg_guard_answer'] = 'Generated text';
    $denied = guard_product();
    $allowed = guard_product();
    $queue = guard_queue( [ $denied, $allowed ] );
    guard_run( $queue );
    $deny = static function( $caps, $cap, $user_id, $args ) use ( $denied ) {
        return 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $denied ? [ 'do_not_allow' ] : $caps;
    };
    add_filter( 'map_meta_cap', $deny, 10, 4 );
    // One product a batch, so a retained record must not block the next one.
    $undo = Text_History::undo( $queue, guard_token( $queue ), 1 );
    $reported = count( $undo['denied'] ?? [] );
    for ( $batch = 0; $batch < 3 && ! empty( $undo['next'] ); ++$batch ) {
        $undo = Text_History::undo( $queue, guard_token( $queue ), 1, $undo['next'] );
        $reported += count( $undo['denied'] ?? [] );
    }
    remove_filter( 'map_meta_cap', $deny, 10 );
    guard_check( 1 === $reported && '' === guard_field( $allowed ) && '' !== guard_field( $denied ), 'F-7: the denied product is skipped and reported, the rest restored.' );
    guard_check( guard_generated( $denied ), 'F-7: its generated marker stays.' );
    Text_History::undo( $queue, guard_token( $queue ) );
    guard_check( '' === guard_field( $denied ), 'F-7: someone allowed can still undo it.' );
};

$checks['F-8'] = function() {
    $id = guard_product( 'Already written' );
    $queue = guard_queue( [ $id ], [ 'product_description' ], [ '_pdg_task_options' => [ 'fetch_data' => true, 'generate_content' => true ] ] );
    $fetched = [];
    $fetch = static function( $product_id ) use ( &$fetched ) { $fetched[] = $product_id; };
    add_action( 'pdg_queue_fetch_data', $fetch );
    $confirm = Queue_Processor::preview_queue( $queue )['confirm'];
    guard_run( $queue );
    remove_action( 'pdg_queue_fetch_data', $fetch );
    guard_check( [ $id ] === $fetched && 'Already written' === guard_field( $id ), 'F-8: data fetch runs for a product whose text is kept.' );
    guard_check( 1 === $confirm['products'] && 1 === $confirm['kept_fields'] && 0 === $confirm['fill_fields'], 'F-8: the confirmation counts match.' );
};

$checks['F-9'] = function() {
    $GLOBALS['pdg_guard_answer'] = '{"meta_description":"New description"}';
    $id = guard_product();
    update_post_meta( $id, '_yoast_wpseo_title', 'My title' );
    $queue = guard_queue( [ $id ], [ 'product_seo' ] );
    guard_run( $queue );
    guard_check( [ 'SEO title' ] === ( guard_result( $queue, $id, 'product_seo' )['kept'] ?? [] ), 'F-9: a kept field the answer omitted is still named.' );
};

$checks['F-10/F-6'] = function() {
    $GLOBALS['pdg_guard_answer'] = 'Generated text';
    $id = guard_product();
    $queue = guard_queue( [ $id ] );
    Queue_Processor::start_queue( $queue );
    delete_post_meta( $queue, '_pdg_runs' ); // As for a run started by an earlier release.
    guard_drain( $queue );
    guard_check( isset( Text_History::runs( $queue )[ guard_token( $queue ) ] ), 'F-10: the first record registers the run.' );

    guard_run( guard_queue( [ guard_product( 'Has text' ), $empty = guard_product() ], [ 'product_description' ] ) );
    $nothing = guard_queue( [ guard_product( 'Has text' ) ], [ 'product_description' ], [ '_pdg_task_options' => [ 'generate_content' => false ] ] );
    guard_run( $nothing );
    guard_check( [] === Text_History::runs( $nothing ), 'F-6: a run without history is not stored.' );

    $runs = Text_History::runs( $queue );
    $token = guard_token( $queue );
    $runs[ $token ] = time() - 31 * DAY_IN_SECONDS;
    update_post_meta( $queue, '_pdg_runs', $runs );
    wp_update_post( [ 'ID' => $queue, 'post_status' => 'pdg_processing' ] );
    Text_History::clean_up();
    guard_check( 1 === guard_records( $queue ), 'F-6: an active run is never cleaned up.' );
    wp_update_post( [ 'ID' => $queue, 'post_status' => 'pdg_completed' ] );
    Text_History::clean_up();
    guard_check( 0 === guard_records( $queue ) && [] === Text_History::runs( $queue ), 'F-6: history older than 30 days is removed.' );

    $id = guard_product();
    $queue = guard_queue( [ $id ] );
    guard_run( $queue );
    wp_delete_post( $id, true );
    guard_check( 0 === guard_records( $queue ), 'F-6: deleting a product removes its history.' );
};

$checks['F-6 cleanup'] = function() {
    $GLOBALS['pdg_guard_answer'] = 'Generated text';
    $denied = guard_product();
    $queue = guard_queue( [ $denied ] );
    guard_run( $queue );
    $token = guard_token( $queue );
    $deny = static function( $caps, $cap, $user_id, $args ) use ( $denied ) {
        return 'edit_post' === $cap && (int) ( $args[0] ?? 0 ) === $denied ? [ 'do_not_allow' ] : $caps;
    };
    add_filter( 'map_meta_cap', $deny, 10, 4 );
    Text_History::undo( $queue, $token );
    remove_filter( 'map_meta_cap', $deny, 10 );
    $age = static function( $queue, $token ) {
        $runs = get_post_meta( $queue, '_pdg_runs', true );
        $runs[ $token ] = time() - 31 * DAY_IN_SECONDS;
        update_post_meta( $queue, '_pdg_runs', $runs );
    };
    $age( $queue, $token );
    $reports = get_post_meta( $queue, '_pdg_undone', true );
    $reports[ $token ]['at'] = time() - 2 * HOUR_IN_SECONDS;
    update_post_meta( $queue, '_pdg_undone', $reports );
    Text_History::clean_up();
    guard_check( 1 === guard_records( $queue ), 'F-6: an unfinished Undo is never expired.' );

    $old = [];
    foreach ( [ 1, 2 ] as $i ) {
        $old[ $i ] = guard_queue( [ guard_product() ] );
        guard_run( $old[ $i ] );
        $age( $old[ $i ], guard_token( $old[ $i ] ) );
    }
    Text_History::clean_up( 100, 1, 1 );
    guard_check( guard_records( $old[1] ) + guard_records( $old[2] ) >= 1, 'F-6: a pass looks at a bounded number of queues and runs.' );
    for ( $pass = 0; $pass < 100 && guard_records( $old[1] ) + guard_records( $old[2] ); ++$pass ) {
        Text_History::clean_up( 100, 1, 1 );
    }
    guard_check( 0 === guard_records( $old[1] ) + guard_records( $old[2] ), 'F-6: later passes continue where it stopped.' );
    as_unschedule_all_actions( Text_History::CLEANUP_HOOK );
};

try {
    foreach ( $checks as $name => $check ) {
        try {
            $check();
        } catch ( Throwable $e ) {
            guard_check( false, $name . ': ' . $e->getMessage() );
        }
        unset( $GLOBALS['pdg_guard_answer'] );
    }
} finally {
    foreach ( $GLOBALS['pdg_guard']['posts'] as $post_id ) {
        as_unschedule_all_actions( '', [], 'pdg_queue_' . $post_id );
        wp_delete_post( $post_id, true );
    }
}
$report = $GLOBALS['pdg_guard'];
foreach ( $report['failed'] as $message ) {
    WP_CLI::log( 'FAIL: ' . $message );
}
if ( $report['failed'] ) {
    WP_CLI::error( sprintf( 'guards: %d passed, %d failed', $report['passed'], count( $report['failed'] ) ) );
}
WP_CLI::success( 'guards: ' . $report['passed'] . ' assertions' );
