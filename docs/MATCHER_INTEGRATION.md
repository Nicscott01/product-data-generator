# Matcher integration

Product Data Generator owns AI generation and draft history in WordPress.
Matcher displays drafts alongside the live field values and sends edits and
decisions back to WordPress. Matcher applies inventory changes through its
WooCommerce integration when staff publish a product card.

## WordPress setup

1. Install a WordPress AI provider and configure it in **Settings → Connectors**.
   Use a model that can accept image input if you plan to generate alt text.
2. In **Products → AI Content Settings**, enable **Require draft review** and
   enter the site's brand voice. The setting is off on a fresh installation.
3. Create a dedicated WordPress account with the **Product Draft Reviewer** role
   (`pdg_draft_reviewer`). For an existing integration account, grant the
   `pdg_review_drafts` capability with
   `wp user add-cap matcher-review pdg_review_drafts`.
4. Create an application password on that account's WordPress profile. Store it
   with Matcher's credentials and use HTTP Basic authentication over HTTPS.
   [WordPress Application Passwords](https://developer.wordpress.org/rest-api/reference/application-passwords/)

The reviewer role grants draft API access to the whole catalog: any account with
`pdg_review_drafts` can read, generate, edit, approve and reject drafts for every
WooCommerce product, without WordPress edit rights to any of them. Give it only to
accounts trusted with all products.
The identity recorded on an edit or review is the authenticated WordPress user.

### Example brand voice for MoonDance

> Write in a warm, knowledgeable voice for people discovering handmade and
> artisan jewelry. Describe the piece and its craftsmanship in plain language.
> Use details from the product record to support claims about materials,
> techniques, and origins.

This example is a starting point for the store team to refine.

## REST contract

Base path `/wp-json/product-data-generator/v1`. Send JSON for POST requests.
`{product_id}` is the WordPress WooCommerce product ID. Draft IDs are UUIDs.

| Method and path | Parameters | Result |
| --- | --- | --- |
| `GET /drafts` | Optional `product_ids=42,43` (up to 50), `status`, and `page` | Drafts matching the filters and a `next_page` value for site-wide results |
| `POST /drafts/{product_id}/generate` | Optional `fields` array and `instruction` string (up to 2,000 characters) | Creates new drafts and supersedes pending drafts for the same targets once generation succeeds |
| `POST /drafts/{product_id}/edit` | `draft_id` and `text` (up to 50,000 characters) | Saves a pending draft's staff edit and records the editor |
| `POST /drafts/{product_id}/approve` | `draft_ids` array | Publishes the selected field values and marks the drafts approved |
| `POST /drafts/{product_id}/reject` | `draft_ids` array | Marks the selected pending drafts rejected and retains their text |

Omitting `status` lists pending drafts. Supported filters are `pending`,
`approved`, `rejected`, `superseded`, and `all`. With explicit
`product_ids`, `next_page` is null. A site-wide listing scans up to 50
products with draft history per page and then applies the status filter. Follow
`next_page` until it is null, including after empty result pages.

The `fields` values are `description`, `short_description`, `meta_title`,
`meta_description`, `focus_keyword`, and `image_alt`. Omit `fields` to generate
both descriptions, all three SEO fields when an SEO plugin is active, and alt
text for every eligible product image. Explicit SEO requests require Rank Math
or Yoast. Rank Math takes precedence if both are active.

`image_alt` returns one draft per distinct featured or gallery attachment.
Generation uses a local JPEG, PNG, WebP, or GIF up to 4 MB and uses the
`medium_large` derivative when available. Approval writes
`_wp_attachment_image_alt` on that attachment. Products that share an attachment
share its live alt text.

For example, regenerate the short description with an instruction. The command
prompts for the application password.

```sh
curl --user "$MATCHER_WP_USER" \
  --header 'Content-Type: application/json' \
  --data '{"fields":["short_description"],"instruction":"Mention that this cuff is handmade in Bali."}' \
  "$WORDPRESS_URL/wp-json/product-data-generator/v1/drafts/42/generate"
```

Each successful response has a `drafts` array. Listing also returns
`next_page`. Example draft after a staff edit.

```json
{
  "drafts": [
    {
      "id": "d3413fa0-fe11-4aa1-9bc4-0eebc68ab9a9",
      "product_id": 42,
      "field": "short_description",
      "attachment_id": null,
      "status": "pending",
      "generated_text": "<p>A hand-hammered silver cuff made in Bali.</p>",
      "edited_text": "<p>Handmade in Bali, this silver cuff has a softly hammered finish.</p>",
      "draft_text": "<p>Handmade in Bali, this silver cuff has a softly hammered finish.</p>",
      "live_text": "<p>Hammered silver cuff.</p>",
      "live_hash": "13c39ae6b3f1214f1515e8bc91a8e8f36ed719d8a064fbb6136783051679d273",
      "stale": false,
      "generated_at": "2026-12-09T03:15:00Z",
      "updated_at": "2026-12-09T15:22:00Z",
      "instruction": "Mention that this cuff is handmade in Bali.",
      "provider": "example-provider",
      "model": "example-model",
      "editor_id": 17,
      "reviewed_by": null,
      "reviewed_at": null
    }
  ]
}
```

Render `draft_text` as the proposed value and `live_text` as the current
value. The two description fields use sanitized WordPress post HTML. SEO and alt text
are plain text. An empty edit is a valid value. `live_text` is null when an
attachment is removed from the product or its SEO destination is unavailable.
SEO live values reflect the stored field overrides. Timestamps use UTC.

Approve the desired draft IDs after any staff edits. WordPress checks all
selected pending drafts against a hash of their original field value and
storage target before publishing. A changed value, a removed image, or a switch
of SEO plugin can cause a stale draft. A stock or price update is independent of
the content hash. Completed approve and reject requests can be retried with
the same IDs.

| HTTP status | Meaning for Matcher |
| --- | --- |
| `400` | Invalid parameters. Use the WordPress error details to correct the request. |
| `401` | WordPress application-password authentication is missing or failed. |
| `403` | The authenticated account lacks `pdg_review_drafts`. |
| `404` | The product or one of the selected drafts could not be found for this product. |
| `409` (`pdg_stale_draft`) | Refresh the drafts and regenerate affected fields. `data.drafts` identifies them. |
| `409` (`pdg_draft_not_pending`, `pdg_draft_changed`, `pdg_draft_busy`) | Refresh the list to pick up another operation's changes or retry a busy operation. |
| `409` (`pdg_finish_approval`) | Retry approval for the same draft ID to finish recording a live write that already succeeded. |
| `422` | A selected field, template, or image is unavailable. |
| `5xx` | Generation or publishing failed. Re-fetch the drafts before retrying. An earlier field in a multi-field write can already be approved. |

Upstream provider errors during generation use WordPress's AI Client error codes.
On a generation error, the previous pending drafts remain available.

## Scheduled generation

In **Products → Bulk Generation**, configure the existing product query for
the products Matcher will show. Enable **Generate AI Content** and select the
templates. Enable recurring runs at the intended overnight time, using 1,440
minutes for a daily run. The queue preview shows how many generation requests
are needed. Draft queues skip current pending drafts and generate for fields
with no pending draft or a changed live value. Each gallery image is a separate
work item.

Draft queue requests are serialized and start at least five seconds apart.
Raise **Delay Between Batches** to apply a longer interval. The queue skips
product pre-tasks and status changes during draft runs. The active run keeps
its draft mode if the site setting changes while it is running.

## Staging check

On a staging copy, enable review and choose a test product with a featured image
and a gallery image. Generate all available fields, then compare the returned
live values with the WooCommerce editor. Edit the short description and approve
only that draft, then verify the new description in WooCommerce. Approve an SEO
draft and an image draft and inspect the SEO editor and Media Library fields.
Change a field manually before approving its draft and check for a `409`.
Finally, run the same scheduled queue twice and confirm its preview skips
current pending drafts. The [disposable test suite](../tests/README.md) runs
against a local provider fixture.
