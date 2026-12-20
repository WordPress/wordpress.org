# freescout.wordpress.net

[FreeScout](https://freescout.net/) modules for the WordPress.org email helpdesk, which replaces HelpScout.

| Module | What it does |
|---|---|
| [WPOrgAkismet](Modules/WPOrgAkismet) | Checks new conversations from senders with Akismet, and teaches it from what agents mark as spam. |
| [WPOrgApi](Modules/WPOrgApi) | Answers WordPress.org's signed requests for what only FreeScout has, like a mailbox's saved replies, which the plugin directory's scripts write their emails from. |
| [WPOrgFreeScoutImport](Modules/WPOrgFreeScoutImport) | Imports other FreeScouts' mailboxes, like WordCamp US's, so their history moves here. Administrators run it under Manage » FreeScout Import. |
| [WPOrgPluginReview](Modules/WPOrgPluginReview) | Shows the plugins team a conversation's latest plugin review in its sidebar: its details, flags, issues, and the plugin as it is now on WordPress.org. |
| [WPOrgSidebar](Modules/WPOrgSidebar) | Shows the sender's WordPress.org profile, forum notes, plugins and themes, and privacy requests next to each conversation. |
| [WPOrgSite](Modules/WPOrgSite) | Adapts FreeScout to how WordPress.org runs it: WordPress.org branding, a Modules page that only lists installed modules, and conversation UX for agents, like keyboard shortcuts, `/` for saved replies, a collapsible sidebar, and pinned notes and headers. |
| [WPOrgSSO](Modules/WPOrgSSO) | Agents log in with their WordPress.org account, through login.wordpress.org; there's no other way in. Every user is connected to a WordPress.org account, and new users are created from one. Name, email, and avatar are updated from it at every login. |
| [WPOrgWebhooks](Modules/WPOrgWebhooks) | Sends conversation events to WordPress.org, which records them as contributor stats. |

WPOrgSidebar, WPOrgWebhooks, and WPOrgSSO talk to [`api.wordpress.org/dotorg/freescout/`](../api.wordpress.org/public_html/dotorg/freescout), which does the WordPress.org lookups. WPOrgApi is the other way around: WordPress.org talks to it.

## Development

Run FreeScout locally with these modules, test mail, and a mock of the api.wordpress.org endpoints:

```bash
cd ../environments
npm install
npm run freescout:start   # http://127.0.0.1:8890, log in as "admin" at the mock WordPress.org login
npm run freescout:test
```

See the [environments guide](../environments/README.md#freescout-helpdesk) for details, and [AGENTS.md](AGENTS.md) for the rules modules must follow. The most important one: FreeScout core is updated independently of this repository, so modules must survive core changes and fail softly.

Contributions follow the usual Meta workflow: open a pull request on the GitHub mirror, referencing a Meta Trac ticket.

## Deployment

FreeScout core is installed and updated by the systems team. This folder only adds modules:

1. Check out `freescout.wordpress.net/Modules/` as FreeScout’s `Modules/` folder. Paid modules come from the private `WordPress/freescout-paid-modules` repository and sit next to ours as unversioned folders. Production syncs both every 5 minutes.
2. Each sync and each FreeScout core update runs `php artisan freescout:after-app-update`, which clears FreeScout’s caches, runs migrations, and restarts the queue worker.
3. An admin switches new modules on under Manage » Modules. To remove a module, switch it off there first, and remove its code in a later deploy.

Configuration, in FreeScout's `.env`. Required:

| Variable | Value |
|---|---|
| `WPORG_API_SECRET` | Shared secret; must match `FREESCOUT_SECRET` on api.wordpress.org, and on WordPress.org, which signs its requests to `WPOrgApi` with it. |
| `WPORG_SSO_IDP_CERT` | The identity provider's signing certificate, on one line, with or without the BEGIN/END lines; line breaks written as `\n` work too. Until it and `WPORG_API_SECRET` are set, logins stay as they are, so users can be connected first. Once they are, new logins go through WordPress.org, and sessions from before go on for a day; Manage » System » Tools » Logout Users ends them sooner. After that day, switching enforcement off and on again ends every session from while it was off, including a password login of whoever switches it back on: have break-glass or a connected account ready. |
| `WPORG_AKISMET_KEY` | FreeScout's own Akismet API key. Without it, `WPOrgAkismet` checks nothing, and spam comes in like any other email. |
| `APP_CUSTOM_NUMBER` | `true`. FreeScout's own setting (Manage » Settings » General » Conversation Number » Custom), which saves it here. Conversations imported from HelpScout keep HelpScout's numbers, which people quote; without it, FreeScout shows and searches its internal IDs instead. Before the first live email, also set the **Next Conversation #** there well above HelpScout's numbers, like 2,000,000. |

Optional:

| Variable | Default | Value |
|---|---|---|
| `WPORG_API_URL` | `https://api.wordpress.org/dotorg/freescout/` | Where the helpdesk endpoints are. |
| `WPORG_SSO_IDP_ENTITY_ID` | `https://wordpress.org` | The identity provider's entity ID, from its settings page on login.wordpress.org. |
| `WPORG_SSO_IDP_URL` | `https://login.wordpress.org/wp-login.php?action=idp` | The identity provider's login URL, from the same page. |
| `WPORG_SSO_PASSWORD_LOGIN` | `false` | Break-glass: `true` lets administrators log in with a FreeScout password at `/login?password=1`. `php artisan wporgsso:password <email>` gives them one; password reset emails stay closed. Every such login is logged. |

### AI Integration

FreeScout’s free [AI Integration](https://freescout.net/module/ai-integration/) module drafts, rewrites, and summarizes replies. It isn’t one of ours, so it’s installed next to the paid modules. It keeps its settings in `.env`:

| Variable | Value |
|---|---|
| `AIINTEGRATION_PROVIDER` | The provider’s code, like `openai` or `anthropic`. |
| `AIINTEGRATION_API_KEY` | The provider’s API key, encrypted with FreeScout’s app key: run `echo \Helper::encrypt( trim( fgets( STDIN ) ) );` in `php artisan tinker`, then paste the key on the next line, so it stays out of Tinker’s history. A plain key reads as empty, and requests fail with “API Key is required”. |
| `AIINTEGRATION_MODEL` | The model’s name. |
| `AIINTEGRATION_BASE_PROMPT` | Optional. Instructions added to every request, base64-encoded. |
| `AIINTEGRATION_AUTO_DRAFT` | `true` by default: opening Draft Reply sends the conversation to the provider at once. |

It has more settings, all off by default, to send images or internal notes, or to detect priority. Once the variables are set, an admin switches the module on under Manage » Modules, then clicks Save under Manage » Settings » AI Integration, and again after any change. It applies to every mailbox, and sends conversations to the provider, so the choice of provider needs a privacy review first.

FreeScout's queue worker must be running (FreeScout's standard cron entry starts it), since `WPOrgWebhooks` sends events, `WPOrgSSO` updates avatars, `WPOrgAkismet` reports to Akismet, and `WPOrgFreeScoutImport` imports from the queue.

The mail server deletes email that FreeScout has read after 30 days. After that, Show Original falls back to FreeScout's own, truncated copy (headers are kept), and skipped emails, listed under Manage » Logs » Fetch Errors, are gone. A module that needs more from the original email must save it when the email is fetched.

Behind a proxy, set core's `APP_TRUSTED_PROXIES`, so `WPOrgSSO` rate-limits its login endpoints per visitor rather than for everyone at once. Leave `SESSION_SAME_SITE` unset or `lax`: with `strict`, the browser drops the session cookie on the way back from login.wordpress.org, and every login fails. `WPOrgSSO` also hands logins over and forgets connections through FreeScout's cache, so every web server and `artisan` need the same cache store, and `artisan` runs as the web server user.

## Mailboxes on Google Workspace

`wordcamp.org` and `wordpressfoundation.org` email is on Google Workspace. Each of their mailboxes here is a Workspace user that FreeScout reads over IMAP and sends from over SMTP, both through Google OAuth. They all use one OAuth client, from the FreeScout project (`freescout-511120`) in Google Cloud, owned by `info@wordpressfoundation.org` (APIs & Services » Credentials); its ID and secret are also in Automattic’s Secret Store, as `#15422`. Its consent screen is Internal, so only that Workspace’s users can connect. To add one:

1. In the [Google Admin console](https://admin.google.com/ac/users), add a user for the address, with a password you’ll need once, in step 3. If the user already exists, reset its password instead, and right before step 3 turn off its login challenge for 10 minutes (the user’s Security » Login challenge), so Google lets you sign in as it without a code from its owner. If the address is already an entry in Gmail’s recipient address map (Apps » Google Workspace » Gmail » Routing), that entry decides where its email goes: point it at the new user or delete it.
2. Under the FreeScout mailbox’s Connection Settings, fill in both pages as below, and save each. On Fetching Emails, also enter the OAuth client’s ID as the username and its secret as the password; leave them empty on Sending Emails, where step 3 fills them in.

   |            | Fetching Emails  | Sending Emails   |
   | ---------- | ---------------- | ---------------- |
   | Method     | IMAP             | SMTP             |
   | Server     | `imap.gmail.com` | `smtp.gmail.com` |
   | Port       | `993`            | `465`            |
   | Encryption | SSL              | SSL              |
   | Folder     | `INBOX`          | (none)           |

3. On Fetching Emails, click Connect next to Google Workspace, and sign in to Google as the new user, not as yourself: FreeScout logs in as the mailbox’s address, so access allowed by any other account fails.

Changing the user’s password later ends the connection, as Google revokes Gmail access with it: click Disconnect, then Connect again, as in step 3.
