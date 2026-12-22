<?php
/**
 * Offline HTTP fixtures for the official Anthropic provider.
 * Copy to a disposable site's mu-plugins directory; never enable on a real site.
 */
if ( ! defined( 'PDG_COMPAT_TEST' ) || true !== PDG_COMPAT_TEST || 'local' !== wp_get_environment_type() ) {
    return;
}

$pdg_test_mode = getenv( 'PDG_TEST_MODE' ) ?: 'success';
if ( isset( $_SERVER['HTTP_X_PDG_TEST_MODE'] ) ) {
    $pdg_test_mode = $_SERVER['HTTP_X_PDG_TEST_MODE'];
}
$GLOBALS['pdg_test_mode'] = $pdg_test_mode;
$GLOBALS['pdg_test_requests'] = [];
$GLOBALS['pdg_test_model_contexts'] = [];
$GLOBALS['pdg_test_temperature_contexts'] = [];
if ( ! in_array( $pdg_test_mode, [ 'missing-credentials', 'missing-provider' ], true ) ) {
    // Deliberately invalid fixture value. All HTTP is intercepted below.
    define( 'ANTHROPIC_API_KEY', 'pdg-offline-fixture-not-a-real-credential' );
}

if ( 'missing-provider' === $pdg_test_mode ) {
    add_filter( 'option_active_plugins', function( $plugins ) {
        return array_values( array_diff( $plugins, [ 'ai-provider-for-anthropic/plugin.php' ] ) );
    } );
}

add_filter( 'pre_http_request', function( $preempt, $args, $url ) use ( $pdg_test_mode ) {
    // Block every unexpected external request (including mail/update telemetry).
    if ( 0 !== strpos( $url, 'https://api.anthropic.com/v1/' ) ) {
        return new WP_Error( 'pdg_test_network_blocked', 'External HTTP is disabled in the compatibility test.' );
    }
    $body = isset( $args['body'] ) ? json_decode( $args['body'], true ) : null;
    $GLOBALS['pdg_test_requests'][] = [ 'url' => $url, 'body' => $body ];
    $status = 200;
    if ( false !== strpos( $url, '/models' ) ) {
        $data = [ 'data' => [
            // A newer release than any the plugin knows; the provider sorts it first.
            [ 'id' => 'claude-sonnet-6', 'type' => 'model', 'display_name' => 'Fixture Newer Model' ],
            [ 'id' => 'claude-sonnet-5-6', 'type' => 'model', 'display_name' => 'Fixture Sonnet' ],
            [ 'id' => 'claude-haiku-4-5-20251001', 'type' => 'model', 'display_name' => 'Fixture Haiku' ],
        ], 'has_more' => false ];
        if ( 'unavailable-model' === $pdg_test_mode ) {
            $data['data'] = [];
        }
        if ( 'invalid-credentials' === $pdg_test_mode || 'missing-credentials' === $pdg_test_mode ) {
            $status = 401;
            $data = [ 'type' => 'error', 'error' => [ 'type' => 'authentication_error', 'message' => 'Invalid API key. Check Settings > Connectors.' ] ];
        }
    } elseif ( false !== strpos( $url, '/messages' ) ) {
        $parts = $body['messages'][0]['content'] ?? [];
        $text = in_array( 'image', array_column( $parts, 'type' ), true )
            ? 'A wide silver cuff with a hammered finish.'
            : '{"meta_title":"Fixture title","meta_description":"Fixture description","focus_keyword":"fixture book"}';
        $data = [
            'id' => 'msg_pdg_fixture', 'type' => 'message', 'role' => 'assistant',
            'model' => $body['model'], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
            'content' => [ [ 'type' => 'text', 'text' => $text ] ],
            'usage' => [ 'input_tokens' => 10, 'output_tokens' => 20 ],
        ];
        if ( 'generation-401' === $pdg_test_mode ) {
            $status = 401;
            $data = [ 'type' => 'error', 'error' => [ 'type' => 'authentication_error', 'message' => 'Credential rejected. Check Settings > Connectors.' ] ];
        } elseif ( 'generation-500' === $pdg_test_mode ) {
            $status = 500;
            $data = [ 'type' => 'error', 'error' => [ 'type' => 'api_error', 'message' => 'Fixture upstream failure.' ] ];
        }
    } else {
        return new WP_Error( 'pdg_test_unexpected_endpoint', 'Unexpected provider endpoint.' );
    }
    return [ 'headers' => [ 'content-type' => 'application/json' ], 'body' => wp_json_encode( $data ),
        'response' => [ 'code' => $status, 'message' => 200 === $status ? 'OK' : 'Fixture error' ], 'cookies' => [] ];
}, 10, 3 );

if ( 'unavailable-preference' === $pdg_test_mode ) {
    add_filter( 'product_data_generator_model_preferences', function() {
        return [ [ 'anthropic', 'pdg-model-that-does-not-exist' ] ];
    } );
}
if ( 'disabled' === $pdg_test_mode ) {
    add_filter( 'wp_supports_ai', '__return_false' );
}
add_filter( 'product_data_generator_enable_logging', '__return_false' );
add_filter( 'product_data_generator_model_preferences', function( $preferences, $context ) {
    $GLOBALS['pdg_test_model_contexts'][] = $context;
    return $preferences;
}, 99, 2 );
add_filter( 'product_data_generator_send_temperature', function( $send, $temperature, $context ) {
    $GLOBALS['pdg_test_temperature_contexts'][] = [ $temperature, $context ];
    return $send;
}, 99, 3 );
add_action( 'shutdown', function() {
    if ( wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
        // Only synthetic fixture bodies and caller context; never authentication headers.
        update_option( 'pdg_test_last_request', [
            'requests' => $GLOBALS['pdg_test_requests'],
            'model_contexts' => $GLOBALS['pdg_test_model_contexts'],
            'temperature_contexts' => $GLOBALS['pdg_test_temperature_contexts'],
        ], false );
    }
} );
