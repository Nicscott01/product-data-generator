<?php
/**
 * Bounded queue retries and the "Needs attention" list, against the disposable site.
 * Run: PDG_TEST_MODE=success wp --path=/disposable/site eval-file tests/retries.php
 */
if ( ! defined( 'PDG_COMPAT_TEST' ) || ! PDG_COMPAT_TEST || 'local' !== wp_get_environment_type() || ! isset( $GLOBALS['pdg_test_mode'] ) ) {
    throw new RuntimeException( 'Use the disposable site described in tests/README.md.' );
}

use ProductDataGenerator\Queue\Queue_Processor;

function retry_check( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( 'FAIL: ' . $message );
    }
    $GLOBALS['pdg_retry_checks'] = ( $GLOBALS['pdg_retry_checks'] ?? 0 ) + 1;
}
function retry_product( $name ) {
    $product = new WC_Product_Simple();
    $product->set_name( $name );
    $product->set_status( 'draft' );
    $id = $product->save();
    $GLOBALS['pdg_retry_posts'][] = $id;
    return $id;
}
function retry_queue( array $products, array $templates = [ 'product_description' ], $skip = true ) {
    $id = wp_insert_post( [ 'post_type' => 'pdg_queue', 'post_status' => 'pdg_pending', 'post_title' => 'PDG retry fixture' ] );
    update_post_meta( $id, '_pdg_query_args', "['post_status' => 'any', 'post__in' => [" . implode( ',', $products ) . "]]" );
    update_post_meta( $id, '_pdg_template_config', array_fill_keys( $templates, [ 'enabled' => true, 'skip_if_generated' => $skip ] ) );
    update_post_meta( $id, '_pdg_task_options', [ 'fetch_data' => true, 'replace_image' => false, 'generate_content' => true ] );
    update_post_meta( $id, '_pdg_post_actions', [ 'change_post_status' => [ 'enabled' => true, 'status' => 'publish' ] ] );
    $GLOBALS['pdg_retry_posts'][] = $id;
    return $id;
}
/** Start the queue and execute its stored actions; returns the start result. */
function retry_run( $queue_id ) {
    $started = Queue_Processor::start_queue( $queue_id );
    if ( is_wp_error( $started ) ) {
        return $started;
    }
    $group = 'pdg_queue_' . $queue_id;
    for ( $round = 0; $round < 10; ++$round ) {
        $ids = as_get_scheduled_actions( [ 'group' => $group, 'status' => 'pending', 'per_page' => 50 ], 'ids' );
        foreach ( $ids as $action_id ) {
            $store = ActionScheduler::store();
            // Fetch before logging: an in-progress action fetches as a no-op.
            $action = $store->fetch_action( $action_id );
            $store->log_execution( $action_id );
            $action->execute();
            $store->mark_complete( $action_id );
        }
    }
    Queue_Processor::reconcile_queue( $queue_id );
    return true;
}
/** Pretend every wait has elapsed. */
function retry_elapse( $product_id ) {
    foreach ( get_post_meta( $product_id ) as $key => $values ) {
        if ( 0 === strpos( $key, '_pdg_failure_' ) ) {
            $record = maybe_unserialize( $values[0] );
            $record['retry_after'] = min( $record['retry_after'], time() - 1 );
            update_post_meta( $product_id, $key, $record );
        }
    }
}
function retry_wait( $product_id, $template = 'product_description' ) {
    return (int) get_post_meta( $product_id, '_pdg_failure_' . $template, true )['retry_after'] - time();
}
function retry_listed() {
    $_GET['pdg_needs_attention'] = '1';
    set_current_screen( 'edit-product' );
    $query = new WP_Query();
    $GLOBALS['wp_the_query'] = $query;
    $ids = $query->query( [ 'post_type' => 'product', 'post_status' => 'any', 'fields' => 'ids', 'posts_per_page' => -1 ] );
    unset( $_GET['pdg_needs_attention'] );
    return $ids;
}
function retry_reason( $product_id ) {
    return implode( ' ', apply_filters( 'display_post_states', [], get_post( $product_id ) ) );
}

