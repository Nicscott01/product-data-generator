# Product Data Generator

A powerful WooCommerce plugin that uses AI to automatically generate product descriptions, short descriptions, and other product content. Features a flexible template/config system for customizing AI prompts and data aggregation.

## Features

- 🤖 **AI-Powered Content Generation** - Uses the WordPress core AI Client with a site-configured provider
- 📝 **Multiple Templates** - Built-in templates for descriptions, short descriptions, and SEO content
- ⚙️ **Flexible Configuration** - Extensive customization through config system and hooks
- 🎨 **Custom Templates** - Easy to create your own templates for specific needs
- 🔌 **Developer-Friendly** - Comprehensive hooks, filters, and extension points
- 📦 **Preset Configurations** - Pre-configured settings for common use cases
- 💾 **Auto-Save** - Optionally save generated content automatically
- ↩️ **Safe bulk runs** - Queues fill only empty fields, unless told to replace, and can be undone ([details](docs/QUEUE_SYSTEM.md#existing-text-is-kept))
- **Draft Review** - Review generated descriptions, SEO metadata, and image alt text before publishing
- 🎯 **Context-Aware** - Provide custom context for better, more targeted content

## Requirements

- WordPress 7.0+
- PHP 7.4+
- WooCommerce 7.0+
- A separately installed, active AI provider with valid credentials in **Settings > Connectors**

## Installation

1. Ensure WordPress 7.0+ and WooCommerce 7.0+ are installed and active.
2. Upload the plugin to `/wp-content/plugins/product-data-generator/` and activate it.
3. Install a compatible provider separately, such as the official [AI Provider for Anthropic](https://wordpress.org/plugins/ai-provider-for-anthropic/).
4. Configure that provider through WordPress **Settings > Connectors** (or the provider's supported site-owned configuration).

Product Data Generator 0.1.0 uses core's public `wp_ai_client_prompt()` API. It
ships no AI SDK, provider, credentials, or Composer runtime libraries; no plugin
`composer install` is required. Do not install the old standalone AI Client
alongside WordPress core. Provider installation and credentials belong to the site.

**Breaking upgrade:** deploy 0.1.0 together with WordPress 7.0+ and a configured
provider. Do not deploy it alone to WordPress 6.9. For the Perkins Cove 7.1
rollout, validation limits, and rollback checklist, see
[the compatibility review](docs/WORDPRESS-7.1-IMPLEMENTATION-REVIEW.md).

### Provider and model selection

By default, core selects a compatible text model from the site's configured
providers. The plugin does not pin a model, so with the Anthropic provider a new
release can be picked up without a plugin change. Sites can supply ordered
model IDs or `[ provider_id, model_id ]` pairs via
`product_data_generator_model_preferences`; only use IDs advertised for that
account. Unavailable preferences fall back to another compatible model under core's
selection policy. If no compatible model is available, generation returns an error.
`ai_settings.model` is retained as an unused legacy configuration key; it does
not select a model. See [extension examples](EXTENDING.md#ai-provider-settings).

Maximum-token settings are unchanged. Temperature is omitted unless
`product_data_generator_send_temperature` explicitly enables it and a non-null
value is supplied. Manual editor generation supplies no temperature.

When the expected model is Anthropic's Claude 5 or later, the plugin asks for at
least 4000 output tokens (thinking counts against the limit) and never sends
temperature. The expected model is the first preference, or core's own pick when
there are no preferences.

## Matcher integration

In WordPress, open **Products → AI Content Settings** and enable **Require
draft review**. Enter your brand voice and style guide on the same screen.
Give Matcher's WordPress account the **Product Draft Reviewer** role and create
an application password for it. Matcher can list, generate, edit, approve, and
reject drafts under `/wp-json/product-data-generator/v1/drafts`.

The **Product Draft Reviewer** capability (`pdg_review_drafts`) covers the whole
catalog: an account that has it can read, generate, edit, approve and reject
drafts for every product, without WordPress edit rights to any of them. Give it
only to accounts trusted with all products.

With review off, **Generate** in the product editor only returns text for the
description, short description and SEO fields. **Apply to Product** cleans it,
saves that one box and updates the editor. Custom templates still run their own
save step on Generate. Generated HTML is cleaned before any built-in field is saved.

The product editor and scheduled queues create drafts while review is enabled.
Approval publishes the selected fields. SEO uses the active Rank Math or Yoast
metadata, and alt text is reviewed per featured or gallery attachment.
See the [REST contract and staging walkthrough](docs/MATCHER_INTEGRATION.md).

## Quick Usage

These PHP examples assume draft review is disabled. See the [draft configuration example](EXTENDING.md#matcher-integration) when review is enabled.

### Basic Example

```php
// Generate a product description
$result = ProductDataGenerator\generate_product_content( $product_id );

if ( ! is_wp_error( $result ) ) {
    echo $result['content'];
}
```

### With Custom Context

```php
$config = [
    'context' => [
        'brand_voice' => 'professional and friendly',
        'target_audience' => 'young professionals',
    ],
    'auto_save' => true,
];

$result = ProductDataGenerator\generate_product_content( 
    $product_id, 
    'product_description', 
    $config 
);
```

### Using Presets

```php
// Use a preset configuration
$generator = ProductDataGenerator\AI_Generator::from_preset( 
    'short_description', 
    $product_id 
);

$result = $generator->generate();
$generator->save( $result['content'] );
```

## Built-in Templates

### Product Description (`product_description`)
Generates comprehensive, engaging product descriptions optimized for e-commerce.

**Features:**
- 300-500 words
- SEO-friendly
- Highlights benefits and features
- Professional tone

### Product Short Description (`product_short_description`)
Creates concise, impactful product summaries.

**Features:**
- 50 words or less (configurable)
- Attention-grabbing
- Focuses on key benefits
- Perfect for product cards

### Product SEO (`product_seo`)
Generates SEO-optimized content with keyword integration.

**Features:**
- Keyword-optimized
- Structured with headings
- Search intent matching
- Schema markup support

In draft mode, the template generates separate SEO meta title, meta description,
and focus keyword drafts for the active SEO plugin.

### Product Image Alt Text (`product_image_alt`)

Generates an alt text draft for each featured or gallery image. The configured AI
provider needs a model that accepts images and returns text.

## Architecture

The plugin uses a modular architecture with five core components:

1. **Template** - Base class defining data aggregation and prompt building
2. **Template Registry** - Manages template registration and retrieval
3. **Template Config** - Configuration management with presets
4. **AI Generator** - Orchestrates the generation process
5. **AI Client Adapter** - Configures and checks core prompts for generator, AJAX, and queue requests

See [FILE_STRUCTURE.md](FILE_STRUCTURE.md) for detailed architecture documentation.

## Configuration

### Available Options

```php
$config = [
    'template_id' => 'product_description',
    'product_id' => 123,
    'context' => [
        'brand_voice' => 'professional',
        'target_audience' => 'millennials',
        'word_limit' => 250,
    ],
    'ai_settings' => [
        'max_tokens' => 1000,
    ],
    'output_format' => 'html',
    'auto_save' => false,
    'field_mapping' => [
        'description' => 'post_content',
    ],
];
```

### Available Presets

- `full_description` - comprehensive descriptions
- `short_description` - concise summaries
- `seo_optimized` - SEO-focused content

## Customization

### Add Custom Product Data

```php
add_filter( 'product_data_generator_description_product_data', function( $data, $product ) {
    $data['warranty'] = get_post_meta( $product->get_id(), '_warranty', true );
    $data['features'] = get_post_meta( $product->get_id(), '_features', true );
    return $data;
}, 10, 2 );
```

### Modify AI Prompts

```php
add_filter( 'product_data_generator_description_user_prompt', function( $prompt, $data ) {
    $prompt .= "\n\nEmphasize eco-friendliness and sustainability.";
    return $prompt;
}, 10, 2 );
```

### Create Custom Template

```php
class My_Template extends ProductDataGenerator\Template {
    // Implement required methods
    protected function aggregate_product_data() { /* ... */ }
    protected function build_system_prompt() { /* ... */ }
    protected function build_user_prompt() { /* ... */ }
}

// Register it
add_action( 'product_data_generator_register_templates', function() {
    ProductDataGenerator\Template_Registry::register( new My_Template() );
});
```

## Hooks & Filters

### Key Actions

- `product_data_generator_register_templates` - Register custom templates
- `product_data_generator_before_generate` - Before content generation
- `product_data_generator_after_generate` - After content generation
- `product_data_generator_before_save` - Before saving content
- `product_data_generator_after_save` - After saving content

### Key Filters

- `product_data_generator_prompt_data` - Modify aggregated prompt data
- `product_data_generator_messages` - Modify AI messages
- `product_data_generator_ai_params` - Modify AI request parameters
- `product_data_generator_generated_content` - Post-process generated content
- `product_data_generator_config_presets` - Add custom presets

See [TEMPLATE_SYSTEM.md](TEMPLATE_SYSTEM.md) for complete hooks documentation.

## Documentation

- **[QUICKSTART.md](QUICKSTART.md)** - Get started in 5 minutes
- **[TEMPLATE_SYSTEM.md](TEMPLATE_SYSTEM.md)** - Comprehensive system documentation
- **[FILE_STRUCTURE.md](FILE_STRUCTURE.md)** - Architecture and file structure
- **[examples.php](examples.php)** - 14 practical code examples

## Examples

### Batch Generate

```php
$product_ids = [123, 456, 789];

foreach ( $product_ids as $product_id ) {
    $result = ProductDataGenerator\generate_product_content( $product_id );
    if ( ! is_wp_error( $result ) ) {
        $generator = ProductDataGenerator\get_generator( 'product_description', $product_id );
        $generator->save( $result['content'] );
    }
    sleep( 2 ); // Rate limiting
}
```

### WP-CLI Integration

```php
WP_CLI::add_command( 'product generate', function( $args ) {
    $product_id = $args[0];
    $result = ProductDataGenerator\generate_product_content( $product_id );
    // ...
});
```

### REST API

```php
register_rest_route( 'pdg/v1', '/generate/(?P<id>\d+)', [
    'methods' => 'POST',
    'callback' => function( $request ) {
        return ProductDataGenerator\generate_product_content( 
            $request->get_param( 'id' ) 
        );
    },
]);
```

See [examples.php](examples.php) for more complete examples.

## Best Practices

1. ✅ Always check for `WP_Error` responses
2. ✅ Use presets for consistency
3. ✅ Provide context for better results
4. ✅ Add rate limiting for batch operations
5. ✅ Test generation before auto-saving
6. ✅ Monitor AI API costs
7. ✅ Cache generated content when possible

## Troubleshooting

### Recent Queue Failure Explanation

In May 2026, a product queue failed because the AI service stopped accepting one of the optional tuning settings this plugin was sending with each request: `temperature`.

In client-friendly terms: the plugin was still asking the AI service to use an older "creativity level" control. The AI provider changed its rules for the current model and now rejects that setting. Because every book in the queue used the same AI request format, each book failed for the same reason. The products were not bad, and the queue itself was not broken; the AI request needed to be updated to match the provider's current requirements.

Version `0.0.4` stopped sending that setting by default and added clearer logging when a queue item fails, so future issues should show a useful reason in the WordPress debug log. Version `0.0.5` removes the temperature controls from the admin interface so the settings shown to staff match what the AI service now supports.

### Common Issues

**"Template not found"**
```php
// Check registered templates
$templates = ProductDataGenerator\Template_Registry::get_all();
var_dump( array_keys( $templates ) );
```

**Core AI Client or provider unavailable**
Confirm WordPress 7.0+ is running and `wp_ai_client_prompt()` exists. For
`pdg_ai_text_generation_unsupported`, check the active provider, its credentials
in Settings > Connectors, AI availability, and the requested model/settings.
Core/provider errors returned during generation retain their code and data.

**Generation errors**
```php
$result = ProductDataGenerator\generate_product_content( 123 );
if ( is_wp_error( $result ) ) {
    error_log( $result->get_error_message() );
}
```

## Roadmap

- [ ] Admin UI for easy generation from product edit screen
- [ ] Bulk generation admin interface
- [ ] Generation history and versioning
- [ ] A/B testing for generated content
- [ ] Multi-language support
- [ ] More built-in templates
- [ ] Analytics and performance tracking

## Contributing

Contributions are welcome! Please:

1. Follow WordPress coding standards
2. Add comprehensive docblocks
3. Include examples for new features
4. Test with multiple product types
5. Update documentation

## Support

- **Documentation**: Start with [QUICKSTART.md](QUICKSTART.md)
- **Examples**: Check [examples.php](examples.php)
- **Issues**: Review error messages and logs
- **Code**: All classes are well-documented

## Credits

- **Author**: Nic Scott
- **Company**: [Creare Web Solutions](https://crearewebsolutions.com)
- **License**: GPL v2 or later

## License

This plugin is licensed under the GPL v2 or later.

```
This program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 2 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
GNU General Public License for more details.
```

## Known limitations

- Only the first model preference is checked. If it is unavailable and a later one
  is Claude 5 or later, the requested token limit is kept (short generations can
  fail), and an opted-in temperature makes core pick an older model.

## Changelog

### Unreleased
- With a Claude 5+ Anthropic model, allow at least 4000 output tokens and omit temperature.

### 0.1.0
- Require WordPress 7.0+ and use its public AI Client API through one shared adapter.
- Remove the standalone AI SDK, transitive vendor tree, lockfile, and obsolete initialization.
- Leave providers and credentials to the site; default to core's compatible model selection.
- Preserve hooks, caller context, generation/save results, queue reconciliation, token limits, and temperature opt-in.
- Honor message changes from the existing `product_data_generator_ai_params` filter.
- Add adapter and disposable WordPress integration checks. See the compatibility review for executed tests and limits.

### 0.0.8
- Reconcile queue progress only after all Action Scheduler workers have settled, preventing a lost concurrent progress update from leaving a queue permanently marked as processing.
- Recover scheduled queues that have no worker actions left by rebuilding their result counts and recording any missing worker result as a failure.
- Mark queues with failed items as failed rather than completed, so recurring queues can recover cleanly on their next scheduled run.

### 0.0.7
- Prefer a stable AI model for generation.

### 0.0.6
- Serialize per-product queue pre-tasks so AI generation waits for product data fetching to finish.
- Reschedule template jobs that encounter an in-progress pre-task for the same product.

### 0.0.5
- Remove temperature controls from the product editor and queue admin interfaces.
- Stop submitting temperature values from manual generation UI.

### 0.0.4
- Stop sending the deprecated `temperature` parameter by default to avoid 400 errors from newer AI models.
- Share AI request setup between manual generation, generator calls, and queue processing.
- Log manual generation and queue item failures to the WordPress debug log with queue, product, template, and error details.

### 0.0.1
- Initial release
- Template/config system implementation
- Three built-in templates
- Comprehensive documentation
- Example code and usage patterns
