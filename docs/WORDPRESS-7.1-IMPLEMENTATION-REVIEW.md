# WordPress 7.1 compatibility implementation review

Date: 2026-09-20. Target release: Product Data Generator 0.1.0.

This document records the implementation review before source publication.
The original bootstrap conflict was
reproduced and its removal verified on real WordPress 7.1. Generation paths were
tested against real core/provider code with controlled HTTP fixtures. **Live
provider generation and the full target-site deployment remain unverified.**
This is not a claim that the production site is ready to upgrade.

## Scope and preserved state

- Editable repository: `web/app/plugins/product-data-generator-dev`, branch
  `main`, original HEAD `f1dd655` (Fix queue reconciliation).
- Parent Bedrock repository: branch `dev`, original HEAD `fea6a53`; unchanged.
- The pre-existing untracked `docs/WORDPRESS-7.1-AI-CLIENT-COMPATIBILITY-SPEC.md`
  was read in full and left unchanged.
- The initial review was left unstaged and uncommitted. The subsequent user
  instruction authorizes committing, tagging `v0.1.0`, and pushing this plugin
  repository only; the Bedrock update and production deployment remain separate.
  No production credentials were read, copied, or changed. All activation and
  data changes occurred in disposable sites under `/private/tmp/pdg-wp71-compat`.
- The parent manifest requests `roots/wordpress:^6.9`, its lockfile records
  `roots/wordpress:7.1.1`, and its local installed core reports `6.9.8` in
  `wp-includes/version.php`. Resolve this existing mismatch during rollout
  preparation. The specification's production baseline is 6.9.7; production was
  not contacted to verify that baseline during this task.

## Implementation and exact files

All paths below are relative to the editable plugin repository.

| Files | Change and reason |
| --- | --- |
| `composer.json` | PHP-only runtime requirement; removes standalone SDK and discovery allowance; adds package description/license and `composer test`. |
| `composer.lock` | Removed: no runtime libraries remain to lock. |
| `vendor/` (all 260 formerly tracked files) | Removed the entire legacy SDK, PSR interfaces, HTTP/discovery/cache dependencies, generated autoloader, and bundled package development files. |
| `.gitignore` | Excludes future local Composer vendor output. |
| `.gitattributes` | Excludes tests, debug scripts, and the input specification from release archives. |
| `product-data-generator.php` | Version/constant 0.1.0, WordPress minimum 7.0, no vendor loader, administrator notice and early return if core AI is absent. |
| `init.php` | Removes all standalone-client initialization/imports; keeps plugin subsystem initialization. |
| `includes/class-ai-client-adapter.php` | New shared `wp_ai_client_prompt()` boundary, support check, model/token/temperature configuration, and bounded errors. |
| `includes/class-ai-generator.php` | Generator, REST, and helper calls use the adapter. Existing public message/settings helpers delegate to it. Existing AI parameter filter now correctly supplies its filtered messages to the request. |
| `includes/class-admin-ui.php` | Manual AJAX calls the adapter, retaining its context, null temperature, 2000 tokens, JSON shape, timestamp and save hooks. |
| `includes/queue/class-queue-processor.php` | Queue calls the adapter, retaining context, 2000 tokens, temperature clamping, error logging, result records, and reconciliation. |
| `includes/class-template-config.php` | Retains the unused legacy `model` key with `null` defaults instead of misleading GPT IDs. Token/temperature/preset behavior stays unchanged. |
| `includes/class-template.php` | Updates the prompt-message docblock. |
| `examples.php` | Removes ineffective GPT model assignments and nonexistent model-result metadata; clarifies temperature opt-in. |
| `README.md` | New requirements, installation/provider ownership, model policy, troubleshooting, and 0.1.0 changelog. |
| `QUICKSTART.md` | Core/provider setup, provider-agnostic presets/examples, correct result metadata. |
| `ARCHITECTURE.md` | Core entry point, shared adapter, initialization and request flow. |
| `FILE_STRUCTURE.md` | New adapter/tests, no vendor/lockfile, corrected requirements and model configuration. |
| `TEMPLATE_SYSTEM.md` | Core/provider prerequisites, provider-agnostic configuration and error checks. |
| `EXTENDING.md` | Adapter example, exact filter contexts, advisory model preferences, temperature rules and error semantics. |
| `docs/QUEUE_SYSTEM.md` | Current provider/core prerequisites and temperature behavior. |
| `docs/IMPLEMENTATION_SUMMARY.md` | Removes obsolete temperature slider guidance and links this review. |
| `tests/adapter.php` | Dependency-free adapter/error/guard contracts. |
| `tests/provider-fixture.php` | Disposable-only interception of official Anthropic HTTP and synthetic diagnostic capture. |
| `tests/wordpress.php` | Real WordPress/WooCommerce/provider/Action Scheduler integration matrix. |
| `tests/http_checks.py` | Frontend, authenticated admin/editor, AJAX, REST, saved fields, timestamps and manual settings. |
| `tests/package.py` | Builds/inspects the uncommitted release without staging; checks dependencies and runtime references. |
| `tests/README.md` | Reproduction instructions and test limits. |
| `docs/WORDPRESS-7.1-IMPLEMENTATION-REVIEW.md` | This review, evidence, remaining checks and rollout prerequisites. |

