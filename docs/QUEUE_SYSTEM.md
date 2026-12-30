# Bulk Generation Queue System

The Bulk Generation Queue system allows you to generate AI content for multiple products in the background using Action Scheduler.

## Features

- **Background Processing**: Uses WooCommerce's Action Scheduler for reliable background job execution
- **Product Selection**: Pick by status, category, product, stock, custom field and limit
- **Per-Template Control**: Configure each template individually with:
  - Enable/disable toggle
  - Skip if already generated (per-template)
  - Temperature is omitted by default; developers can explicitly opt in
- **Progress Tracking**: Real-time progress monitoring with success/failure counts
- **Queue Locking**: Only one queue can process at a time
- **Pause/Resume**: Pause processing and resume later
- **Batch Processing**: Configure batch size and delay between batches

## Usage

### Creating a Queue

1. Go to **Products → Bulk Generation**
2. Click **Add New Queue**
3. Give your queue a descriptive title

### Picking Products

Fill in the fields in the **Products** metabox, then save the queue. A product
must match every field you fill in.

| Field | Picks |
|---|---|
| Status | Any of the ticked statuses. With none ticked, published only. |
| Categories | Products in any of them, or their subcategories. |
| Specific products | Those products, in the order chosen. |
| Stock | One stock status. |
| Custom field equals | Products whose custom field has exactly that value, for example `_wclsi_sync` = `1`. |
| Limit | At most this many products with work due per run. A limit alone picks nothing. |

A queue with no field filled in picks no products.

Preview and Start use the saved fields. With a limit, both look past products with
no work due until they fill it or reach the end.

**Queues saved by earlier releases** used a free-form query. They show **Choose
products again** and will not preview or start until products are picked and the
queue is updated. A schedule can still exist for it, but each run refuses to start. The old text is shown read-only and kept.

### Selecting Templates

In the **Generation Settings** metabox:

1. Check the templates you want to generate
2. For each template:
   - **Skip if Generated**: Check to skip products that already have this template generated
   - Temperature is not shown in the UI. Existing queue values are only sent when the developer filter opts in.

**Important:** Skip logic is per-template! You can:
- Regenerate some templates while skipping others
- Each template checks independently if it should be skipped

### Queue Options

- **Batch Size**: Number of products to process at once (default: 5)
- **Delay Between Batches**: Seconds to wait between batches (default: 2)

### Preview & Start

1. Click **Preview Queue** to see:
   - Number of products matched
   - Number of templates selected
   - Total generations to be performed (accounting for skip logic)
   - First 10 products with their templates

2. Click **Start Queue** to begin processing

## How It Works

### Skip Logic (Per-Template)

Each product has a `_pdg_generations` meta field that stores timestamps:

```php
[
  'product_description' => 1702123456,
  'product_short_description' => 1702123457,
]
```

When processing:
- If template's "Skip if Generated" is checked
- AND `_pdg_generations[$template_id]` exists for this product
- THEN skip this template for this product
- OTHERWISE generate content

**Example Scenario:**

Product has:
- `product_description` generated ✓
- `product_short_description` generated ✓

Queue configured:
- `product_description`: Skip if Generated ✓
- `product_short_description`: Skip if Generated ✗

Result:
- `product_description` → **Skipped** (already generated)
- `product_short_description` → **Regenerated** (skip unchecked)

### Processing Flow

1. **Queue Start**:
   - Validates configuration
   - Checks for active queues (only 1 allowed)
   - Calculates work items (accounting for skip logic)
   - Sets status to `pdg_processing`
   - Schedules first batch

2. **Batch Processing**:
   - Action Scheduler executes batch
   - Schedules individual product/template jobs
   - Schedules next batch if work remains

3. **Product Processing**:
   - Fetches product and template
   - Checks skip logic (again, in case product changed)
   - Generates content via AI Client
   - Updates `_pdg_generations` meta
   - Logs success/failure
   - Fires hooks for custom handling

4. **Completion**:
   - Sets status to `pdg_completed`
   - Records completion timestamp
   - Fires completion hooks

## Queue Statuses

- **Draft**: Not yet started
- **Processing**: Currently running
- **Paused**: Manually paused
- **Completed**: Finished successfully
- **Failed**: Completed with errors

## Progress Tracking

View real-time progress in the **Progress** metabox:
- Total, completed, failed, remaining counts
- Visual progress bar
- Currently processing product
- Percentage complete

## Results

Results are stored in `_pdg_results` meta field:

```php
[
  '123_product_description' => [
    'product_id' => 123,
    'template_id' => 'product_description',
    'success' => true,
    'skipped' => false,
    'message' => 'Generated successfully',
    'timestamp' => 1702123456,
  ],
]
```

**Note:** Results must be manually deleted. To reprocess a queue:
1. Edit the queue
2. Click **Start Queue** again

