<?php
/**
 * Shared boundary for WordPress core AI text generation.
 *
 * @package ProductDataGenerator
 */

namespace ProductDataGenerator;

defined( 'ABSPATH' ) || exit;

class AI_Client_Adapter {

    /** Smallest output limit for Claude 5+ models, whose thinking counts against it. */
    const THINKING_MIN_MAX_TOKENS = 4000;

    /**
     * Generate text using the site's configured providers.
     *
     * @param array      $messages Template system and user messages.
     * @param float|null $temperature Optional temperature (opt-in via filter).
     * @param int|null   $max_tokens Maximum output tokens.
     * @param array      $context Original caller context for settings filters.
     * @return string|\WP_Error Generated text or the original core error.
     */
    public static function generate_text( array $messages, ?float $temperature, ?int $max_tokens, array $context = [] ) {
        return self::generate( $messages, $temperature, $max_tokens, $context, false );
    }

    /** Return the text and the provider/model that actually generated it. */
    public static function generate_with_metadata( array $messages, ?float $temperature, int $max_tokens, array $context, ?string $image = null ) {
        return self::generate( $messages, $temperature, $max_tokens, $context, true, $image );
    }

    private static function generate( array $messages, ?float $temperature, ?int $max_tokens, array $context, bool $include_metadata, ?string $image = null ) {
        if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
            return new \WP_Error(
                'pdg_ai_client_unavailable',
                __( 'Product Data Generator requires WordPress 7.0 or newer with the core AI Client available.', 'product-data-generator' ),
                [ 'status' => 503 ]
            );
        }

