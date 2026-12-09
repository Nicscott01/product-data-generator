<?php
/** Draft review contracts against the disposable WordPress site. */
if ( ! defined( 'PDG_COMPAT_TEST' ) || ! PDG_COMPAT_TEST || 'local' !== wp_get_environment_type() || ! isset( $GLOBALS['pdg_test_mode'] ) ) {
    throw new RuntimeException( 'Use the disposable site described in tests/README.md.' );
}

function check_draft( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
    ++$GLOBALS['pdg_draft_checks'];
}

function draft_request( $method, $path, array $params = [], $status = 200 ) {
    $request = new WP_REST_Request( $method, '/product-data-generator/v1' . $path );
    $request->set_query_params( $params );
    $response = rest_do_request( $request );
    check_draft( $status === $response->get_status(), "$method $path expected $status. Response: " . wp_json_encode( $response->get_data() ) );
    return $response->get_data();
}

$GLOBALS['pdg_draft_checks'] = 0;
wp_set_current_user( 1 );
$user = wp_get_current_user();
$had_cap = ! empty( $user->caps['pdg_review_drafts'] );
$user->add_cap( 'pdg_review_drafts' );
// Core HTTP authentication is verified separately over HTTP. Dispatch the
// remaining workflow in-process with the same application password status.
rest_application_password_collect_status( $user, [ 'uuid' => wp_generate_uuid4() ] );
$settings = get_option( 'pdg_settings', [] );
update_option( 'pdg_settings', [ 'draft_mode' => true, 'brand_voice' => 'Write warmly about artisan jewelry.' ] );
$product = new WC_Product_Simple();
$product->set_name( 'Silver cuff fixture' );
$product->set_status( 'publish' );
$product->set_description( 'Original description' );
$product_id = $product->save();
$product_path = '/drafts/' . $product_id;

