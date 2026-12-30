<?php
/**
 * Product picks, old queues, Generate/Apply, cleaning and permissions, against the disposable site.
 * Run: PDG_TEST_MODE=success wp --path=/disposable/site eval-file tests/products.php
 */
if ( ! defined( 'PDG_COMPAT_TEST' ) || ! PDG_COMPAT_TEST || 'local' !== wp_get_environment_type() || ! isset( $GLOBALS['pdg_test_mode'] ) ) {
    throw new RuntimeException( 'Use the disposable site described in tests/README.md.' );
}

use ProductDataGenerator\Queue\Queue_Admin;
use ProductDataGenerator\Queue\Queue_Cron;
use ProductDataGenerator\Queue\Queue_Processor;

function pick_check( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( 'FAIL: ' . $message );
    }
    $GLOBALS['pdg_pick_checks'] = ( $GLOBALS['pdg_pick_checks'] ?? 0 ) + 1;
}
function pick_product( $name, array $props = [] ) {
    $product = new WC_Product_Simple();
    $product->set_name( $name );
    $product->set_status( $props['status'] ?? 'publish' );
    $product->set_stock_status( $props['stock'] ?? 'instock' );
    $product->set_category_ids( $props['categories'] ?? [] );
    $product->set_description( 'Original description' );
    $product->set_short_description( 'Original excerpt' );
    $id = $product->save();
    if ( isset( $props['shelf'] ) ) {
        update_post_meta( $id, 'pdg_shelf', wp_slash( $props['shelf'] ) );
    }
    $GLOBALS['pdg_pick_posts'][] = $id;
    return $id;
}
/** Save a queue the way the edit screen does. */
function pick_queue( array $post ) {
    $id = wp_insert_post( [ 'post_type' => 'pdg_queue', 'post_status' => 'pdg_pending', 'post_title' => 'PDG picks fixture' ] );
    $GLOBALS['pdg_pick_posts'][] = $id;
    pick_save( $id, $post );
    return $id;
}
function pick_save( $queue_id, array $post ) {
    $_POST = wp_slash( $post + [
        'pdg_queue_nonce'           => wp_create_nonce( 'pdg_queue_meta' ),
        'pdg_templates'             => [ 'product_description' => [ 'enabled' => '1' ] ],
        'pdg_task_generate_content' => '1',
        // These fixtures already have text; bulk.php covers leaving it alone.
        'pdg_replace_text'          => '1',
    ] );
    Queue_Admin::save_queue_meta( $queue_id, get_post( $queue_id ) );
    $_POST = [];
}
/** Product IDs a queue would process, or the error code. */
function pick_found( array $picks ) {
    $preview = Queue_Processor::preview_queue( pick_queue( [ 'pdg_picks' => $picks ] ) );
    if ( is_wp_error( $preview ) ) {
        return $preview->get_error_code();
    }
    $ids = array_column( $preview['preview_products'], 'id' );
    sort( $ids );
    return $ids;
}
function pick_sorted( array $ids ) {
    sort( $ids );
    return $ids;
}
function pick_render( $queue_id ) {
    ob_start();
    Queue_Admin::render_query_metabox( get_post( $queue_id ) );
    return ob_get_clean();
}
function pick_ajax( $action, array $post ) {
    $_POST = wp_slash( $post );
    $_REQUEST = $_POST;
    $die = static function() {
        return static function() {
            // An Error, so the handler's own catch of exceptions does not swallow it.
            throw new Error( 'pdg-ajax-die' );
        };
    };
    add_filter( 'wp_doing_ajax', '__return_true' );
    add_filter( 'wp_die_ajax_handler', $die );
    add_filter( 'wp_die_handler', $die );
    ob_start();
    try {
        do_action( 'wp_ajax_' . $action );
    } catch ( Error $e ) {
        if ( 'pdg-ajax-die' !== $e->getMessage() ) {
            throw $e;
        }
    } finally {
        $body = ob_get_clean();
        remove_filter( 'wp_doing_ajax', '__return_true' );
        remove_filter( 'wp_die_ajax_handler', $die );
        remove_filter( 'wp_die_handler', $die );
        $_POST = $_REQUEST = [];
    }
    return json_decode( $body, true );
}
function pick_box( $action, $product_id, $template, array $extra = [] ) {
    return pick_ajax( $action, $extra + [
        'nonce'       => wp_create_nonce( 'pdg_generate_nonce' ),
        'product_id'  => $product_id,
        'template_id' => $template,
    ] );
}
function pick_snapshot( $product_id ) {
    clean_post_cache( $product_id );
    return [
        get_post_field( 'post_content', $product_id, 'raw' ),
        get_post_field( 'post_excerpt', $product_id, 'raw' ),
        get_post_meta( $product_id, '_yoast_wpseo_title', true ),
        get_post_meta( $product_id, '_yoast_wpseo_metadesc', true ),
        get_post_meta( $product_id, '_yoast_wpseo_focuskw', true ),
        get_post_meta( $product_id, 'rank_math_title', true ),
        get_post_meta( $product_id, '_pdg_generations', true ),
    ];
}

