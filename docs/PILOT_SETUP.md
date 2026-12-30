# Pilot setup on a staging site

For an agency setting up Product Data Generator 0.2.0 on a client's staging site
and running about 100 products as drafts for review. Work on staging only.

## 1. Requirements and install

- WordPress 7.0+, PHP 7.4+ and WooCommerce 7.0+ (WooCommerce may ask for newer).
  Checked on WordPress 7.2 and WooCommerce 11.4.2.
- HTTPS, needed for the reviewer's application password.
- Rank Math or Yoast SEO, if the pilot includes SEO fields.
- A review tool that uses the [draft REST routes](MATCHER_INTEGRATION.md), such as
  Matcher. WordPress has no draft review screen.

Back up the staging site, then install the plugin and the Anthropic provider with
Composer. From the folder that holds `wp-content` (the first command
creates `composer.json` on a site that has none):

```sh
[ -f composer.json ] || composer init --no-interaction --name=store/staging-site
composer config repositories.wpackagist composer https://wpackagist.org
composer config repositories.pdg vcs https://github.com/Nicscott01/product-data-generator
composer config allow-plugins.composer/installers true
composer require composer/installers nicscott01/product-data-generator:^0.2 wpackagist-plugin/ai-provider-for-anthropic
```

`^0.2` needs the published `v0.2.0` release. If the site already manages plugins
with Composer (Bedrock, for example), keep its existing installer paths and
`wpackagist` entry and run only the lines that are missing. Commit
`composer.json` and `composer.lock` wherever the site keeps them.

In **Plugins**, activate WooCommerce, then **AI Provider for Anthropic**, then
**Product Data Generator**.

## 2. The store's own AI key

The store creates the key in its own Anthropic account, so usage is billed to the
store. A person with access to that account enters it on the staging site under
**Settings > Connectors**. Never send the key by email or chat.

## 3. Require draft review

Open **Products → AI Content Settings**, tick **Require draft review**, enter the
store's brand voice and press **Save Settings**. It is off on a new install. Do
this before creating a queue: with it off, a queue writes to live products.

## 4. Reviewer account

1. In **Users → Add User**, create an account used only for review, with the
   role **Product Draft Reviewer**.
2. On that user's edit screen, under **Application Passwords**, add one for the
   review tool. Put it straight into the tool or a shared password manager, not
   into email or chat.

**This role covers the whole catalog.** An account with it can read, generate,
edit, approve and reject drafts for every product, without edit rights to any of
them.

## 5. Back up with a product export

Do this before anything is approved.

**First ask the store to stop editing the picked products' descriptions, short
descriptions and SEO fields**, including by import or sync, from this export until
the last draft is approved and any restore is done.

1. Open **Products → All Products → Export**.
2. Leave columns, product types and categories at "all", choose **Yes, export all
   custom meta**, and press **Generate CSV**.
3. Keep the file unchanged. It holds descriptions, short descriptions and SEO
   fields. It does not hold image alt text.

## 6. Pick about 100 products

The store first confirms the product facts are right and that it has the rights
to any source text it supplies.

1. Open **Products → All Queues**, press **Add New Queue** and name the queue.
2. Under **Products**, pick by **Categories**, or list IDs or names under
   **Specific products**. Set **Limit** to `100`. Products must match every field
   you fill in. With no **Status** ticked, only published products are picked.
3. Under **Generation Settings**, tick **Product Description**, **Product Short
   Description** and **SEO-Optimized Content**. SEO needs Rank Math or Yoast.
   Alt text is optional.
4. Leave **Enable recurring cron runs** unticked.
5. Press **Create Queue** to save it. Saving a queue does not run it.

## 7. Preview and run

1. Press **Preview Queue** and check the product list and counts.
2. Press **Start Queue**. The summary should say it prepares drafts for review and
   that no product changes until someone approves a draft. If it does not, press
   **Cancel** and check step 3. Then press **Start now**. The count there is of
   requests: each SEO request makes three drafts, so 100 products with the three
   templates make 500 drafts.