After publication, the detailed removal list is available with
`git diff --name-only --diff-filter=D v0.0.8 v0.1.0 -- vendor`.
A complete file manifest and review ZIP are also saved in the disposable test
directory, outside either repository.

## API and model decisions

Inspected the official WordPress 7.1 distribution: core PHP AI Client 1.3.1 and
`WP_AI_Client_Prompt_Builder`, including its support/error behavior. The plugin
only calls the public entry point and public builder methods; it does not depend
on core's private HTTP/discovery/cache classes. [Core API reference](https://developer.wordpress.org/reference/functions/wp_ai_client_prompt/).

The official Anthropic provider 1.0.4 registers at `init` priority 5, discovers
models dynamically through the authenticated models endpoint, and advertises
sampling support according to model family. Its release includes only the
provider, with no standalone client SDK. [Official provider](https://wordpress.org/plugins/ai-provider-for-anthropic/).

`claude-opus-4-8` is a real documented Anthropic model ID; it was not rejected as
a typo. Current documentation also lists newer model families. Its availability
for the target site's account cannot be verified without that account's configured
provider. An unconditional Anthropic default is brittle across accounts and
providers, so defaults are now empty and core chooses a compatible text model.
The site retains its model-preference filter. [Anthropic model identifiers](https://platform.claude.com/docs/en/about-claude/models/model-ids-and-versions),
[current model overview](https://platform.claude.com/docs/en/models/overview).

Core's `using_model_preference()` is advisory: an unavailable preferred model
falls back to another compatible model. This was observed in the real-core test
and matches the specification's fallback-or-error matrix. When **no compatible
model is available**, the adapter returns an actionable unsupported error.
Preferences are not a provider/model allowlist. Site-specific cost and output
quality decisions should be confirmed before deployment.

Core collapses some provider availability/credential failures to a false support
check. Those receive `pdg_ai_text_generation_unsupported` with provider,
credential, model/settings and AI-enable instructions. A `WP_Error` returned by
core's generating method retains its object, code, message and data; tested
401/500 statuses remain intact. Unexpected throwables become
`pdg_ai_generation_exception`; missing core becomes `pdg_ai_client_unavailable`.

## Commands and results

Commands run from the plugin source unless a path is specified. The disposable
test root is `/private/tmp/pdg-wp71-compat`; no existing client database was used.

| Check / command | Result |
| --- | --- |
| `php -l` on every changed/new PHP file | Passed, 12 files on PHP 8.4.16. |
| `composer validate --strict` | Passed; runtime dependency list contains only PHP. |
| `composer test` | Passed: 22 adapter assertions plus 4 missing-core/bootstrap assertions. |
| `php test-autoloader.php` | Existing check passed; queue class file resolves. |
| `python3 tests/package.py /private/tmp/pdg-wp71-compat/product-data-generator-0.1.0-review.zip` | Passed; no legacy runtime references, SDK, unscoped PSR files, or vendor autoloader. Tests are excluded. |
| Isolated consumer `composer install --no-plugins --no-scripts --no-interaction`, with only this local package and Packagist disabled | Passed; dependency graph contains only `nicscott01/product-data-generator:0.1.0`. |
| Consumer `composer why wordpress/wp-ai-client --locked --no-plugins --no-scripts` | Expected package-not-found result: absent. All eight unwanted SDK/PSR/HTTP packages are absent from its lockfile. |
| Parent `composer why --locked wordpress/wp-ai-client --no-plugins --no-scripts` and corresponding PHP client query | Read-only check still shows old PDG 0.0.8 -> WP client 0.2.1 -> PHP client 0.3.1. Parent was deliberately not updated. |
| `wp --path=/private/tmp/pdg-wp71-compat/wordpress core version` | Passed: 7.1. |
| `wp --path=/private/tmp/pdg-wp71-compat/wordpress plugin status product-data-generator` | Passed: Active, 0.1.0. |
| WP-CLI bootstrap with isolated consumer `vendor/autoload.php` loaded before core | Passed: `7.1 / PDG 0.1.0`; plugin status also passed. |
| Same bootstrap with the old vendor tree exported from plugin HEAD | Expected failure: reproduced the exact scoped/unscoped `sendRequestWithOptions()` declaration fatal. The old tree was only loaded for this isolated reproduction. |
| `PDG_TEST_MODE=<scenario> wp --path=/private/tmp/pdg-wp71-compat/wordpress eval-file tests/wordpress.php` | Passed all nine scenarios, 360 assertions total; table below. |
| `python3 tests/http_checks.py /private/tmp/pdg-wp71-compat/wordpress` | Passed: 47 assertions. Frontend/admin/editor return 200; manual AJAX and HTTP REST success/error paths, context, tokens, saves and timestamps verified. |
| `wp --path=/private/tmp/pdg-wp71-compat/wp69/wordpress plugin activate product-data-generator` | Expected rejection on real WordPress 6.9.7: requires WordPress 7.0; no activation. |
| `git diff --check` and final source/package review | Passed. No secrets, downloaded dependencies, databases or build ZIPs added to source. |

The final 35-file review ZIP was extracted and installed in the disposable site;
bootstrap and a helper generation smoke test also passed from that archive.
Fresh log windows contain no fatal, declaration-compatibility or duplicate-class
errors. WP-CLI plugin status emitted a WordPress update-check warning because
the fixture deliberately blocks external HTTP; the command still exited zero.
An early WooCommerce translation notice occurred during test-site activation.
The intentional legacy-fatal reproduction and initial test-harness development
failures are outside the final clean log windows.

The generation matrix uses WordPress 7.1, WooCommerce 11.1.1, official Anthropic
provider 1.0.4, SQLite Database Integration 3.0.2, PHP 8.4.16, WP-CLI 2.12.0.

| Scenario | Assertions | Result |
| --- | ---: | --- |
| `success` | 50 | Helper/REST saves, filters, output shapes, all three template jobs, SEO metadata, context, token limits, temperature opt-in and queue reconciliation pass. |
| `missing-provider` | 37 | Unsupported error; no message request or false success; restart/reconciliation remain bounded. |
| `missing-credentials` | 37 | Unsupported error; product content and generation timestamps unchanged. |
| `invalid-credentials` | 37 | Discovery 401 becomes actionable unsupported error; no text generation attempted. |
| `unavailable-model` | 37 | Empty advertised model list returns actionable unsupported error. |
| `unavailable-preference` | 50 | Core falls back from a nonexistent preference to an available compatible model. |
| `generation-401` | 38 | Core credential error and 401 data preserved through helper/REST; queue records failure. |
| `generation-500` | 37 | Core upstream error and 500 data preserved; queue records failure. |
| `disabled` | 37 | AI-disabled environment returns actionable unsupported error. |

Total: **433 passing assertions**, plus syntax, Composer, archive, bootstrap,
minimum-version and existing autoloader checks. Integration actions were stored
and executed through Action Scheduler's action objects, then completed and
reconciled. Missing worker records become failures; repeating reconciliation
does not inflate counts. Failed generation never changes `_pdg_generations` or
runs success/save hooks. Manual generation retains the existing automatic
description/excerpt save behavior; helper/REST timestamp behavior is unchanged.

## Remaining verification and prerequisites

1. **Real API credentials/generation:** no real API key was supplied to the
   disposable site. Successful paid Anthropic calls, real invalid-key responses,
   account model inventory and output quality remain untested. Offline fixtures
   test the real provider's code but cannot prove service/account access.
2. **Browser interaction:** the real editor and its authenticated AJAX action
   were exercised over HTTP; visual button/preview interaction was not clicked.
   Inspect this on staging with representative books and site-specific templates.
3. **Production stack:** tests used an isolated SQLite database. An attempted
   private MySQL initialization crashed before WordPress setup, so production
   MySQL behavior, concurrent queue workers and the full site plugin set were
   not exercised. Existing queue algorithms were not changed. No PHP 7.4 or
   WordPress 7.0 runtime matrix was run; the declared minimums remain 7.4/7.0.
4. **Atomic Bedrock update:** after the authorized plugin publication and separate
   site-update authorization, update only core, PDG and the official
   Anthropic provider in one coherent site lockfile change. Resolve the existing
   manifest/lock/local-core mismatch first. Prefer the WordPress plugin
   distribution (`wpackagist-plugin/ai-provider-for-anthropic`) so the site owns
   installation/activation without reintroducing a standalone SDK dependency.
5. **Dependency graph:** solve and review the full Bedrock lockfile. The isolated
   consumer proves PDG no longer requires the SDK; it does not prove no other
   site dependency installs it. Confirm neither standalone client can load before
   core, and remove old transitive copies only when no other package needs them.
   Do not manually patch a generated autoloader or core.
6. **Provider setup:** ensure the separate provider will be active and the
   existing site-owned Anthropic connector credential is available. No secrets
   belong in the plugin or repository. Confirm preferred model/cost policy.
7. **Backup/deploy/rollback:** verify the exact SpinupWP target and recoverable
   backup. Deploy core/plugin/provider/lockfile together; do not deploy 0.1.0
   alone to 6.9. Verify core/plugin bootstrap, authenticated admin, all generation
   paths, queue errors and fresh logs. Roll back the one atomic site commit and
   lockfile to the verified previous core/plugin combination if needed. This
   plugin change introduces no database migration.

## Once-over priorities

- Read the adapter's support/error boundary and empty model defaults first.
- Check the three narrow call-site changes and preserved public helpers.
- Review the intentional correction to filtered request messages and the unused
  `ai_settings.model` defaults changing to null.
- Confirm advisory model fallback is acceptable for the target site's quality and
  cost requirements; use a site-owned policy when more control is needed.
- Review the existing manual auto-save behavior, product field mapping and
  site-specific hooks on staging with real book templates.
- Verify the large diff is the 260-file vendor deletion plus the obsolete
  lockfile, and keep the pre-existing specification separate from new work.
- Complete the live-provider and atomic Bedrock checks above before deployment.

The initial review snapshot contained 17 modified tracked
files, 261 tracked deletions (vendor plus lockfile), 10 new implementation/test/
documentation files, and the one pre-existing untracked specification. The
authorized publication includes the implementation, tests and review documentation;
the pre-existing specification stays untracked. The parent repository remains
unchanged on `dev`.