        try {
            $prompt_builder = wp_ai_client_prompt();
            self::apply_messages_to_prompt_builder( $prompt_builder, $messages );
            if ( null !== $image ) {
                $prompt_builder->with_file( $image );
            }
            self::apply_settings_to_prompt_builder( $prompt_builder, $temperature, $max_tokens, $context );

            $supported = $prompt_builder->is_supported_for_text_generation();
            if ( is_wp_error( $supported ) ) {
                return $supported;
            }

            if ( false === $supported ) {
                // Core also returns false for missing/invalid provider credentials.
                return new \WP_Error(
                    'pdg_ai_text_generation_unsupported',
                    __( 'No configured AI provider and model can generate this text. Install and activate a text-generation provider, verify its credentials in Settings > Connectors, and check the model preferences and requested token/temperature settings. AI must also be enabled for this site.', 'product-data-generator' ),
                    [ 'status' => 503 ]
                );
            }

            // Core can return its builder in an error state from a support check.
            // The generating method exposes that WP_Error without sending a request.
            if ( ! $include_metadata ) {
                return $prompt_builder->generate_text();
            }
            $result = $prompt_builder->generate_text_result();
            if ( is_wp_error( $result ) ) {
                return $result;
            }
            return [
                'text' => $result->toText(),
                'provider' => $result->getProviderMetadata()->getId(),
                'model' => $result->getModelMetadata()->getId(),
            ];
        } catch ( \Throwable $e ) {
            return new \WP_Error(
                'pdg_ai_generation_exception',
                sprintf(
                    /* translators: %s: AI client exception message. */
                    __( 'AI generation failed. Check the provider configuration and model settings: %s', 'product-data-generator' ),
                    $e->getMessage()
                ),
                [ 'status' => 500 ]
            );
        }
    }

    /**
     * Apply template messages to a WP AI Client prompt builder.
     *
     * @param object $prompt_builder Prompt builder instance.
     * @param array  $messages Template messages.
     */
    public static function apply_messages_to_prompt_builder( $prompt_builder, array $messages ) {
        if ( ! empty( $messages[0]['content'] ) && isset( $messages[0]['role'] ) && 'system' === $messages[0]['role'] ) {
            $prompt_builder->using_system_instruction( $messages[0]['content'] );
        }

        if ( ! empty( $messages[1]['content'] ) && isset( $messages[1]['role'] ) && 'user' === $messages[1]['role'] ) {
            $prompt_builder->with_text( $messages[1]['content'] );
        }
    }

    /**
     * Apply supported AI settings to a WP AI Client prompt builder.
     *
     * Temperature is intentionally omitted by default because current upstream
     * models can reject it with a 400 response. Sites that use a model which
     * still supports temperature can re-enable it with the filter below.
     *
     * @param object     $prompt_builder Prompt builder instance.
     * @param float|null $temperature Temperature value.
     * @param int|null   $max_tokens Maximum output tokens.
     * @param array      $context Request context.
     */
    public static function apply_settings_to_prompt_builder( $prompt_builder, $temperature = null, $max_tokens = null, array $context = [] ) {
        $preferences = self::apply_model_preferences_to_prompt_builder( $prompt_builder, $context );
        $is_claude_5 = self::uses_anthropic_claude_5_or_later( $preferences );

        if ( null !== $max_tokens ) {
            $max_tokens = (int) $max_tokens;
            $prompt_builder->using_max_tokens( $is_claude_5 ? max( $max_tokens, self::THINKING_MIN_MAX_TOKENS ) : $max_tokens );
        }

        /**
         * Filter whether Product Data Generator sends temperature to the AI client.
         *
         * Default false avoids models that now reject `temperature` as deprecated.
         * It is never sent when the expected model (the first preference, or
         * core's own pick without one) is Anthropic's Claude 5 or later: core would skip that preference for an older model that accepts it.
         *
         * @param bool       $send_temperature Whether to send temperature.
         * @param float|null $temperature Temperature value.
         * @param array      $context Request context.
         */
        $send_temperature = (bool) apply_filters( 'product_data_generator_send_temperature', false, $temperature, $context );

        if ( $send_temperature && null !== $temperature && ! $is_claude_5 ) {
            $prompt_builder->using_temperature( (float) $temperature );
        }
    }

    /**
     * Whether the expected model is Anthropic's Claude 5 generation or later.
     * Without a preference that is core's own pick, which follows each new
     * release. With preferences only the first is classified. Other providers
     * keep the requested token limit and temperature.
     */
    private static function uses_anthropic_claude_5_or_later( array $preferences ) {
        if ( ! class_exists( '\\WordPress\\AiClient\\AiClient' ) ) {
            return false;
        }

        try {
            $registry = \WordPress\AiClient\AiClient::defaultRegistry();

            if ( empty( $preferences ) ) {
                $available = $registry->findModelsMetadataForSupport(
                    new \WordPress\AiClient\Providers\Models\DTO\ModelRequirements(
                        [ \WordPress\AiClient\Providers\Models\Enums\CapabilityEnum::textGeneration() ],
                        []
                    )
                );
                if ( empty( $available ) ) {
                    return false;
                }
                $provider = $available[0]->getProvider()->getId();
                $model    = $available[0]->getModels()[0]->getId();
            } else {
                $first = reset( $preferences );
                list( $provider, $model ) = is_array( $first ) ? [ reset( $first ), end( $first ) ] : [ 'anthropic', $first ];
                if ( 'anthropic' !== $provider || ! $registry->isProviderConfigured( 'anthropic' ) ) {
                    return false;
                }
            }
        } catch ( \Throwable $e ) {
            return false; // Keep the requested settings; generation reports the provider error.
        }

        return 'anthropic' === $provider
            && is_string( $model )
            && 1 === preg_match( '/^claude-[a-z]+-(?:[5-9]|[1-9]\d)(?:-|$)/', $model );
    }

    /**
     * Apply site-owned model preferences; core selects a compatible model by default.
     *
     * @param object $prompt_builder Prompt builder instance.
     * @param array  $context Request context.
     * @return array Preferences in priority order.
     */
    private static function apply_model_preferences_to_prompt_builder( $prompt_builder, array $context = [] ) {
        /**
         * Filter preferred AI models for Product Data Generator requests.
         *
         * Values follow WP AI Client's `using_model_preference()` format: model IDs
         * as strings, or [ provider ID, model ID ] tuples advertised by that provider.
         *
         * @param array $model_preferences Preferred models in priority order.
         * @param array $context Request context.
         */
        $model_preferences = apply_filters(
            'product_data_generator_model_preferences',
            [],
            $context
        );

        if ( ! is_array( $model_preferences ) ) {
            throw new \InvalidArgumentException( 'product_data_generator_model_preferences must return an array of model IDs or provider/model pairs.' );
        }

        if ( ! empty( $model_preferences ) ) {
            $prompt_builder->using_model_preference( ...$model_preferences );
        }

        return $model_preferences;
    }

}