wp_set_current_user( 1 );
$GLOBALS['pdg_retry_posts'] = [];
$fetches = [];
$fail = [];
$fetch = function( $product_id ) use ( &$fetches, &$fail ) {
    $fetches[ $product_id ] = ( $fetches[ $product_id ] ?? 0 ) + 1;
    if ( isset( $fail[ $product_id ] ) ) {
        throw $fail[ $product_id ];
    }
};
add_action( 'pdg_queue_fetch_data', $fetch );

try {
    // Journey 1: three tries, 1 h then 24 h apart, then never again; others carry on.
    $bad = retry_product( 'Rate limited book' );
    $good = retry_product( 'Good book' );
    $fail[ $bad ] = new RuntimeException( 'HTTP 429' );
    $queue = retry_queue( [ $bad, $good ] );

    retry_run( $queue );
    retry_check( 1 === $fetches[ $bad ] && 'publish' === get_post_status( $good ), 'First run tries the failing book and publishes the other.' );
    retry_check( retry_wait( $bad ) > 3500 && retry_wait( $bad ) <= 3600, 'First failure waits 1 h.' );
    $again = retry_run( $queue );
    retry_check( is_wp_error( $again ) && 1 === $fetches[ $bad ], 'A waiting book is not tried.' );
    retry_check( false !== strpos( $again->get_error_message(), 'retried' ), 'An idle run says items are waiting.' );

    retry_elapse( $bad );
    retry_run( $queue );
    retry_check( 2 === $fetches[ $bad ] && retry_wait( $bad ) > 86300 && retry_wait( $bad ) <= 86400, 'Second try, then wait 24 h.' );
    retry_check( [] === retry_listed(), 'A book still being retried is not listed.' );
    retry_elapse( $bad );
    retry_run( $queue );
    retry_elapse( $bad );
    $idle = retry_run( $queue );
    retry_check( 3 === $fetches[ $bad ] && is_wp_error( $idle ), 'Exactly three tries.' );

    // Journey 2: listed with a reason; retry and an editor save clear it.
    retry_check( [ $bad ] === retry_listed(), 'Set-aside book is under Needs attention.' );
    retry_check( false !== strpos( retry_reason( $bad ), 'Failed 3 times: ' ) && false !== strpos( retry_reason( $bad ), 'HTTP 429' ), 'Reason shows the last error.' );
    $_GET['pdg_needs_attention'] = '1';
    ob_start();
    do_action( 'restrict_manage_posts', 'product', 'top' );
    retry_check( false !== strpos( ob_get_clean(), 'name="pdg_needs_attention"' ), 'Searching stays inside Needs attention.' );
    unset( $_GET['pdg_needs_attention'] );
    ob_start();
    ProductDataGenerator\Queue\Needs_Attention_Admin::render_metabox();
    $box = ob_get_clean();
    retry_check( false !== strpos( $box, 'Rate limited book' ) && false !== strpos( $box, 'HTTP 429' ) && false !== strpos( $box, 'action=pdg_retry' ), 'Queue screen lists it with Retry.' );

    $manager = wp_insert_user( [ 'user_login' => 'pdg-retry-manager', 'user_pass' => wp_generate_password(), 'role' => 'shop_manager' ] );
    wp_set_current_user( $manager );
    $_REQUEST['_wpnonce'] = $_GET['_wpnonce'] = wp_create_nonce( 'pdg_retry_' . $bad );
    $_REQUEST['product_id'] = $_GET['product_id'] = $bad;
    $redirect = function() { throw new RuntimeException( 'redirected' ); };
    add_filter( 'wp_redirect', $redirect );
    try {
        do_action( 'admin_post_pdg_retry' );
    } catch ( RuntimeException $e ) {
        retry_check( 'redirected' === $e->getMessage(), 'Retry redirects back.' );
    }
    remove_filter( 'wp_redirect', $redirect );
    retry_check( [] === retry_listed() && '' === retry_reason( $bad ), 'A shop manager can Retry.' );
    wp_set_current_user( 1 );
    retry_run( $queue );
    retry_check( 4 === $fetches[ $bad ], 'Retried book is picked up again with a clean count.' );

    // A definite no-match is set aside at once.
    $none = retry_product( 'Premium Used Book' );
    $fail[ $none ] = new class( 'nothing matched' ) extends RuntimeException {
        public function pdg_do_not_retry() { return true; }
    };
    $queue = retry_queue( [ $none ] );
    retry_run( $queue );
    retry_elapse( $none );
    retry_run( $queue );
    retry_check( 1 === $fetches[ $none ] && in_array( $none, retry_listed(), true ), 'No-match is tried once.' );
    retry_check( false !== strpos( retry_reason( $none ), 'No matching book found' ), 'No-match reason is plain.' );

    wp_update_post( [ 'ID' => $none, 'post_status' => 'private' ] );
    $operator = new WP_User( $manager );
    $operator->add_cap( 'read_private_products', false );
    wp_set_current_user( $manager );
    retry_check( current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'read_post', $none ), 'Queue operator cannot read the private product.' );
    ob_start();
    ProductDataGenerator\Queue\Needs_Attention_Admin::render_metabox();
    $box = ob_get_clean();
    retry_check( false === strpos( $box, 'Premium Used Book' ) && false === strpos( $box, 'No matching book found' ), 'Queue metabox hides the unreadable title and reason.' );
    retry_check( '' === retry_reason( $none ), 'Products row states hide unreadable failure reasons.' );
    $operator->remove_cap( 'read_private_products' );
    wp_set_current_user( 1 );
    wp_update_post( [ 'ID' => $none, 'post_status' => 'draft' ] );
    do_action( 'woocommerce_process_product_meta', $none );
    retry_check( ! in_array( $none, retry_listed(), true ), 'Saving in wp-admin clears it.' );
    retry_run( $queue );
    do_action( 'product_data_generator_clear_failures', $none );
    retry_check( ! in_array( $none, retry_listed(), true ), 'The clear action clears it.' );

    $capped = retry_product( 'Eligible behind capped queue exclusions' );
    $other = retry_product( 'Eligible after the cap' );
    retry_run( $queue ); // Set the no-match product aside again.
    $ordered = [ $none ];
    for ( $index = 0; $index < 50; ++$index ) {
        $generated = retry_product( 'Already generated ' . $index );
        update_post_meta( $generated, '_pdg_generations', [ 'product_description' => true ] );
        $ordered[] = $generated;
    }
    $ordered[] = $capped;
    $ordered[] = $other;
    $queue = retry_queue( $ordered );
    update_post_meta( $queue, '_pdg_query_args', "['post_status' => 'any', 'post__in' => [" . implode( ',', $ordered ) . "], 'orderby' => 'post__in', 'posts_per_page' => 1]" );
    $preview = Queue_Processor::preview_queue( $queue );
    retry_check( 1 === $preview['total_generations'] && $capped === (int) $preview['preview_products'][0]['id'], 'Preview and Start agree on the first eligible product.' );
    retry_check( true === retry_run( $queue ), 'Capped start finds work beyond set-aside and already-generated products.' );
    retry_check( 1 === ( $fetches[ $capped ] ?? 0 ) && ! isset( $fetches[ $other ] ), 'The cap counts eligible products in query order.' );

    $overlap = retry_product( 'Cooldown recorded after dispatch' );
    $fail[ $overlap ] = new RuntimeException( 'Overlapping HTTP 429' );
    $waiting_queue = retry_queue( [ $overlap ] );
    Queue_Processor::start_queue( $waiting_queue );
    Queue_Processor::process_batch( $waiting_queue );
    // Let a second, already-starting queue claim processing before the first worker runs.
    wp_update_post( [ 'ID' => $waiting_queue, 'post_status' => 'pdg_pending' ] );
    retry_run( retry_queue( [ $overlap ] ) );
    wp_update_post( [ 'ID' => $waiting_queue, 'post_status' => 'pdg_processing' ] );
    Queue_Processor::process_product( $waiting_queue, $overlap, 'product_description' );
    as_unschedule_all_actions( '', [], 'pdg_queue_' . $waiting_queue );
    Queue_Processor::reconcile_queue( $waiting_queue );
    $progress = get_post_meta( $waiting_queue, '_pdg_progress', true );
    retry_check( 1 === $fetches[ $overlap ] && 1 === $progress['skipped'], 'A queued worker skips a cooldown recorded after scheduling.' );
    retry_check( retry_wait( $overlap ) > 3500 && retry_wait( $overlap ) <= 3600 && 'draft' === get_post_status( $overlap ), 'Dispatch skip preserves the original wait and draft status.' );

    // A worker that dies without a result counts.
    $lost = retry_product( 'Lost worker book' );
    $queue = retry_queue( [ $lost ] );
    Queue_Processor::start_queue( $queue );
    update_post_meta( $queue, '_pdg_work_items', [] );
    as_unschedule_all_actions( '', [], 'pdg_queue_' . $queue );
    Queue_Processor::reconcile_queue( $queue );
    retry_check( retry_wait( $lost ) > 3500, 'A lost worker counts as a try.' );

    // Simulate a worker stopping between the durable failure write and its queue result.
    $interrupted = retry_product( 'Interrupted failure write' );
    $fail[ $interrupted ] = new RuntimeException( 'Original HTTP 429' );
    $queue = retry_queue( [ $interrupted ] );
    Queue_Processor::start_queue( $queue );
    Queue_Processor::process_batch( $queue );
    $interrupt = function( $check, $post_id, $key ) use ( $queue ) {
        if ( $queue === $post_id && '_pdg_results' === $key ) {
            throw new RuntimeException( 'Interrupted queue result' );
        }
        return $check;
    };
    add_filter( 'update_post_metadata', $interrupt, 10, 3 );
    try {
        Queue_Processor::process_product( $queue, $interrupted, 'product_description' );
    } catch ( RuntimeException $error ) {
        retry_check( 'Interrupted queue result' === $error->getMessage(), 'Worker stops at the queue result write.' );
    } finally {
        remove_filter( 'update_post_metadata', $interrupt, 10 );
    }
    as_unschedule_all_actions( '', [], 'pdg_queue_' . $queue );
    Queue_Processor::reconcile_queue( $queue );
    retry_check( retry_wait( $interrupted ) > 3500 && retry_wait( $interrupted ) <= 3600, 'Reconciliation leaves the first wait at 1 h.' );
    $results = get_post_meta( $queue, '_pdg_results', true );
    retry_check( false !== strpos( $results[ $interrupted . '_product_description' ]['message'], 'Original HTTP 429' ), 'Reconciliation restores the original failure message.' );

    // A later success clears the record.
    retry_elapse( $lost );
    retry_run( retry_queue( [ $lost ] ) );
    retry_check( '' === get_post_meta( $lost, '_pdg_failure_product_description', true ), 'Success clears the record.' );

    // The site can keep a product unpublished.
    $held = retry_product( 'Title match book' );
    $keep = function( $apply, $product_id ) use ( $held ) { return $product_id === $held ? false : $apply; };
    add_filter( 'product_data_generator_queue_apply_post_actions', $keep, 10, 2 );
    retry_run( retry_queue( [ $held ] ) );
    remove_filter( 'product_data_generator_queue_apply_post_actions', $keep, 10 );
    retry_check( 'draft' === get_post_status( $held ) && ! empty( get_post_meta( $held, '_pdg_generations', true ) ), 'Content is generated and the product stays draft.' );

    // A product with a template still failing is not published by its other templates.
    $partial = retry_product( 'Partly failing book' );
    $queue = retry_queue( [ $partial ], [ 'product_description', 'product_short_description' ], false );
    update_post_meta( $partial, '_pdg_failure_product_short_description', [ 'attempts' => 1, 'retry_after' => time() + 3600, 'set_aside' => false, 'reason' => '', 'message' => 'x' ] );
    retry_run( $queue );
    retry_check( 'draft' === get_post_status( $partial ), 'Not published while a template is still failing.' );

    WP_CLI::success( 'retries: ' . $GLOBALS['pdg_retry_checks'] . ' assertions' );
} finally {
    remove_action( 'pdg_queue_fetch_data', $fetch );
    foreach ( $GLOBALS['pdg_retry_posts'] as $id ) {
        as_unschedule_all_actions( '', [], 'pdg_queue_' . $id );
        wp_delete_post( $id, true );
    }
    if ( ! empty( $manager ) ) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user( $manager );
    }
}