3. Watch **Progress**. Background work depends on WP-Cron, and requests run one
   at a time, at least five seconds apart, so the 300 requests for 100 products take 25 minutes or more.
   On a quiet staging site, run this in a shell on the server until Progress
   reaches the total, then stop it with Ctrl+C:

   ```sh
   while true; do wp action-scheduler run; sleep 5; done
   ```

   Without it, a cron job once a minute moves only a few drafts each time, and
   the run takes hours.

A draft run does not fetch product data, replace images or change product status.

## 8. Review and approve

When the run finishes, and before the first approval, export the products again as
in step 5 and keep that file too.

Write down the `id` of each draft approved for this pilot (the approve response
and the approved list both return it).

Matcher itself has not been tested end to end with this version: try it on a few
products on staging first.

The reviewer reads each draft beside the live value in the review tool, edits it
if needed, then approves or rejects it. Without Matcher, use the
[REST routes](MATCHER_INTEGRATION.md#rest-contract). Approval writes that field to
the product straight away. Rejected and unreviewed drafts change nothing.

A draft becomes stale if its live field changes first; regenerate it.

## 9. Undo, or restore from the export

- **Undo this run** works only for runs made with draft review **off**. It does
  not undo approved drafts.
- Keep the store's editing pause (step 5) on until the restore is done.
- To take back approvals, restore from the step 5 export **one field at a time**.
  An import overwrites every column it contains, including staff edits.
  1. List approvals with `GET /drafts?status=approved`. Follow `next_page` until it
     is null, even past empty pages. Use only the draft ids written down in step 8.
  2. Export once more to see what is stored now. Restore a field only if you can
     show both of these. Otherwise skip it and handle it by hand;
     the step 8 export holds what staff had written before approval.
     - **Before approval it matched the step 5 export:** the step 5 and step 8
       exports have the same value, and nobody edited it after that.
     - **It still holds the approved text:** the stored value (this new export, or
       the editor's Text tab) is the same as `draft_text`, markup included. A CSV
       writes line breaks as `\n`. `live_text` is a cleaned display value, so do
       not rely on it: where markup differs, look at the stored text.
  3. For one field, copy the step 5 export and keep only two columns, **ID** and
     that field (**Description**, **Short description**, or one `Meta: rank_math_…`
     or `Meta: _yoast_wpseo_…` column). Keep only the rows that passed step 2.
  4. In **Products → All Products → Import**, choose the copy, tick **Update
     existing products**, and check the column mapping before running it.
  5. Repeat steps 3 and 4 for each other field.
- Check a restored product. An empty cell clears the field. An SEO field that was
  empty on every product has no column in the export, so the importer leaves it as
  it is now: clear it by hand. Alt text is not restored.

## 10. What to record

| Record | How |
| --- | --- |
| Agency hours | Setup, review support and fixes, logged as you go |
| Store hours | Fact checking, review and approval |
| Share of drafts approved unchanged | Approved drafts with no edit ÷ all drafts reviewed (approved plus rejected). In `GET /drafts?status=approved`, an unchanged draft has no `edited_text`, or one equal to `generated_text`. Follow `next_page` until it is null. |
| AI cost | The store's Anthropic console, usage for the pilot key, before and after the run |

## Known limits

- The reviewer role covers the whole catalog (step 4).
- Drafts can only be reviewed through the REST routes.
- Custom steps, images and status changes are not undone.

The following apply to runs that write directly (draft review off):

- If a worker past the scheduler's failure period is in fact still inside a save,
  that save can finish after Undo.
- If another plugin duplicates an SEO row in the moment between the check and the
  write or restore, that row can also be changed.
- A queue's Undo can be held up briefly by another run of the same queue.
- Actions that run before a save (such as `pre_post_update` or `update_post_meta`)
  can fire for a write that then loses to a competing save.
- A competing edit made in the short moment after a write can be recorded as the
  run's own.
- Nested save confirmations for the same product and template can satisfy the
  outer one.
- If an SEO restore fails and a retry succeeds, the field's "generated" marker can
  stay.
