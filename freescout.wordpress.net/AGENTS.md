# AGENTS.md — freescout.wordpress.net

Context for AI coding agents and developers working on the WordPress.org FreeScout helpdesk. Read the [root AGENTS.md](../AGENTS.md) first; this file only covers what is specific to FreeScout.

---

## What Lives Here

[FreeScout](https://github.com/freescout-help-desk/freescout) is a Laravel helpdesk. This folder contains **only our own FreeScout modules**, never FreeScout core:

- `Modules/<Name>/` — one directory per module (`module.json`, `Providers/`, `Http/`, `Resources/`, `Database/Migrations/`, `Public/`, `tests/`).
  - `WPOrgAkismet` — checks new conversations from senders with Akismet (`rest.akismet.com`, its own key), and reports agents' corrections.
  - `WPOrgApi` — endpoints WordPress.org calls, signed with the same secret the other way around (`X-WPOrg-Signature`, see `Services/SignedRequest.php`), outside the `web` middleware. So far, a mailbox's saved reply by name, for the plugin directory's scripts.
  - `WPOrgFreeScoutImport` — imports other FreeScouts' mailboxes (WordCamp US's first) from their APIs, page by page on the queue, without the events live email fires. Each FreeScout is a source, and everything imported is matched up by source and its own IDs. Conversations get new numbers here, and keep their old one for lookup; Message-IDs, which the API doesn't give, come from a file its `bin/export-message-ids.php` writes on the source's server. Administrators run it under Manage » FreeScout Import. Remove it once no FreeScout is left to move.
  - `WPOrgHelpScoutImport` — imports HelpScout mailboxes' conversations, with their tags and custom fields, and their saved replies, from HelpScout's API, page by page on the queue, without the events live email fires, and points WordPress.org's copy of conversations at the imported ones as each mailbox switches. Administrators run it under Manage » HelpScout Import. Remove it once every mailbox has moved.
  - `WPOrgPluginReview` — the latest plugin review of a conversation in its sidebar, for the plugins team: the details, flags, and issues of its review emails' Review ID lines. It indexes which replies are review emails, and of what type; `php artisan wporgpluginreview:index` indexes them again. Only in the plugins team's mailbox, and, with the Teams module, only for members of the teams whose names start with "Plugin". Issue names and replies to copy are in its `Services/IssueNames.php` and `Services/FlagReplies.php`. The index keeps each review email's plugin ID too, which the API's conversation list takes as `reviewPluginId`.
  - `WPOrgSidebar` — WordPress.org panels in the conversation sidebar, loaded over AJAX from `api.wordpress.org/dotorg/freescout/`.
  - `WPOrgSite` — tweaks for how WordPress.org runs FreeScout, rather than features; add new ones here instead of starting a module. So far: the WordPress mark, a Modules page that lists only installed modules and neither updates nor deletes them, redirects for HelpScout's conversation links and replies to HelpScout's emails into the conversations they were imported as, merge and assign endpoints for the API (`POST /api/conversations/{id}/merge`, and `/assign`, which takes the Teams module's teams), and conversation UX (keyboard shortcuts, `/` for saved replies, a collapsible sidebar, pinned notes and headers, an alternate design, deleting automated users' notes), each documented in its README along with the core gotchas they work around (`#app`'s `overflow: hidden`, Summernote's caret, core's global `scrollTo()`).
  - `WPOrgSSO` — logs agents in through login.wordpress.org's SAML identity provider (wp-saml-idp, in the private dotorg repository), and connects every user to a WordPress.org account. Its SAML library is committed in its `vendor/`: FreeScout doesn't install module dependencies. After changing its `composer.json`, run `composer install --no-dev` in the module and commit `vendor/` (`git add -f`: the root `.gitignore` ignores it).
  - `WPOrgTeams` — grants mailbox access and user permissions through the Teams module's teams: a team's page gets a Permissions group, and each member's `mailbox_user` rows and `permissions` are rewritten to exactly what their teams grant whenever a team changes. A user's Teams page replaces core's Permissions page. The team form has no hook, so the module renders Teams' own `teams::update` and inserts its fields before the Save button.
  - `WPOrgWebhooks` — queues conversation events to `api.wordpress.org/dotorg/freescout/webhook.php`, which records contributor stats, and keeps the copy of conversations (`wporg_helpscout`) the plugin directory reads.
- `tests/` — shared PHPUnit bootstrap and base `TestCase`.

Paid modules must never be committed here.

The api.wordpress.org side lives in `api.wordpress.org/public_html/dotorg/freescout/`. Requests are JSON, signed with an HMAC-SHA256 of the body in `X-FreeScout-Signature` (shared secret: `WPORG_API_SECRET` here, `FREESCOUT_SECRET` there) and rejected after 15 minutes. `WPOrgSidebar/Services/ConversationPayload.php` and `WPOrgWebhooks/Services/EventPayload.php` define what's sent; change them together with the endpoints that read them. The sidebar inserts the endpoints' HTML as-is, so they must escape everything they output. Mark it up with the `wporg-sidebar-*` classes that `WPOrgSidebar/Public/css/sidebar.css` styles, statuses with `render_badge()`, and section sizes with `render_count()`, instead of inline styles; the local mock serves panels recorded from them, in `environments/freescout/mock-api/panels/`.

"Customer" is FreeScout's term (`App\Customer`); in our own names and text, use "sender".

---

## FreeScout Core Is Not Ours

> [!IMPORTANT]
> The systems team installs and updates FreeScout core on production **independently of this repository**, on their own schedule. We do not pin, patch, or deploy core. Every module here must keep working when core changes underneath it.

### Why this matters

A module that breaks after a core update can take down the **entire helpdesk**, not just itself:

- An `\Exception` thrown while a module registers (its provider's `register()`, or its files) is logged and skipped on page loads and CLI, but re-thrown on form submissions, so actions like sending a reply fail. FreeScout only deactivates the module if that happens during activation from the admin UI, or for a "No such file or directory" error (see `modules.register_error` in core's `AppServiceProvider`).
- Anything thrown from a provider's `boot()` isn't caught at all, and fails every request.
- Core catches `\Exception` only. A PHP `\Error` (`Error`, `TypeError`, `ArgumentCountError` — e.g. a core class, method, or signature that changed) is never caught.
- Exceptions thrown later, inside hook callbacks, are not caught by core at all.
- `requiredAppVersion` in `module.json` is **advisory only**: the admin UI shows a warning, but nothing prevents the module from loading on an older core.

### Rules for every module

1. **Integrate only through public extension points.** Use Eventy hooks (`\Eventy::addAction()` / `\Eventy::addFilter()`, `@action` / `@filter` in Blade), public model methods, `\Option`, and meta helpers. Do not override core views, extend or depend on classes under core's `overrides/`, or reach into private/protected internals. The test harness is the exception: it extends core's `TestCase`, since a core change there can only break the tests, not the helpdesk.
2. **Fail soft in the service provider.** Wrap anything in `boot()` / `register()` that touches core APIs beyond hook registration in `try { … } catch ( \Throwable $e ) { \Log::error( … ); }` so a failure disables the feature, not the site.
3. **Fail soft in hook callbacks.** Callbacks that call external services (e.g. WordPress.org APIs) or less stable core APIs must catch `\Throwable`, log, and return the unmodified value (filters) or render nothing (actions).
4. **Feature-detect instead of assuming a version.** Guard calls to newer core APIs with `class_exists()` / `method_exists()`, or compare against `config( 'app.version' )` via `\Helper::checkAppVersion()`. Keep `requiredAppVersion` accurate anyway, as documentation.
5. **Never hard-depend on a paid module.** Most contributors don't have paid modules locally. Check that a paid module is active (`\Module::isActive( 'alias' )`) before using it and degrade gracefully otherwise. Declare `requiredModules` only when the module is meaningless without the paid module.
6. **Migrations must be additive and idempotent.** Core runs `migrate --force` on every update; guard with `Schema::hasTable()` / `Schema::hasColumn()`, and never alter core tables. Register them with `$this->loadMigrationsFrom()`, so the `migrate` that deploys run (through `freescout:after-app-update`) picks them up.
7. **Switch a module off before its code is removed, and remove the code in a later deploy.** FreeScout caches its module list. If a module's code disappears while it's still on, every request fails, including every `artisan` command, until someone deletes the cache on the server.
8. **Recover from a broken update by reverting it.** A module that breaks FreeScout’s boot also breaks `artisan`, so it can’t be switched off. Revert the commit; production’s next sync, within 5 minutes, deploys the revert and runs `php artisan freescout:after-app-update`.

### Testing against core

Tests run inside the local environment (`environments/freescout/`), against a real FreeScout and database:

```bash
npm --prefix environments run freescout:test                          # from the repo root
npm --prefix environments run freescout:test -- --filter SidebarTest  # extra arguments go to PHPUnit
FREESCOUT_REF=master npm --prefix environments run freescout:start    # try upcoming core changes
```

**In a worktree or second checkout:** the compose project name defaults to `wporg-freescout`, so `freescout:*` commands reach whichever environment runs under that name. To run a separate one, with its own database, storage and image, pass the same `COMPOSE_PROJECT_NAME` (plus free `FREESCOUT_PORT`, `MAILPIT_PORT` and `MOCK_IDP_PORT`) to `freescout:start` and to every later `freescout:*` command, `freescout:stop` and `freescout:destroy` included. Leave it off one and the command runs against the `wporg-freescout` environment instead, or fails with `service "app" is not running` if that isn't up; `freescout:destroy` without it deletes that environment's database and storage. Repeat a `FREESCOUT_REF` other than `dist` the same way, since the database and storage are named after it too. `docker compose ls` lists the projects that are up.

`npm --prefix environments run freescout:logs` shows the web server and the mock API's record of every webhook event. What modules log with `\Log::error()` goes to FreeScout's app log instead (also under Manage » Logs in the UI):

```bash
npm --prefix environments run freescout:env -- exec app bash -c 'tail -f storage/logs/laravel-*.log'
```

Modules aren't active in the test database, so each test registers the provider under test (`$this->app->register( … )`). Registering after boot leaves module routes out of the name index; call `$this->app['router']->getRoutes()->refreshNameLookups()` before using `route()`. CI runs the suite against the latest `dist` release and `master` on every change and daily, since core updates don't come with a commit here.

---

## Module Conventions

- **Naming:** prefix modules with `WPOrg` (directory `WPOrgSidebar`, alias `wporgsidebar`). Aliases are lowercase, unique, and must never change — they key the module's DB state, options, views (`wporgsidebar::view`), and public asset path.
- **Name and icon:** `name` in `module.json` is what Manage » Modules shows (`WP.org Sidebar`), and what `module:enable` looks the module up by. `img` points at `Public/img/icon.svg`, a module-specific icon on the `#3858e9` tile. A module for another product, like `WPOrgAkismet`, uses that product's own mark and colors instead.
- **`authorUrl` / `detailsUrl`:** never point these at `freescout.net`. Core treats such modules as official and requires a paid license activation.
- **Activation state** lives in the `modules` DB table; the `active` field in `module.json` is ignored by core.
- **Configuration** comes from the environment: `WPORG_API_URL` and `WPORG_API_SECRET`, and `WPORG_AKISMET_KEY` for `WPOrgAkismet`, `WPORG_HELPSCOUT_APP_ID` and `WPORG_HELPSCOUT_APP_SECRET` for `WPOrgHelpScoutImport`. `WPOrgFreeScoutImport` takes each source's address and API key on its page instead, the key encrypted in its table. Without them, modules stay quiet instead of failing.
- **New module:** add its directory under `Modules/`. Once it's deployed, an admin switches it on under Manage » Modules.
- **After changing module files:** run `php artisan freescout:clear-cache` (`npm --prefix environments run freescout:artisan -- freescout:clear-cache`).
- **Public files:** FreeScout serves a module's `Public/` from `public/modules/<alias>`, a symlink that `php artisan freescout:module-install <alias>` creates, as activating the module does. A copy instead of the symlink goes out of date: files added later are missing, and core leaves out every script on the page when one is (WPOrgSite now leaves out only the missing one).
- **Routes:** register them in the provider with `loadRoutesFrom()`, and pass URLs to JavaScript through `data-` attributes rather than FreeScout's generated laroute files.
- **Search:** production searches through a paid module, Faster Search, which keeps its own Meilisearch index and updates it from FreeScout's events. A write to an existing conversation that skips those events, like `toBase()->update()` or `\DB::table()`, can leave search out of date until the conversation changes again.
- **Original email:** the mail server deletes email that FreeScout has read after 30 days, so `Thread::fetchBody()` only works until then, and core's Show Original falls back to the stored, truncated copy. Read what a module needs from the stored `headers`, or save it when the email is fetched.

---

## Coding Standards

This folder has its own standard, [`phpcs.xml.dist`](phpcs.xml.dist); the root ruleset excludes it. Run it from the repository root with `vendor/bin/phpcs --standard=freescout.wordpress.net/phpcs.xml.dist`. It's the WordPress Coding Standards, plus:

- `declare( strict_types = 1 );` is enforced. Type every parameter and return value.
- PHP compatibility is checked against PHP 8.3.
- No sniffs that need WordPress: file names (PSR-4 instead), WordPress API alternatives, escaping, sanitizing, and nonces. Escape output with Blade's `{{ }}` or `e()`.

JavaScript in `Modules/*/Public/js/` follows the WordPress JavaScript Coding Standards through `wp-scripts lint-js`: run `npm install` and `npm run lint:js` in this folder. FreeScout loads these files as plain scripts, with its own `jQuery`, so they're wrapped in `( function ( $ ) { … } )( jQuery );` rather than using modules.