try {
    $generated = draft_request( 'POST', $product_path . '/generate', [ 'fields' => [ 'description' ] ] )['drafts'];
    $listed = draft_request( 'GET', '/drafts', [ 'product_ids' => (string) $product_id, 'status' => 'pending' ] )['drafts'];
    check_draft( $generated === $listed && count( $listed ) === 1, 'A pending draft survives a new read.' );
    $draft = $listed[0];
    check_draft( 'description' === $draft['field'] && 'Original description' === $draft['live_text'], 'List pairs the draft with current live text.' );
    check_draft( $draft['draft_text'] !== $draft['live_text'] && 'Original description' === wc_get_product( $product_id )->get_description(), 'Generate leaves the live product intact.' );
    check_draft( 'anthropic' === $draft['provider'] && ! empty( $draft['model'] ) && ! empty( $draft['generated_at'] ), 'Draft records the actual provider, model and timestamp.' );
    $woocommerce_meta = ( new WC_Product_Simple( $product_id ) )->get_meta_data();
    check_draft( false === strpos( wp_json_encode( $woocommerce_meta ), $draft['id'] ), 'Ordinary WooCommerce product metadata does not expose the draft.' );

    $short = draft_request( 'POST', $product_path . '/generate', [ 'fields' => [ 'short_description' ] ] )['drafts'][0];
    wp_update_post( [ 'ID' => $product_id, 'post_excerpt' => 'Changed in WooCommerce' ] );
    $selection = [ 'draft_ids' => [ $draft['id'], $short['id'] ] ];
    $conflict = draft_request( 'POST', $product_path . '/approve', $selection, 409 );
    check_draft( 'pdg_stale_draft' === $conflict['code'] && $short['id'] === $conflict['data']['drafts'][0]['id'], 'Approval identifies the field with changed live content.' );
    check_draft( 'Original description' === wc_get_product( $product_id )->get_description(), 'A stale field prevents all writes in that approval.' );

    $publish = [ 'draft_ids' => [ $draft['id'] ] ];
    $approved = draft_request( 'POST', $product_path . '/approve', $publish )['drafts'][0];
    check_draft( 'approved' === $approved['status'] && $approved['draft_text'] === wc_get_product( $product_id )->get_description(), 'A selected, current field goes live.' );
    check_draft( $approved === draft_request( 'POST', $product_path . '/approve', $publish )['drafts'][0], 'Retrying a completed approval is idempotent.' );

    add_filter( 'product_data_generator_brand_voice', static function( $voice ) {
        return $voice . ' Lead with the workmanship.';
    } );
    $instruction = 'Mention that this cuff is handmade in Bali.';
    $regenerated = draft_request( 'POST', $product_path . '/generate', [
        'fields' => [ 'short_description' ],
        'instruction' => $instruction,
    ] )['drafts'][0];
    check_draft( $short['id'] !== $regenerated['id'] && $instruction === $regenerated['instruction'], 'Regeneration preserves the instruction with a new draft ID.' );
    $superseded = draft_request( 'GET', '/drafts', [ 'product_ids' => [ $product_id ], 'status' => 'superseded' ] )['drafts'];
    check_draft( [ $short['id'] ] === array_column( $superseded, 'id' ), 'Regeneration supersedes the previous draft for the field.' );
    $provider_requests = $GLOBALS['pdg_test_requests'];
    $last = end( $provider_requests )['body'];
    check_draft( false !== strpos( wp_json_encode( $last['messages'] ), $instruction ), 'Staff instruction reaches the provider.' );
    check_draft( false !== strpos( wp_json_encode( $last['system'] ), 'Write warmly about artisan jewelry. Lead with the workmanship.' ), 'The filtered site brand voice reaches the provider.' );

    $edited_text = '<em>Silver cuff</em> with a backslash \\ and a "quote".';
    $edited = draft_request( 'POST', $product_path . '/edit', [
        'draft_id' => $regenerated['id'],
        'text' => $edited_text . '<img src="photo.png" onerror="alert(1)">',
    ] )['drafts'][0];
    check_draft( 1 === $edited['editor_id'] && $edited['generated_text'] === $regenerated['generated_text'], 'The staff edit records its author and preserves the generated text.' );
    check_draft( $edited_text === substr( $edited['draft_text'], 0, strlen( $edited_text ) ) && false === strpos( $edited['draft_text'], 'onerror' ), 'The draft preserves allowed HTML and literal slashes while stripping unsafe attributes.' );
    check_draft( 'Changed in WooCommerce' === wc_get_product( $product_id )->get_short_description(), 'Editing a draft does not change live content.' );
    $rejected = draft_request( 'POST', $product_path . '/reject', [ 'draft_ids' => [ $regenerated['id'] ] ] )['drafts'][0];
    check_draft( 'rejected' === $rejected['status'] && $edited['draft_text'] === $rejected['draft_text'], 'Rejection retains the staff edit for history.' );
    $history = draft_request( 'GET', '/drafts', [ 'status' => 'rejected' ] )['drafts'];
    check_draft( in_array( $rejected['id'], array_column( $history, 'id' ), true ), 'The list can be filtered by status without product IDs.' );

    $legacy = draft_request( 'POST', '/generate/' . $product_id, [ 'template' => 'product_description', 'auto_save' => true ] );
    check_draft( ! empty( $legacy['draft_mode'] ) && 'pending' === $legacy['drafts'][0]['status'], 'Site draft mode takes precedence over legacy REST auto-save.' );
    check_draft( $approved['draft_text'] === wc_get_product( $product_id )->get_description(), 'Legacy REST cannot bypass approval.' );

    update_option( 'pdg_settings', [ 'draft_mode' => false ] );
    $result = ProductDataGenerator\generate_product_content( $product_id, 'product_short_description', [ 'draft_mode' => true, 'auto_save' => true ] );
    check_draft( ! empty( $result['draft_mode'] ) && 'Changed in WooCommerce' === wc_get_product( $product_id )->get_short_description(), 'A PHP caller can opt in to drafts on an auto-save site.' );

    update_option( 'pdg_settings', [ 'draft_mode' => true ] );
    $queue_id = wp_insert_post( [
        'post_type' => 'pdg_queue',
        'post_status' => 'pdg_pending',
        'post_title' => 'Draft queue fixture',
        'meta_input' => [
            '_pdg_query_args' => "['post__in' => [$product_id]]",
            '_pdg_template_config' => [ 'product_short_description' => [ 'enabled' => true, 'skip_if_generated' => true ] ],
            '_pdg_task_options' => [ 'fetch_data' => true, 'replace_image' => true, 'generate_content' => true ],
            '_pdg_post_actions' => [ 'change_post_status' => [ 'enabled' => true, 'status' => 'draft' ] ],
        ],
    ] );
    $queue = ProductDataGenerator\Queue\Queue_Processor::class;
    $preview = $queue::preview_queue( $queue_id );
    check_draft( 0 === $preview['total_generations'], 'Bulk preview skips current pending fields.' );
    wp_update_post( [ 'ID' => $product_id, 'post_excerpt' => 'Changed since the last draft' ] );
    check_draft( 1 === $queue::preview_queue( $queue_id )['total_generations'], 'Bulk preview picks up stale live content.' );
    add_action( 'pdg_queue_fetch_data', static function() {
        throw new RuntimeException( 'Draft queue ran a live pre-task.' );
    } );
    check_draft( true === $queue::start_queue( $queue_id ), 'The existing queue starts a draft run.' );
    update_option( 'pdg_settings', [ 'draft_mode' => false ] );
    update_option( 'pdg_draft_queue_not_before', time() + 60, false );
    $requests_before = count( $GLOBALS['pdg_test_requests'] );
    $queue::process_product( $queue_id, $product_id, 'product_short_description' );
    $group = 'pdg_queue_' . $queue_id;
    $deferred = as_get_scheduled_actions( [ 'hook' => $queue::HOOK_PROCESS_PRODUCT, 'group' => $group, 'status' => 'pending' ] );
    check_draft( 1 === count( $deferred ) && $requests_before === count( $GLOBALS['pdg_test_requests'] ), 'The queue reschedules a draft that arrives before its provider slot.' );
    delete_option( 'pdg_draft_queue_not_before' );
    $store = ActionScheduler::store();
    $action_id = array_key_first( $deferred );
    $store->log_execution( $action_id );
    $deferred[ $action_id ]->execute();
    $store->mark_complete( $action_id );
    $pending = draft_request( 'GET', '/drafts', [ 'product_ids' => [ $product_id ], 'status' => 'pending' ] )['drafts'];
    $new = array_column( $pending, null, 'field' )['short_description'];
    check_draft( $new['id'] !== $result['drafts'][0]['id'] && ! $new['stale'], 'Bulk processing replaces the stale draft.' );
    check_draft( 'Changed since the last draft' === get_post_field( 'post_excerpt', $product_id, 'raw' ) && 'publish' === get_post_status( $product_id ), 'A running draft queue preserves live content and status even after the setting changes.' );

    $rank_keys = [ 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword' ];
    $yoast_keys = [ '_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_focuskw' ];
    $expected_plugin = getenv( 'PDG_TEST_SEO' ) ?: 'rank-math';
    foreach ( array_merge( $rank_keys, $yoast_keys ) as $key ) {
        update_post_meta( $product_id, $key, 'Existing ' . $key );
    }
    $fields = [ 'meta_title', 'meta_description', 'focus_keyword' ];
    if ( 'none' === $expected_plugin ) {
        draft_request( 'POST', $product_path . '/generate', [ 'fields' => $fields ], 422 );
    } else {
        $seo = draft_request( 'POST', $product_path . '/generate', [ 'fields' => $fields ] )['drafts'];
        $active = 'rank-math' === $expected_plugin ? $rank_keys : $yoast_keys;
        $inactive = 'rank-math' === $expected_plugin ? $yoast_keys : $rank_keys;
        check_draft( array_column( $seo, 'live_text' ) === array_map( function( $key ) { return 'Existing ' . $key; }, $active ), 'SEO drafts read the active plugin metadata.' );
        $title = $seo[0];
        $edited_title = 'Hand-hammered cuff "Constellation"';
        draft_request( 'POST', $product_path . '/edit', [ 'draft_id' => $title['id'], 'text' => $edited_title ] );
        draft_request( 'POST', $product_path . '/approve', [ 'draft_ids' => [ $title['id'] ] ] );
        check_draft( $edited_title === get_post_meta( $product_id, $active[0], true ), 'Approving the edited title writes the active SEO key.' );
        check_draft( 'Existing ' . $active[1] === get_post_meta( $product_id, $active[1], true ), 'An unselected SEO description stays live.' );
        draft_request( 'POST', $product_path . '/approve', [ 'draft_ids' => array_column( array_slice( $seo, 1 ), 'id' ) ] );
        check_draft( 'Fixture description' === get_post_meta( $product_id, $active[1], true ) && 'fixture book' === get_post_meta( $product_id, $active[2], true ), 'Description and focus keyword use the active SEO keys.' );
        foreach ( $inactive as $key ) {
            check_draft( 'Existing ' . $key === get_post_meta( $product_id, $key, true ), 'Inactive SEO metadata stays unchanged.' );
        }
    }

    $attachments = [];
    $png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+nm5sAAAAASUVORK5CYII=' );
    foreach ( [ 'featured', 'gallery' ] as $view ) {
        $upload = wp_upload_bits( "pdg-$view.png", null, $png );
        check_draft( ! $upload['error'], 'A local fixture image can be uploaded.' );
        $attachment = wp_insert_attachment( [
            'post_title' => "PDG $view fixture",
            'post_mime_type' => 'image/png',
            'guid' => $upload['url'],
        ], $upload['file'], $product_id, true );
        check_draft( ! is_wp_error( $attachment ), 'Fixture image is in the media library.' );
        update_post_meta( $attachment, '_wp_attachment_image_alt', "Live $view text" );
        $attachments[] = $attachment;
    }
    $product = wc_get_product( $product_id );
    $product->set_image_id( $attachments[0] );
    $product->set_gallery_image_ids( $attachments );
    $product->save();
    $alts = draft_request( 'POST', $product_path . '/generate', [ 'fields' => [ 'image_alt' ] ] )['drafts'];
    check_draft( $attachments === array_column( $alts, 'attachment_id' ), 'Featured and gallery images get one draft each, including a shared featured/gallery ID.' );
    $provider_requests = $GLOBALS['pdg_test_requests'];
    $last = end( $provider_requests )['body'];
    check_draft( in_array( 'image', array_column( $last['messages'][0]['content'], 'type' ), true ), 'Alt text generation sends the actual image to the model.' );
    check_draft( 'Live featured text' === get_post_meta( $attachments[0], '_wp_attachment_image_alt', true ), 'Alt text stays live until approved.' );
    draft_request( 'POST', $product_path . '/approve', [ 'draft_ids' => [ $alts[0]['id'] ] ] );
    check_draft( $alts[0]['draft_text'] === get_post_meta( $attachments[0], '_wp_attachment_image_alt', true ), 'Approving alt text updates the selected attachment.' );
    check_draft( 'Live gallery text' === get_post_meta( $attachments[1], '_wp_attachment_image_alt', true ), 'The other attachment still has its original alt text.' );
    $product->set_gallery_image_ids( [] );
    $product->save();
    draft_request( 'POST', $product_path . '/approve', [ 'draft_ids' => [ $alts[1]['id'] ] ], 409 );

    $concurrent_edit = static function( $response, $args, $url ) use ( $product_id ) {
        if ( false !== strpos( $url, '/messages' ) ) {
            wp_update_post( [ 'ID' => $product_id, 'post_excerpt' => 'Edited during generation' ] );
        }
        return $response;
    };
    add_filter( 'pre_http_request', $concurrent_edit, 5, 3 );
    try {
        $in_flight = draft_request( 'POST', $product_path . '/generate', [ 'fields' => [ 'short_description' ] ] )['drafts'][0];
    } finally {
        remove_filter( 'pre_http_request', $concurrent_edit, 5 );
    }
    check_draft( $in_flight['stale'] && 'Edited during generation' === $in_flight['live_text'], 'A live change during the model request makes its result stale.' );
    draft_request( 'POST', $product_path . '/approve', [ 'draft_ids' => [ $in_flight['id'] ] ], 409 );

    $interrupted = draft_request( 'POST', $product_path . '/generate', [ 'fields' => [ 'description' ] ] )['drafts'][0];
    draft_request( 'POST', $product_path . '/edit', [ 'draft_id' => $interrupted['id'], 'text' => '<strong>Published text</strong>' ] );
    $interrupt = static function( $post_id ) use ( $product_id ) {
        if ( $post_id === $product_id ) {
            throw new RuntimeException( 'Test interruption after live write' );
        }
    };
    add_action( 'post_updated', $interrupt );
    $selection = [ 'draft_ids' => [ $interrupted['id'] ] ];
    $caught = false;
    try {
        draft_request( 'POST', $product_path . '/approve', $selection );
    } catch ( RuntimeException $error ) {
        $caught = 'Test interruption after live write' === $error->getMessage();
    } finally {
        remove_action( 'post_updated', $interrupt );
    }
    check_draft( $caught && '<strong>Published text</strong>' === get_post_field( 'post_content', $product_id, 'raw' ), 'The fixture interrupts approval after WordPress writes the live field.' );
    $recovered = draft_request( 'POST', $product_path . '/approve', $selection )['drafts'][0];
    check_draft( 'approved' === $recovered['status'], 'A retry finishes recording the approval after an interrupted live write.' );
} finally {
    foreach ( $attachments ?? [] as $attachment_id ) {
        wp_delete_attachment( $attachment_id, true );
    }
    if ( isset( $queue_id ) ) {
        $queue::pause_queue( $queue_id );
        wp_delete_post( $queue_id, true );
    }
    delete_option( 'pdg_draft_queue_not_before' );
    wp_delete_post( $product_id, true );
    update_option( 'pdg_settings', $settings );
    if ( ! $had_cap ) {
        $user->remove_cap( 'pdg_review_drafts' );
    }
}
echo "PASS draft contracts ({$GLOBALS['pdg_draft_checks']} assertions)\n";
