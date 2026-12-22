<?php
/** Dependency-free adapter contract tests. Run with composer test. */

define( 'ABSPATH', __DIR__ . '/' );
define( 'WPINC', 'wp-includes' );
$mode = $argv[1] ?? '';
$filters = [];
$checks = 0;

class WP_Error {
    public $code;
    public $message;
    public $data;
    public function __construct( $code, $message, $data = null ) {
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
    }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function __( $text, $domain = '' ) { return $text; }
function esc_html__( $text, $domain = '' ) { return htmlspecialchars( $text ); }
function apply_filters( $name, $value, ...$args ) {
    return isset( $GLOBALS['filters'][ $name ] ) ? $GLOBALS['filters'][ $name ]( $value, ...$args ) : $value;
}
function check( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
    ++$GLOBALS['checks'];
}

require dirname( __DIR__ ) . '/includes/class-ai-client-adapter.php';
require dirname( __DIR__ ) . '/includes/class-ai-generator.php';

use ProductDataGenerator\AI_Client_Adapter;
use ProductDataGenerator\AI_Generator;

// Stand-ins for core's registry. $auto_model is what core picks without a preference.
$anthropic_configured = true;
$auto_model = [ 'anthropic', 'claude-sonnet-5-6' ];
class Test_Model_Item {
    private $id;
    public function __construct( $id ) { $this->id = $id; }
    public function getId() { return $this->id; }
}
class Test_Provider_Models {
    public function getProvider() { return new Test_Model_Item( $GLOBALS['auto_model'][0] ); }
    public function getModels() { return [ new Test_Model_Item( $GLOBALS['auto_model'][1] ) ]; }
}
class Test_AI_Client {
    public static function defaultRegistry() { return new self(); }
    public function isProviderConfigured( $id ) { return 'anthropic' === $id && $GLOBALS['anthropic_configured']; }
    public function findModelsMetadataForSupport( $requirements ) { return [ new Test_Provider_Models() ]; }
}
class Test_Requirements { public function __construct( $capabilities, $options ) {} }
class Test_Capability { public static function textGeneration() { return new self(); } }
class_alias( 'Test_AI_Client', 'WordPress\\AiClient\\AiClient' );
class_alias( 'Test_Requirements', 'WordPress\\AiClient\\Providers\\Models\\DTO\\ModelRequirements' );
class_alias( 'Test_Capability', 'WordPress\\AiClient\\Providers\\Models\\Enums\\CapabilityEnum' );

$messages = [ [ 'role' => 'system', 'content' => 'System' ], [ 'role' => 'user', 'content' => 'User' ] ];
$context = [ 'source' => 'queue', 'queue_id' => 19, 'template_id' => 'product_description', 'product_id' => 23 ];

if ( 'missing-core' === $mode ) {
    $error = AI_Client_Adapter::generate_text( $messages, null, 100, $context );
    check( is_wp_error( $error ) && 'pdg_ai_client_unavailable' === $error->code, 'Missing core must be actionable.' );
    function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
    function plugin_dir_url( $file ) { return 'http://example.test/'; }
    function get_option( $name ) { return [ 'woocommerce/woocommerce.php' ]; }
    function current_user_can( $capability ) { return true; }
    function add_action( $name, $callback ) { $GLOBALS['actions'][ $name ][] = $callback; }
    require dirname( __DIR__ ) . '/product-data-generator.php';
    check( ! function_exists( 'ProductDataGenerator\\generate_product_content' ), 'Generation must not load without core.' );
    ob_start();
    $GLOBALS['actions']['admin_notices'][0]();
    $notice = ob_get_clean();
    check( false !== strpos( $notice, 'WordPress 7.0' ), 'Missing-core notice explains the prerequisite.' );
    check( false !== strpos( $notice, 'preserved' ), 'Guard preserves existing data.' );
    echo "PASS missing-core bootstrap ({$checks} assertions)\n";
    exit;
}

class Test_Prompt_Builder {
    public $calls = [];
    public $supported = true;
    public $result = 'Generated text';
    public $throw_at = '';
    public function __call( $method, $args ) {
        $this->calls[] = [ $method, $args ];
        if ( $method === $this->throw_at ) {
            throw new TypeError( 'Test provider failure' );
        }
        if ( 'is_supported_for_text_generation' === $method ) {
            return $this->supported;
        }
        if ( 'generate_text' === $method || 'generate_text_result' === $method ) {
            return $this->result;
        }
        return $this;
    }
}
if ( 'missing-core' !== $mode ) {
    function wp_ai_client_prompt() {
        if ( ! empty( $GLOBALS['factory_throws'] ) ) {
            throw new RuntimeException( 'Test factory failure' );
        }
        return $GLOBALS['builder'];
    }
}
function fresh_builder() {
    $GLOBALS['filters'] = [];
    $GLOBALS['builder'] = new Test_Prompt_Builder();
    return $GLOBALS['builder'];
}

$builder = fresh_builder();
check( 'Generated text' === AI_Client_Adapter::generate_text( $messages, 0.7, 345, $context ), 'String result unchanged.' );
check( [
    [ 'using_system_instruction', [ 'System' ] ],
    [ 'with_text', [ 'User' ] ],
    [ 'using_max_tokens', [ 4000 ] ],
    [ 'is_supported_for_text_generation', [] ],
    [ 'generate_text', [] ],
] === $builder->calls, 'No model pin; a Claude 5 auto selection gets room for thinking; no temperature.' );

// Claude 5+ models think by default, and thinking counts against max_tokens.
foreach ( [
    [ [ 'claude-opus-5-6' ], 200, 4000 ],
    [ [ [ 'anthropic', 'claude-haiku-5-5' ] ], 1000, 4000 ],
    [ [ 'claude-sonnet-5-6' ], 9000, 9000 ],
    [ [ 'claude-haiku-4-5-20251001' ], 200, 200 ],
    [ [ [ 'test-provider', 'test-model' ] ], 200, 200 ],
    [ [], 200, 4000 ],
    // Known limitation: only the first preference is classified, so a later Claude 5 model is missed.
    [ [ 'claude-retired', 'claude-sonnet-5-6' ], 200, 200 ],
] as list( $preferences, $requested, $sent ) ) {
    $builder = fresh_builder();
    $filters['product_data_generator_model_preferences'] = function() use ( $preferences ) { return $preferences; };
    AI_Client_Adapter::generate_text( $messages, null, $requested );
    check( in_array( [ 'using_max_tokens', [ $sent ] ], $builder->calls, true ), 'Token limit for ' . json_encode( $preferences ) . ' is ' . $sent );
}

// Sending temperature would make core skip a Claude 5+ preference for an older model.
foreach ( [ null, [ 'claude-opus-5-6' ], [ [ 'anthropic', 'claude-sonnet-5' ] ] ] as $preferences ) {
    $builder = fresh_builder();
    if ( null !== $preferences ) {
        $filters['product_data_generator_model_preferences'] = function() use ( $preferences ) { return $preferences; };
    }
    $filters['product_data_generator_send_temperature'] = function() { return true; };
    AI_Client_Adapter::generate_text( $messages, 0.4, 200 );
    check( ! in_array( 'using_temperature', array_column( $builder->calls, 0 ), true ), 'Claude 5+ preference never gets temperature.' );
}

$builder = fresh_builder();
$filters['product_data_generator_model_preferences'] = function( $defaults, $received ) use ( $context ) {
    check( [] === $defaults, 'Model selection is provider agnostic.' );
    check( $context === $received, 'Model filter retains exact context.' );
    return [ [ 'test-provider', 'test-model' ], 'fallback-model' ];
};
$filters['product_data_generator_send_temperature'] = function( $default, $temperature, $received ) use ( $context ) {
    check( false === $default && 0.8 === $temperature && $context === $received, 'Temperature opt-in receives original values.' );
    return true;
};
AI_Client_Adapter::generate_text( $messages, 0.8, 1200, $context );
check( in_array( [ 'using_model_preference', [ [ 'test-provider', 'test-model' ], 'fallback-model' ] ], $builder->calls, true ), 'Preferences are spread in priority order.' );
check( in_array( [ 'using_temperature', [ 0.8 ] ], $builder->calls, true ), 'Opted-in temperature sent.' );

$builder = fresh_builder();
$filters['product_data_generator_send_temperature'] = function() { return true; };
$filters['product_data_generator_model_preferences'] = function() { return []; };
AI_Client_Adapter::generate_text( $messages, null, null );
check( ! in_array( 'using_model_preference', array_column( $builder->calls, 0 ), true ), 'An empty filter result leaves selection to core.' );
check( ! in_array( 'using_temperature', array_column( $builder->calls, 0 ), true ), 'Null temperature remains omitted after opt-in.' );
check( ! in_array( 'using_max_tokens', array_column( $builder->calls, 0 ), true ), 'Null maximum tokens omitted.' );

// Without a preference, settings follow the model core would pick.
foreach ( [
    [ [ 'anthropic', 'claude-sonnet-6' ], 4000, false ],
    [ [ 'anthropic', 'claude-sonnet-4-6' ], 200, true ],
    [ [ 'test-provider', 'claude-sonnet-5-6' ], 200, true ],
] as list( $selected, $sent, $temperature_sent ) ) {
    $auto_model = $selected;
    $builder = fresh_builder();
    $filters['product_data_generator_send_temperature'] = function() { return true; };
    AI_Client_Adapter::generate_text( $messages, 0.4, 200 );
    check( in_array( [ 'using_max_tokens', [ $sent ] ], $builder->calls, true ), 'Auto-selected ' . $selected[1] . ' token limit.' );
    check( $temperature_sent === in_array( 'using_temperature', array_column( $builder->calls, 0 ), true ), 'Auto-selected ' . $selected[1] . ' temperature.' );
}
$auto_model = [ 'anthropic', 'claude-sonnet-5-6' ];

// A site with only another provider keeps its temperature opt-in and token limit.
$anthropic_configured = false;
$auto_model = [ 'test-provider', 'test-model' ];
$builder = fresh_builder();
$filters['product_data_generator_send_temperature'] = function() { return true; };
AI_Client_Adapter::generate_text( $messages, 0.4, 200 );
check( in_array( [ 'using_temperature', [ 0.4 ] ], $builder->calls, true ), 'Non-Anthropic fallback keeps temperature.' );
check( in_array( [ 'using_max_tokens', [ 200 ] ], $builder->calls, true ), 'Non-Anthropic fallback keeps the token limit.' );
$anthropic_configured = true;
$auto_model = [ 'anthropic', 'claude-sonnet-5-6' ];

// A Claude model named for another provider is not an Anthropic request.
$builder = fresh_builder();
$filters['product_data_generator_model_preferences'] = function() { return [ [ 'test-provider', 'claude-sonnet-5-6' ] ]; };
AI_Client_Adapter::generate_text( $messages, null, 200 );
check( in_array( [ 'using_max_tokens', [ 200 ] ], $builder->calls, true ), 'Another provider keeps the token limit.' );

$builder = fresh_builder();
$builder->supported = false;
$error = AI_Client_Adapter::generate_text( $messages, null, 100 );
check( 'pdg_ai_text_generation_unsupported' === $error->code, 'Unsupported configuration is actionable.' );
check( false !== strpos( $error->message, 'Settings > Connectors' ), 'Unsupported error names credential settings.' );
check( ! in_array( 'generate_text', array_column( $builder->calls, 0 ), true ), 'Unsupported prompt never generates.' );

foreach ( [ 'supported', 'result' ] as $property ) {
    $builder = fresh_builder();
    $error = new WP_Error( 'prompt_client_error', 'Invalid credential', [ 'status' => 401, 'detail' => 'preserve' ] );
    $builder->$property = $error;
    check( $error === AI_Client_Adapter::generate_text( $messages, null, 100 ), 'Preserve core WP_Error identity/data at ' . $property );
}

$builder = fresh_builder();
$builder->supported = $builder; // Core 7.1 can return itself after catching a support-check exception.
$builder->result = new WP_Error( 'prompt_builder_error', 'Provider lookup failed', [ 'status' => 500 ] );
check( $builder->result === AI_Client_Adapter::generate_text( $messages, null, 100 ), 'Expose core error-state builder through its public generation method.' );

foreach ( [ 'using_system_instruction', 'using_max_tokens', 'is_supported_for_text_generation', 'generate_text' ] as $method ) {
    $builder = fresh_builder();
    $builder->throw_at = $method;
    $error = AI_Client_Adapter::generate_text( $messages, null, 100 );
    check( 'pdg_ai_generation_exception' === $error->code, 'Throwable boundary covers ' . $method );
}
$factory_throws = true;
check( 'pdg_ai_generation_exception' === AI_Client_Adapter::generate_text( $messages, null, 100 )->code, 'Factory exceptions are bounded.' );
$factory_throws = false;

$builder = fresh_builder();
$filters['product_data_generator_model_preferences'] = function() { return 'invalid'; };
check( 'pdg_ai_generation_exception' === AI_Client_Adapter::generate_text( $messages, null, 100 )->code, 'Invalid filter never silently selects a different model.' );

$builder = fresh_builder();
AI_Generator::apply_messages_to_prompt_builder( $builder, $messages );
AI_Generator::apply_settings_to_prompt_builder( $builder, 0.7, 321, $context );
check( 3 === count( $builder->calls ), 'Existing public helpers delegate to the adapter.' );

$builder = fresh_builder();
$builder->result = new class() {
    public function toText() { return 'Alt text for the fixture'; }
    public function getProviderMetadata() { return new class() { public function getId() { return 'fixture-provider'; } }; }
    public function getModelMetadata() { return new class() { public function getId() { return 'fixture-model'; } }; }
};
$image = 'data:image/png;base64,fixture';
$draft = AI_Client_Adapter::generate_with_metadata( $messages, null, 100, $context, $image );
check( [ 'text' => 'Alt text for the fixture', 'provider' => 'fixture-provider', 'model' => 'fixture-model' ] === $draft, 'Draft attribution comes from the provider result.' );
check( in_array( [ 'with_file', [ $image ] ], $builder->calls, true ), 'Draft image is passed to the core prompt.' );

echo "PASS adapter contracts ({$checks} assertions)\n";
passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' missing-core', $status );
exit( $status );