wp_set_current_user( 1 );
$GLOBALS['pdg_pick_posts'] = [];
$terms = [];
$settings = get_option( 'pdg_settings', null );
update_option( 'pdg_settings', [ 'draft_mode' => false ] );
if ( ! class_exists( 'WPSEO_Meta' ) && ! defined( 'RANK_MATH_VERSION' ) ) {
    class WPSEO_Meta {}
}
$dirty = 'Clean words<script>alert(1)</script><img src="x.png" onerror="alert(2)">';
$answer = static function( $response, $args, $url ) use ( &$dirty ) {
    if ( null !== $dirty && is_array( $response ) && false !== strpos( $url, '/messages' ) ) {
        $data = json_decode( $response['body'], true );
        $data['content'][0]['text'] = $dirty;
        $response['body'] = wp_json_encode( $data );
    }
    return $response;
};
add_filter( 'pre_http_request', $answer, 20, 3 );

try {
    // Picking products: each field and a combination.
    $term = wp_insert_term( 'PDG picks ' . wp_generate_password( 6, false ), 'product_cat' );
    $terms[] = $term['term_id'];
    $child = wp_insert_term( 'PDG child ' . wp_generate_password( 6, false ), 'product_cat', [ 'parent' => $term['term_id'] ] );
    $terms[] = $child['term_id'];
    $a = pick_product( 'Pick A', [ 'categories' => [ $term['term_id'] ], 'shelf' => 'O\'Brien "top" \\ shelf' ] );
    $b = pick_product( 'Pick B', [ 'categories' => [ $child['term_id'] ], 'stock' => 'outofstock' ] );
    $c = pick_product( 'Pick C', [ 'status' => 'draft', 'shelf' => 'two' ] );

    pick_check( 'no_picks' === pick_found( [] ), 'An empty pick selects nothing.' );
    pick_check( 'no_picks' === pick_found( [ 'limit' => '5' ] ), 'A limit alone selects nothing.' );
    pick_check( 'no_picks' === Queue_Processor::start_queue( pick_queue( [ 'pdg_picks' => [] ] ) )->get_error_code(), 'An empty pick cannot start.' );
    pick_check( pick_sorted( [ $a, $b ] ) === pick_found( [ 'categories' => [ $term['term_id'] ] ] ), 'Category includes subcategories, published only by default.' );
    pick_check( pick_sorted( [ $a, $c ] ) === pick_found( [ 'statuses' => [ 'publish', 'draft' ], 'ids' => [ $a, $c ] ] ), 'Product IDs with statuses.' );
    pick_check( [ $a ] === pick_found( [ 'ids' => [ $a, $c ] ] ), 'No status ticked means published.' );
    pick_check( in_array( $c, pick_found( [ 'statuses' => [ 'draft' ] ] ), true ), 'Status alone picks that status.' );
    pick_check( [ $b ] === pick_found( [ 'stock' => 'outofstock', 'ids' => [ $a, $b ] ] ), 'Stock status.' );
    pick_check( [ $a ] === pick_found( [ 'meta_key' => 'pdg_shelf', 'meta_value' => 'O\'Brien "top" \\ shelf' ] ), 'Custom field equals keeps quotes and backslashes.' );
    pick_check( [ $c ] === pick_found( [ 'statuses' => [ 'draft' ], 'meta_key' => 'pdg_shelf', 'meta_value' => 'two', 'stock' => 'instock' ] ), 'Fields combine.' );
    pick_check( 'no_products' === pick_found( [ 'categories' => [ 999999 ] ] ), 'A deleted category matches nothing.' );
    pick_check( 'incomplete_picks' === pick_found( [ 'statuses' => [ 'publish' ], 'meta_value' => 'two' ] ), 'A value without a field name is refused, not ignored.' );
    $broken = pick_queue( [ 'pdg_picks' => [ 'statuses' => [ 'publish' ] ] ] );
    update_post_meta( $broken, '_pdg_product_picks', [ 'statuses' => [ 'publish' ], 'ids' => [ 'abc' ] ] );
    pick_check( 'invalid_picks' === Queue_Processor::preview_queue( $broken )->get_error_code(), 'A stored filter that reads as empty is refused, not widened.' );

    foreach ( [
        'a junk ID'          => [ 'statuses' => [ 'draft' ], 'ids' => [ 'abc' ] ],
        'a mix of IDs'       => [ 'ids' => [ $a, 'abc' ] ],
        'a negative ID'      => [ 'ids' => [ '-' . $a ] ],
        'a text category'    => [ 'statuses' => [ 'publish' ], 'categories' => 'books' ],
        'an unknown status'  => [ 'statuses' => [ 'publish', 'sold' ] ],
        'an unknown stock'   => [ 'statuses' => [ 'publish' ], 'stock' => 'some' ],
        'a zero limit'       => [ 'statuses' => [ 'publish' ], 'limit' => '0' ],
        'an unknown field'   => [ 'statuses' => [ 'publish' ], 'tag' => 'x' ],
    ] as $case => $input ) {
        $invalid = pick_queue( [ 'pdg_picks' => $input ] );
        $preview = Queue_Processor::preview_queue( $invalid );
        $start = Queue_Processor::start_queue( $invalid );
        pick_check( is_wp_error( $preview ) && 'invalid_picks' === $preview->get_error_code() && is_wp_error( $start ) && 'invalid_picks' === $start->get_error_code(), "Saving $case keeps the queue unrunnable." );
        pick_check( false !== strpos( pick_render( $invalid ), 'not valid' ), "The queue screen says why: $case." );
        Queue_Processor::pause_queue( $invalid ); // Only does something if it wrongly started.
    }
    pick_save( $invalid, [ 'pdg_picks' => [ 'ids' => [ $a ] ] ] );
    pick_check( ! is_wp_error( Queue_Processor::preview_queue( $invalid ) ), 'Saving valid picks makes it runnable again.' );
    update_post_meta( $invalid, '_pdg_product_picks', [ 'ids' => [ $a, 'abc' ] ] );
    $preview = Queue_Processor::preview_queue( $invalid );
    pick_check( is_wp_error( $preview ) && 'invalid_picks' === $preview->get_error_code(), 'A stored mix of valid and invalid values is refused.' );

    $limited = pick_queue( [ 'pdg_picks' => [ 'ids' => [ $b, $a ], 'limit' => '1' ] ] );
    $preview = Queue_Processor::preview_queue( $limited );
    pick_check( 1 === $preview['product_count'] && $b === (int) $preview['preview_products'][0]['id'], 'Limit takes picked IDs in the order picked.' );
    pick_check( true === Queue_Processor::start_queue( $limited ), 'A picked queue starts.' );
    pick_check( [ $b ] === array_column( get_post_meta( $limited, '_pdg_work_items', true ), 'product_id' ), 'Start processes what Preview counted.' );
    Queue_Processor::pause_queue( $limited );

    // The picker on the queue screen finds drafts by name and SKU, not only by ID.
    $draft = new WC_Product_Simple( $c );
    $draft->set_sku( 'PDG-DRAFT-' . $c );
    $draft->save();
    preg_match( '/data-action="([^"]+)"[^>]*data-sortable/', pick_render( $limited ), $picker );
    foreach ( [ 'name' => 'Pick C', 'SKU' => 'PDG-DRAFT-' . $c ] as $by => $term ) {
        $_GET['term'] = $term;
        $found = pick_ajax( $picker[1], [ 'security' => wp_create_nonce( 'search-products' ) ] );
        pick_check( isset( $found[ $c ] ), "The picker finds a draft by $by." );
    }
    unset( $_GET['term'] );

    // Old queues wait for a person. Their text is shown and kept, never read as a selection.
    $code = "[ 'post__in' => [ $a ],\n  'post_status' => 'O\\'Brien' ]";
    $old = pick_queue( [ 'pdg_query_args' => $code, 'pdg_picks' => [] ] );
    pick_check( '' === get_post_meta( $old, '_pdg_query_args', true ), 'A posted code box is not stored.' );
    update_post_meta( $old, '_pdg_query_args', wp_slash( $code ) );
    pick_check( 'choose_products_again' === Queue_Processor::preview_queue( $old )->get_error_code(), 'Old queue: preview refused.' );
    pick_check( 'choose_products_again' === Queue_Processor::start_queue( $old )->get_error_code(), 'Old queue: start refused.' );
    update_post_meta( $old, '_pdg_cron_settings', [ 'enabled' => true, 'interval_minutes' => 15 ] );
    Queue_Cron::run_scheduled_queue( $old );
    pick_check( false !== stripos( get_post_meta( $old, '_pdg_cron_last_result', true ), 'choose products again' ), 'Old queue: schedule refused and says why.' );
    wp_update_post( [ 'ID' => $old, 'post_status' => 'pdg_processing' ] );
    update_post_meta( $old, '_pdg_work_items', [ [ 'product_id' => $a, 'template_id' => 'product_description' ] ] );
    $before = pick_snapshot( $a );
    Queue_Processor::process_product( $old, $a, 'product_description' );
    pick_check( $before === pick_snapshot( $a ) && 'pdg_paused' === get_post_status( $old ), 'Old queue: work already scheduled stops.' );
    $screen = pick_render( $old );
    pick_check( false !== stripos( $screen, 'choose products again' ) && false !== strpos( $screen, esc_textarea( $code ) ) && false !== strpos( $screen, 'readonly' ) && false === strpos( $screen, 'name="pdg_query_args"' ), 'Old queue shows its text read-only.' );
    pick_save( $old, [ 'pdg_picks' => [] ] );
    pick_check( 'choose_products_again' === Queue_Processor::start_queue( $old )->get_error_code(), 'Saving without picks keeps the old-queue state.' );
    pick_save( $old, [ 'pdg_picks' => [ 'ids' => [ $a ] ] ] );
    pick_check( true === Queue_Processor::start_queue( $old ), 'Picking products again turns it back on.' );
    Queue_Processor::pause_queue( $old );
    pick_check( $code === get_post_meta( $old, '_pdg_query_args', true ), 'Old text is kept unchanged.' );
    // Plugin code never evaluates strings as PHP.
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( PRODUCT_DATA_GENERATOR_PLUGIN_DIR . 'includes' ) );
    foreach ( new RegexIterator( $files, '/\.php$/' ) as $file ) {
        $tokens = array_column( array_filter( token_get_all( file_get_contents( $file ) ), 'is_array' ), 0 );
        pick_check( ! in_array( T_EVAL, $tokens, true ), 'No eval in ' . $file->getFilename() );
    }

    // Generate writes nothing for built-in fields.
    update_post_meta( $a, '_yoast_wpseo_title', 'Existing title' );
    $before = pick_snapshot( $a );
    $hooked = [];
    $listen = static function( $content, $template ) use ( &$hooked ) {
        $hooked[] = $template;
    };
    add_action( 'product_data_generator_content_generated', $listen, 10, 2 );
    foreach ( [ 'product_description', 'product_short_description' ] as $template ) {
        $reply = pick_box( 'pdg_generate_content', $a, $template );
        pick_check( $reply['success'] && ! empty( $reply['data']['needs_apply'] ), "Generate returns text to apply: $template." );
        pick_check( false !== strpos( $reply['data']['content'], 'Clean words' ) && false === strpos( $reply['data']['content'], '<script' ) && false === strpos( $reply['data']['content'], 'onerror' ), "Generated text is cleaned: $template." );
    }
    $dirty = '```json' . "\n" . wp_json_encode( [ 'meta_title' => 'New <script>x</script>title', 'meta_description' => 'New description', 'focus_keyword' => 'new "keyword"' ] ) . "\n```";
    $reply = pick_box( 'pdg_generate_content', $a, 'product_seo' );
    $seo = json_decode( $reply['data']['content'], true );
    pick_check( 'New title' === $seo['meta_title'] && 'new "keyword"' === $seo['focus_keyword'], 'SEO answer is JSON with each value cleaned.' );
    $requests = $GLOBALS['pdg_test_requests'];
    pick_check( false !== strpos( wp_json_encode( end( $requests )['body']['system'] ), 'JSON object' ), 'The product box asks for SEO JSON.' );
    pick_check( $before === pick_snapshot( $a ), 'Generate leaves fields and generated markers unchanged.' );
    pick_check( [] === $hooked, 'Built-in Generate does not fire the save hook.' );
    $dirty = 'Plain prose, not JSON';
    pick_check( false === pick_box( 'pdg_generate_content', $a, 'product_seo' )['success'], 'SEO prose is reported, not offered.' );

    // Apply writes one cleaned field and records it.
    $dirty_text = 'Typed "text" \\ here<script>alert(1)</script><img src="x.png" onerror="alert(2)">';
    $reply = pick_box( 'pdg_apply_content', $a, 'product_short_description', [ 'content' => $dirty_text ] );
    $after = pick_snapshot( $a );
    pick_check( $reply['success'] && $after[1] === $reply['data']['content'], 'Apply returns what it saved.' );
    pick_check( 0 === strpos( $after[1], 'Typed "text" \\ here' ) && false === strpos( $after[1], '<script' ) && false === strpos( $after[1], 'onerror' ), 'Apply saves cleaned text.' );
    pick_check( $after[0] === $before[0] && $after[2] === $before[2], 'Apply changes only that field.' );
    pick_check( isset( $after[6]['product_short_description'] ) && ! isset( $after[6]['product_description'] ), 'Apply records generated for that field.' );
    pick_check( pick_box( 'pdg_apply_content', $a, 'product_description', [ 'content' => $dirty_text ] )['success'] && false === strpos( pick_snapshot( $a )[0], 'onerror' ), 'Apply saves the description.' );
    pick_check( pick_box( 'pdg_apply_content', $a, 'product_seo', [ 'content' => wp_json_encode( $seo ) ] )['success'], 'Apply saves SEO.' );
    $after = pick_snapshot( $a );
    pick_check( 'New title' === ( defined( 'RANK_MATH_VERSION' ) ? $after[5] : $after[2] ), 'SEO title reaches the active SEO plugin.' );
    pick_check( false === pick_box( 'pdg_apply_content', $a, 'product_seo', [ 'content' => 'not json' ] )['success'], 'Apply refuses SEO that is not JSON.' );
    $held = pick_snapshot( $a );
    pick_check( false === pick_box( 'pdg_apply_content', $a, 'product_description', [ 'content' => '  <script></script> ' ] )['success'] && $held === pick_snapshot( $a ), 'Apply never blanks a field.' );
    pick_check( false === pick_box( 'pdg_apply_content', $a, 'book_genre', [ 'content' => 'x' ] )['success'], 'Apply is for built-in fields only.' );
    $refused = pick_ajax( 'pdg_apply_content', [ 'nonce' => 'bad', 'product_id' => $a, 'template_id' => 'product_description', 'content' => 'x' ] );
    pick_check( empty( $refused['success'] ) && $held === pick_snapshot( $a ), 'Apply needs a nonce.' );
    update_option( 'pdg_settings', [ 'draft_mode' => true ] );
    pick_check( false === pick_box( 'pdg_apply_content', $a, 'product_description', [ 'content' => 'x' ] )['success'] && $held === pick_snapshot( $a ), 'Apply cannot bypass draft review.' );
    update_option( 'pdg_settings', [ 'draft_mode' => false ] );

    // Two saves that both loaded the product before either wrote keep both fields.
    $first = wc_get_product( $b );
    $second = wc_get_product( $b );
    ProductDataGenerator\Auto_Save_Handler::write( 'product_description', $first, 'New description' );
    ProductDataGenerator\Auto_Save_Handler::write( 'product_short_description', $second, 'New excerpt' );
    $both = pick_snapshot( $b );
    pick_check( 'New description' === $both[0] && 'New excerpt' === $both[1], 'A save writes only its own field.' );

    // A write the database refuses is an error and is not recorded.
    $held_b = pick_snapshot( $b );
    add_filter( 'wp_insert_post_empty_content', '__return_true' );
    $failed = pick_box( 'pdg_apply_content', $b, 'product_description', [ 'content' => 'Never stored' ] );
    remove_filter( 'wp_insert_post_empty_content', '__return_true' );
    pick_check( false === $failed['success'] && $held_b === pick_snapshot( $b ), 'A failed write is reported and not marked generated.' );

    // Apply answers with the SEO values it saved and no others, so the editor keeps unsaved text.
    $partial = pick_box( 'pdg_apply_content', $b, 'product_seo', [ 'content' => wp_json_encode( [ 'meta_title' => 'Only a title' ] ) ] );
    pick_check( $partial['success'] && [ 'meta_title' ] === array_keys( $partial['data']['seo'] ) && [ 'meta_title' ] === array_keys( $partial['data']['meta_keys'] ), 'Apply returns only the saved SEO keys.' );

    // A role with product editing but no right to this product.
    add_role( 'pdg_own_products', 'PDG own products', [ 'read' => true, 'edit_products' => true ] );
    $limited_user = wp_insert_user( [ 'user_login' => 'pdg-own', 'user_pass' => wp_generate_password(), 'role' => 'pdg_own_products' ] );
    wp_set_current_user( $limited_user );
    pick_check( current_user_can( 'edit_products' ) && ! current_user_can( 'edit_post', $a ), 'Fixture role cannot edit this product.' );
    pick_check( false === pick_box( 'pdg_apply_content', $a, 'product_description', [ 'content' => 'x' ] )['success'] && $held === pick_snapshot( $a ), 'Apply needs edit rights on the product.' );
    $request = new WP_REST_Request( 'POST', '/product-data-generator/v1/generate/' . $a );
    $request->set_param( 'auto_save', true );
    pick_check( 403 === rest_do_request( $request )->get_status() && $held === pick_snapshot( $a ), 'REST generate needs edit rights on the product.' );
    wp_set_current_user( 1 );
    $routes = array_keys( rest_get_server()->get_routes() );
    pick_check( ! preg_grep( '#^/product-data-generator/v1/(product|prompt)/#', $routes ), 'The unused routes are gone.' );

    // Every built-in write is cleaned.
    $dirty = 'Queued words<script>alert(1)</script><img src="x.png" onerror="alert(2)">';
    $queue = pick_queue( [ 'pdg_picks' => [ 'ids' => [ $a ] ], 'pdg_templates' => [ 'product_description' => [ 'enabled' => '1' ], 'product_short_description' => [ 'enabled' => '1' ] ] ] );
    wp_set_current_user( 0 ); // Workers run with no user, so core's own filtering cannot be relied on.
    kses_remove_filters();
    pick_check( true === Queue_Processor::start_queue( $queue ), 'Queue starts.' );
    foreach ( [ 'product_description', 'product_short_description' ] as $template ) {
        Queue_Processor::process_product( $queue, $a, $template );
    }
    $after = pick_snapshot( $a );
    foreach ( [ $after[0], $after[1] ] as $text ) {
        pick_check( false !== strpos( $text, 'Queued words' ) && false === strpos( $text, '<script' ) && false === strpos( $text, 'onerror' ), 'A queue run saves cleaned text.' );
    }
    Queue_Processor::pause_queue( $queue );
    $result = ProductDataGenerator\generate_product_content( $a, 'product_description', [ 'auto_save' => true ] );
    pick_check( false === strpos( $result['content'] . pick_snapshot( $a )[0], 'onerror' ) && false === strpos( pick_snapshot( $a )[0], '<script' ), 'PHP and REST auto-save are cleaned.' );
    wp_set_current_user( 1 );
    remove_action( 'product_data_generator_content_generated', $listen, 10 );

    WP_CLI::success( 'products: ' . $GLOBALS['pdg_pick_checks'] . ' assertions' );
} finally {
    remove_filter( 'pre_http_request', $answer, 20 );
    wp_set_current_user( 1 );
    foreach ( $GLOBALS['pdg_pick_posts'] as $id ) {
        as_unschedule_all_actions( '', [], 'pdg_queue_' . $id );
        as_unschedule_all_actions( '', [], 'pdg_cron_queue_' . $id );
        wp_delete_post( $id, true );
    }
    foreach ( array_reverse( $terms ) as $term_id ) {
        wp_delete_term( $term_id, 'product_cat' );
    }
    if ( ! empty( $limited_user ) ) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
        wp_delete_user( $limited_user );
        remove_role( 'pdg_own_products' );
    }
    null === $settings ? delete_option( 'pdg_settings' ) : update_option( 'pdg_settings', $settings );
}
