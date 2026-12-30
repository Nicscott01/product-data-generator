# Compatibility checks

Run these from the editable Product Data Generator repository. The adapter suite
needs PHP 7.4+ and no external dependencies:

```sh
composer validate --strict
composer test
php test-autoloader.php
python3 tests/package.py /private/tmp/product-data-generator-0.1.0-review.zip
```

`package.py` reads the working tree and export attributes, so it includes the
uncommitted implementation without changing the Git index. It checks every
runtime PHP file for obsolete SDK/autoloader references and checks the archive
for SDK/PSR copies. Tests and debug scripts are excluded from releases.

## Disposable integration site

Never run these tests on an existing client site. They create synthetic products,
queues, and scheduled actions, then delete their own fixtures. The HTTP test
additionally stores synthetic request diagnostics in `pdg_test_last_request`.

The implementation was exercised at `/private/tmp/pdg-wp71-compat/wordpress`
using official WordPress 7.1, WooCommerce 11.1.1, AI Provider for Anthropic 1.0.4,
and SQLite Database Integration 3.0.2, on PHP 8.4.16 and WP-CLI 2.12.0.

To reproduce in a new temporary directory:

1. Download official WordPress 7.1, WooCommerce, and the Anthropic provider.
2. Create a **new** local database. For SQLite, install the official SQLite
   Database Integration plugin and copy its `db.copy` to `wp-content/db.php`.
3. Create the WordPress config and install the disposable site at
   `http://127.0.0.1:8097`. The HTTP harness expects the local-only user
   `pdg-test` with password `local-test-only`. Never use that password elsewhere.
4. Set these constants in the disposable config:
   `WP_ENVIRONMENT_TYPE='local'`, `PDG_COMPAT_TEST=true`,
   `DISABLE_WP_CRON=true`, `WP_DEBUG=true`, `WP_DEBUG_LOG=true`,
   `WP_DEBUG_DISPLAY=false`.
5. Copy `tests/provider-fixture.php` to that site's
   `wp-content/mu-plugins/pdg-fixture.php`. It intercepts all provider HTTP and
   blocks other external HTTP. It supplies a deliberately invalid placeholder
   credential only within this disposable site. Do not copy it into a real site.
6. Extract the release archive to `wp-content/plugins` and activate WooCommerce,
   AI Provider for Anthropic, and Product Data Generator in this site only.
7. Run the following, substituting your temporary site path:

```sh
for scenario in success missing-provider missing-credentials invalid-credentials unavailable-model unavailable-preference generation-401 generation-500 disabled; do
    PDG_TEST_MODE="$scenario" wp --path=/private/tmp/pdg-wp71-compat/wordpress eval-file tests/wordpress.php || exit
done
wp --path=/private/tmp/pdg-wp71-compat/wordpress eval-file tests/products.php
wp --path=/private/tmp/pdg-wp71-compat/wordpress eval-file tests/retries.php
wp --path=/private/tmp/pdg-wp71-compat/wordpress eval-file tests/bulk.php
```

`bulk.php` covers empty-only queue writes, Undo, SEO failures and queue status.
`guards.php` (run like `retries.php`, with `PDG_TEST_MODE=success`) covers failed and
interleaved writes, stale confirmations, custom-save confirmation and history cleanup.

`products.php` covers the queue product fields, queues saved before them, Generate
and Apply, HTML cleaning and product permissions. `wordpress.php` needs WordPress
7.0 or newer.

The suite uses real core prompt builders, the official provider's discovery,
authentication, serialization, response parsing, and errors; actual WooCommerce
products; and stored Action Scheduler actions. It executes actions deterministically
rather than waiting for cron. It does not call a paid AI API or validate real keys.
The compatibility suite exercises the existing Yoast metadata branch with a
marker class. Run the draft suite with installed SEO plugins to check the
metadata used by each.

```sh
wp --path=/disposable/site plugin activate seo-by-rank-math
wp --path=/disposable/site eval-file tests/drafts.php
wp --path=/disposable/site plugin deactivate seo-by-rank-math
wp --path=/disposable/site plugin activate wordpress-seo
PDG_TEST_SEO=yoast wp --path=/disposable/site eval-file tests/drafts.php
wp --path=/disposable/site plugin deactivate wordpress-seo
PDG_TEST_SEO=none wp --path=/disposable/site eval-file tests/drafts.php
```

Install both SEO plugins on the disposable site before running those commands.
The draft suite covers draft storage and visibility, stale approval, staff
edits, regeneration instructions, Rank Math and Yoast metadata, alt text, and
rate-limited queue work.

Retry limits and the "Needs attention" list:

```sh
PDG_TEST_MODE=success wp --path=/disposable/site eval-file tests/retries.php
```

Run the web server in a separate terminal:

```sh
php -S 127.0.0.1:8097 -t /private/tmp/pdg-wp71-compat/wordpress
```

Then run:

```sh
python3 tests/http_checks.py /private/tmp/pdg-wp71-compat/wordpress
```

This logs in through WordPress, opens the actual product editor, obtains its
nonce, and calls the same AJAX action as the Generate button. It also exercises
authenticated HTTP REST, real product saves, and failure timestamp preservation.
It also creates temporary WordPress application passwords and verifies access
to every draft route and publication of a staff edit.

For the old-core guard, install a separate disposable WordPress 6.9.7 site, copy
the plugin, and run `wp --path=/disposable/old-core plugin activate product-data-generator`.
The command must fail with the WordPress 7.0 minimum-version message.

Live API generation, production database behavior, and the full site's dependency
graph remain separate staging/deployment checks. See
[the implementation review](../docs/WORDPRESS-7.1-IMPLEMENTATION-REVIEW.md) and
[the Matcher staging walkthrough](../docs/MATCHER_INTEGRATION.md#staging-check).