## Retries and "Needs attention"

A failed product and template is tried 3 times: the second try is at least 1 hour later, the third at least 24 hours after that. It is then set aside. A worker that ends without a result counts as one try, including when it stops after saving the failure. Success clears the count. Queue runs and manual starts both skip work that is waiting or set aside. Each worker checks again before starting work. A product is not published while one of the queue's templates is still failing.

Set-aside products you can read show under **Products → Needs attention**, with the reason. The **Needs attention** box on each queue screen shows up to 50 products and links to the Products view. **Retry**, or saving the product on its edit screen, clears the record.

## Hooks

**Retry control (for add-on plugins):**

```php
// From pdg_queue_fetch_data: set the product aside now, without further tries.
class My_No_Match extends RuntimeException {
    public function pdg_do_not_retry() { return true; }
}

// Return false to generate content but skip the queue's post actions (publishing).
// This can run in a later request than the fetch, so decide from stored product data.
apply_filters( 'product_data_generator_queue_apply_post_actions', true, $product_id, $queue_id, $post_actions );

// Forget a product's failures so queues try it again.
do_action( 'product_data_generator_clear_failures', $product_id );
```

### Actions

**Queue Lifecycle:**
```php
// Fired when queue starts
do_action( 'product_data_generator_queue_started', $queue_id, $total_items );

// Fired when queue pauses
do_action( 'product_data_generator_queue_paused', $queue_id );

// Fired when queue completes
do_action( 'product_data_generator_queue_completed', $queue_id, $progress );

// Fired after each item processes
do_action( 'product_data_generator_item_processed', $queue_id, $product_id, $template_id, $success, $message );
```

**Example Usage:**

```php
// Send notification when queue completes
add_action( 'product_data_generator_queue_completed', function( $queue_id, $progress ) {
    $admin_email = get_option( 'admin_email' );
    $queue = get_post( $queue_id );
    
    wp_mail( $admin_email, 
        'Queue Completed: ' . $queue->post_title,
        sprintf( 'Completed: %d, Failed: %d', $progress['completed'], $progress['failed'] )
    );
}, 10, 2 );
```

## Performance Considerations

### Action Scheduler

- Uses WooCommerce's built-in Action Scheduler
- Runs on WordPress cron (requires cron to be active)
- Batches work to avoid timeouts
- Resilient to server restarts

### CPU/Memory

- Batch size controls concurrent processing
- Delay between batches prevents overwhelming server
- Each generation is a separate action (isolated failures)
- Monitor via Action Scheduler tools

### Rate Limiting

AI API calls are made sequentially with delays:
- 1 second between individual items in a batch
- Configurable delay between batches
- Prevents API rate limit issues

## Troubleshooting

### Queue Won't Start

- Check for another processing queue (only 1 allowed)
- Verify WP-Cron is enabled
- Ensure Action Scheduler is active (comes with WooCommerce)

### Items Not Processing

- Check Action Scheduler status: **Tools → Action Scheduler**
- Look for failed actions
- Review error messages in queue results

### Slow Processing

- Increase batch size (if server can handle it)
- Decrease delay between batches
- Check AI Client response times

### Skip Logic Not Working

- Verify `_pdg_generations` meta field exists on products
- Check template ID matches exactly
- Ensure "Skip if Generated" is checked for that specific template

## Database Schema

### Queue Meta Fields

- `_pdg_product_picks`: Product fields (array)
- `_pdg_query_args`: Text saved by earlier releases, shown read-only and never used
- `_pdg_template_config`: Template settings (array)
- `_pdg_batch_size`: Products per batch (int)
- `_pdg_delay`: Seconds between batches (int)
- `_pdg_work_items`: Remaining work (array)
- `_pdg_progress`: Progress tracking (array)
- `_pdg_results`: Results log (array)
- `_pdg_preview_cache`: Preview data (array)

### Product Meta Fields

- `_pdg_generations`: Template generation timestamps (array)
- `_pdg_failure_{template_id}`: Failed tries for one template (array)
- `_pdg_needs_attention`: Present while any template is set aside (timestamp)

## Security

- Requires `manage_woocommerce` capability
- Nonce verification on all AJAX requests
- Products are picked from fixed fields
- Product/template validation before processing

## Future Enhancements

- Concurrent queue support (multiple queues)
- Email notifications
- Export results to CSV
- Schedule queues for later execution
- Template dependencies (generate A before B)
- Conditional generation based on product attributes

Version 0.1.0 requires WordPress 7.0+ and a separate provider configured through
Settings > Connectors. Queue generation uses `AI_Client_Adapter` and core's
`wp_ai_client_prompt()`. See [the compatibility review](WORDPRESS-7.1-IMPLEMENTATION-REVIEW.md).
