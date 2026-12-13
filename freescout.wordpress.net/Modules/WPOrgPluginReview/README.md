# WP.org Plugin Review

Shows the latest plugin review of a conversation in its sidebar, for the plugins team, read from the review emails in FreeScout's database. Adds [My Reviews and My Cases](#my-reviews-and-my-cases) folders of the reviews and cases each member is working on.

## Who sees it

Only conversations in the plugins team's mailbox (its address starts with `plugins`) have reviews; replies in other mailboxes aren't indexed, and a conversation moved out of it loses its panel.

With the Teams module, the panel is only for members of the plugins team's teams: those whose names start with "Plugin", like Plugin Reviews and Plugin Security. Without it, everyone who can see the mailbox gets it.

## What it shows

A conversation gets the **Plugin Review** panel once the team has sent it a review email: a reply with a `Review ID:` line, which the team's review tools end every review email with. The emails that follow up on a review, which write `Review:` instead (for changes that weren't made, and for a ZIP in the wrong format), count for whether an update is owed, but the panel keeps showing the review they follow up on.

- **Details** from the latest Review ID: the slug, linked to the plugin's edit page on WordPress.org, the submitter's profile, and how many reviews there were and when.
- **Flags**: the review's own (like `TRM` for naming, and `OWN` for ownership), and `UPD` while the author owes an update: a review asked for one, none approved the plugin, and since the latest review email, WordPress.org hasn't confirmed an upload, or the team wrote to the author again after the latest confirmation. The browser tab's title starts with 🔴 for `UPD`, 🟠 for `TRM`, and 🟤 for `OWN`, in that order.
- **Names**, for `TRM`: the name the plugin was submitted with, and the name and slug the review suggests, if it suggests any. Once the plugin's current name is known, the section is green when it's the suggested name (or slug, when the review suggests no name), red when it's still the original, and orange when it's another name that needs a look.
- **Owner**, for `OWN`: the domains of the plugin's Author URI and Plugin URI, marked "DNS verified" when they carry the `wordpressorg-{username}-verification` TXT record the ownership emails ask for. The username is the Review ID's, or the submitter's when it doesn't name one. The section is red when neither domain is verified and the submitter's email address isn't at either.
- **The plugin as it is now**, from WordPress.org by the Review ID's plugin ID, or by its slug for reviews that don't carry the ID: its status, who's assigned to it, a button that copies its ZIP's URL (with the review info the review tools read, while it's in review), and, once it's released, links to its page and its security scans. A naming review also shows its current name and slug; an ownership review shows the submitter, with their email address in green when it's at one of the plugin's domains.
- **Issues** the review lists, under their headings' 🔴 (or the older `##`); warnings, under 🟡, aren't listed. Clicking one scrolls to it in the email.

Quoted text is left out, so an author's reply that quotes a review isn't read as one. What WordPress.org and DNS say is loaded after the page, so neither holds it up.

The plugin directory's most common subjects show with a mark in place of everything before the plugin's name, replies and forwards included: in the conversation, its tab's title, the sender's previous conversations, and lists of conversations. The full subject shows on hover and in the subject's editor, and is what gets copied.

| Subject | Shows as |
| --- | --- |
| [WordPress Plugin Directory] Review in Progress: My Plugin | 🔌 My Plugin |
| [WordPress Plugin Directory] Closure Notice - Licensing/Trademark Violation: My Plugin | 🔌™️ My Plugin |
| [WordPress Plugin Directory] Closure Notice - Guideline Violation: My Plugin | 🔌📜 My Plugin |
| [WordPress Plugin Directory] Notice: My Plugin | 🔌ℹ️ My Plugin |
| [WordPress Plugin Directory] Security Notice: My Plugin | 🔌🛡️ My Plugin |
| [WordPress Plugin Directory] Rejection Explanation: My Plugin | 🔌🚫 My Plugin |

The tab's title leaves out the conversation's number, and shortens the plugin directory's other subjects too, like "Closed (Author Request): My Plugin". Marks are in `Services/Subject.php`.

While an agent writes a reply, a warning shows above it when the reply has a Review ID for a username other than the latest review's and the plugin's submitter's, until they say it's the right one: it would send one author's review to another.

## My Reviews and My Cases

The plugins team's mailbox gets two folders, right after Unassigned and before Mine, set apart from the folders after them, for the same agents as the panel: **My Reviews**, of the open and pending conversations assigned to the Plugin Reviews team, and **My Cases**, of the Plugin Admins team's: questions, guideline reports, replies to rejections, sockpuppets, adoptions, and the like. Each has three sections, in this order:

- **Reviews that need a reviewer**, or **Cases that need a volunteer**: ones with `PRTRN` in a note, and ones no member replied to yet: no member of the plugins team's teams, as they are now, so replies from other agents, workflows, and former members don't count. Without the Teams module, any agent's reply does. Only shown when it has any.
- **Reviews (or Cases) I'm mentioned in**: ones with a note that mentions the agent, with the Mentions module's `@` mentions. Mentions of a team the agent is in don't count. Only shown when it has any.
- **Reviews (or Cases) I'm participating in**: ones the agent sent a reply to. Notes and drafts don't count. Always shown.

Each conversation shows only in one section, the first it belongs to of participating, mentioned, and needing someone, whichever order the page shows them in; the longest waiting first, with its tags and how many threads it has, as FreeScout counts them: emails, not notes. Every one shows, without pages. The reviewer or volunteer at the top switches to another member of the plugins team's teams, to see theirs, and My Cases can be filtered by a tag its conversations have. Agents who may only see the conversations assigned to them see only those here too.

Conversations someone is participating in can be selected, and changed together with FreeScout's bulk actions: status, assignee, and deleting, and the Tags and Workflows modules' tags and manual workflows.

Without the Teams module, both folders are of the mailbox's open and pending conversations, whoever they're assigned to. With it, but without a team of that name, they're empty.

The folders aren't stored: they're added to the mailbox's folders as they're listed. Their counts are how many active conversations the agent is participating in: the ones whose sender wrote last, like core's folders count. Every member's count comes from one query per folder, kept in FreeScout's cache for up to ten minutes, and forgotten sooner when an agent's reply is published or removed, a sender replies, or a conversation in the mailbox changes status, assignee, or mailbox, or is deleted or merged. Imports write without those events, so they don't forget the counts: they catch up when they expire. Agents who may only see the conversations assigned to them have theirs counted on their own, and kept the same way. A page takes one query for which sections every conversation belongs to, and a few to load the ones that do and their tags; with a thousand open conversations, that's a few tens of milliseconds.

Their definitions, like the team and what the sections are called, are in `Services/Worklist.php`.

### Opening conversations

Next to the heading of the section the agent is participating in, two buttons open its active conversations in new tabs, and next to the heading of the section that needs someone, **Open Oldest First** opens its own: up to 25 at a time, or as many as the agent chooses under **Conversations to open** in their profile, up to 100. None opens a conversation whose sender has waited less than 12 hours, since its latest reply, as Waiting Since shows. Hovering or focusing a button marks the conversations it would open, numbered in order.

- **Open Oldest First**: the longest waiting first.
- **Open Progress Based**: the longest waiting first, after each has waited as long as the team's replies to it make it: the more replies, the worse the review went, and the longer the others go first. The team's emails count, its first one included when the team wrote it, and notes don't. 1 or 2 replies wait at least a day, 3 or 4 two days, 5 or 6 four, 7 or 8 five, 9 or 10 six, and more, eight. The `sockpuppet` and `sockpuppeting` tags add four days. A conversation that has waited that long is ahead of one that waited longer but has to wait more: they go by how long they've waited beyond it.

Each button ends in **+1** and **+2**, which open the next groups in the same order, as many each, so they can be reviewed in parallel: +1 the ones after the button's own, and +2 the ones after those. They're disabled when there are no more. Their download URLs are copied on their own (see below).

Clicking a button, or its +1 or +2, also copies the download URLs of the conversations it opened, as the header's buttons do (see below), once their tabs have all loaded them, whether the header has them as reviews or cases. It doesn't wait for the tabs the browser blocked, nor for the ones closed in the meantime, whose URLs it leaves out as the header does, nor for the ones that turn out to have no URL: their plugin is approved or rejected, they have no Plugin Review panel, or the panel couldn't get the plugin from WordPress.org. It waits for up to 160 seconds, a little longer than the panel takes to ask again when WordPress.org refuses it, and then copies the ones that loaded. Nothing on the page says it copied; when none has a URL, the clipboard stays as it was.

The click starts the copy before the tabs take the focus away, and the browser finishes it once the URLs are known: `downloads.js` writes a `text/plain` `ClipboardItem` whose content is a promise. Browsers without `ClipboardItem` don't copy, and the header's buttons still do. Opening another group before the first has loaded copies that one too, and the last to finish is what stays in the clipboard.

The waits are `OpenOrder::WAIT_DAYS` and `OpenOrder::TAG_WAIT_DAYS`, and how many groups there are `OpenOrder::GROUPS`, in `Services/OpenOrder.php`. Browsers open the first tab and block the rest unless the site may open pop-ups; the page says how many were blocked, so the agent can allow them once. Each conversation opens with `wporg_open_batch`, when the button was clicked, and `wporg_open_order`, its position, which keep their download URLs in that order; the ones +1 and +2 open also get `wporg_open_group`, 1 or 2.

## Copying download URLs

For reviewing plugins in bulk with a local tool, the Open buttons copy the download URLs of the conversations they open (see above), and the header has buttons that copy the download URLs of the plugins the agent has open, for the same agents as the panel, once they have open conversations whose panel knows the plugin's download URL, however they opened them. They copy them as `"<URL1>|<URL2>|…"`: in quotes, separated by pipes, each once, in the order the agent opened them. The ones the Open buttons opened go by their batch and position, whichever tab loaded first; the others by when they loaded. The trash bin after them forgets them all.

The plugin's status, as WordPress.org tells the panel, says where its URL goes:

- **Copy Review URLs**, with My Reviews' icon: plugins in review, `new` or `pending`. Their URL is the latest ZIP uploaded for review.
- **Copy Case URLs**, with My Cases' icon: every other status, like `publish`, `closed`, or `disabled`. Their URL is the latest release's ZIP. Both carry the review info the review tools read.
- Neither: `approved` plugins, which wait for their author to release them, and `rejected` ones, which have no ZIP.

Each shows once it has URLs, followed by a small button for each group that has any, which says how many it copies: the first for the conversations the Open buttons opened, and for all the others; **(+1)** and **(+2)** for the ones the Open buttons' +1 and +2 opened, so each group goes to the local tool on its own. A reload keeps the page's group, even once the URL lost its parameters.

In the sidebar's **Plugins & Themes** panel, each plugin's download link has a button after it: **+** adds its URL to them, after the others of the page's group, and **−**, once it's there, removes it, however it got there. The sidebar doesn't say the plugin's status, so a release's ZIP (from `downloads.wordpress.org`) goes to Cases, and an upload to Reviews. URLs added this way stay until they're removed, as no page holds them. WPOrgSidebar triggers `wporgsidebar:panel` on a panel once it's loaded, which is when the buttons are added.

The URLs are only in the agent's browser: each conversation's page keeps its own, in `localStorage`, as soon as WordPress.org tells the panel the plugin, and removes it as it closes. It also holds a [Web Lock](https://developer.mozilla.org/docs/Web/API/Web_Locks_API) of the same name while it's open, which the browser lets go of however the page ends, even when it crashes or closes without saying so; the URLs of pages that don't hold theirs anymore are left out, and removed. A reload keeps the page's place.

So that many tabs opening at once don't lose their URLs to the 120 plugins an agent may ask WordPress.org for in a minute, the panel asks again for those it was refused, up to three times, after 20 seconds or more, and longer each time.

## WordPress.org

The plugin comes from `api.wordpress.org/dotorg/freescout/plugin-review.php`, which only answers for the plugins team's mailbox (its address starts with `plugins`). Requests are signed with `WPORG_API_URL` and `WPORG_API_SECRET`, like the sidebar's panels, through WPOrgSidebar's client. Without them, the panel shows what the review emails say.

## Issue names and replies

Issues are listed by the short names the team uses, in `Services/IssueNames.php`: the first entry whose part of the title an issue's title contains names it. Priority 2 shows an issue in bold, 1 as it is, and 0 dimmed; issues without a name show their title. Flags with a reply in `Services/FlagReplies.php` (`UPD`, `TRM`, and `OWN`) get a button that copies it, as HTML and as text, for pasting into a reply. When the team's emails change, change them there.

## The index

The module keeps the table `wporgpluginreview_reviews`: which replies are review emails or follow-ups, of what type, and about which plugin (the plugin ID between `P0TDX` and `HGN`, or 0 when the line names none), from their Review ID lines. Replies are indexed as they're published, changed (including when merging moves them to another conversation), and deleted, and a conversation's again when it moves to another mailbox, as that doesn't change its replies. Conversations deleted for good leave the index. The sidebar reads the latest review from the index; it reads a conversation in full, and indexes it again, when the latest rows' replies changed without their events, and reads the newer replies that may hold a Review ID but aren't indexed.

Switching the module on for the first time runs its migration, which queues indexing the review emails FreeScout already has. The HelpScout import writes replies, and moves conversations between mailboxes, without their events; it fires `wporghelpscoutimport.conversation_imported` for each conversation instead, which indexes it again. After the module was switched off for a while, index them again with `php artisan wporgpluginreview:index` (`--now` to do it in the command rather than on the queue).

### Looking up a plugin's conversations

With the API & Webhooks module, `GET /api/conversations` takes a `reviewPluginId` parameter: only the conversations with a review email about that plugin are listed, whatever their status, age, or who wrote to them, combined with the module's other parameters (`status`, `tag`…). The plugins team's review tools find the conversation of the plugin they review this way: any conversation for a first review, so a colleague's isn't started again, and `status=active,pending` for the next ones. It's an indexed lookup, a few milliseconds however many emails the mailbox has. A value that isn't a plugin ID answers 400. Code in `Services/PluginConversations.php`.
