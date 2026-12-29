# WP.org Site

Adapts FreeScout to how WordPress.org runs it. Small changes to FreeScout's own screens go here, rather than into a module each.

## What it changes

- **Modules page:** only installed modules are listed, without FreeScout's Modules Directory and Marketplace. They can't be updated or deleted there; that happens on the server. Switching them on and off still works.
- **Modules page layout:** the module cards are laid out in columns, as many as the window fits.
- **Settings kept in `.env`:** FreeScout saves some of Manage » Settings to `.env`, like the time zone, the language, conversation numbers, and the fetching interval, and so do modules for some of theirs. The server's `.env` is read-only, so saving one failed, and with it the rest of its section. They show read-only, with their value and a note to ask the systems team, and saving a section leaves them out, so the rest of it saves. It's in `Services/EnvSettings.php` and `Public/js/settings.js`.
- **AI Integration:** that module turns itself on only when its settings are saved, from what the form sends, which would be none of its `.env` settings. On Save they’re handed to it as the server has them, so it can turn on and test its connection. Save once after the systems team adds or changes them.
- **Manage » Mailboxes:** only for agents who can manage a mailbox, through its access settings. Core shows it to every agent, but lists only the mailboxes they can manage, so for most it was empty. Without it, and without another item, like Users, Manage is left out too. It's a `Gate::before()` check of core's `viewMailboxMenu` policy, only once the layout renders: the Mailbox Settings menus in a mailbox's sidebar and on the dashboard check it too, and stay.
- **Users page:** the users can be filtered by role, admins or users, and by status, active or inactive: users who haven’t accepted their invite or logged in yet, which core grays out, and disabled users. The heading counts the users shown, after the search too. The filters are kept in the URL, like `?role=admin&status=active`, so going back from a profile, or a shared link, shows the same users. Agents who aren't admins don't see admins, so they only get the status filter. It's in `Public/js/users.js`.
- **Teams page:** the Teams module's page can be searched by team name, like core's Users page. It's in `Public/js/teams.js`.
- **Missing scripts and stylesheets:** a module's file in core's script or style bundle that isn't on the server is left out, and logged. Otherwise core's Minify throws, and core leaves the whole bundle out of the page, jQuery and all, so nothing that needs JavaScript works. It's in `Services/Assets.php`.
- **Recipients:** a reply, forward, or new conversation to more than 100 people, in To, Cc, Bcc, and the mailbox's Auto Bcc together, from a mailbox that sends through Gmail (`smtp.gmail.com`), isn't sent, and the form says why, naming the Auto Bcc when it's what puts the email over. Gmail refuses more than 100 people in To and Cc over SMTP, and counts every recipient, Bcc included, towards the mailbox's daily limits ([Google's limits](https://support.google.com/a/answer/166852)). Notes aren't emailed, so they aren't limited. It's in `Http/Middleware/LimitRecipients.php`.
- **Replies Gmail stopped partway through aren't sent again:** FreeScout's mailer sends To and Cc one email, then each Bcc address one of its own, Auto Bcc included. When Gmail's daily sending limit is reached partway through, FreeScout would retry the whole reply every hour for a week, so the people it already reached would get it again each time, and the mailbox couldn't send anything else meanwhile. Once Gmail accepted any of a reply's emails, such a reply fails instead and shows as not sent, with a note listing everyone who didn't get it, ready to paste into Bcc. One that Gmail refused from the start, like any reply while the mailbox is over its limit, is still retried. It's in `Services/PartialSends.php`, which listens to Swift's SMTP conversation for whom Gmail accepted the reply for, and then adds Gmail's error to core's `app.no_retry_mail_errors` for that reply.
- **Disk space:** Manage » System » Status shows how much of the disk that holds attachments is free and used, after Info, so admins can tell whether something big, like an import's attachments, fits. It's in `Services/DiskSpace.php`.
- **HelpScout's links:** [a HelpScout link with FreeScout's address opens the conversation it was imported as](#helpscouts-links).
- **Replies to HelpScout's emails:** [land in the conversation they were imported as](#replies-to-helpscouts-emails), rather than starting one.
- **Branding:** the WordPress mark in the top left, white on a dark or blue header and dark on a light one, and, on a blue tile, as the favicon. The login page keeps FreeScout’s logo, so it doesn’t pass for a WordPress.org login, redrawn as an SVG so it’s sharp on high-resolution screens.
- **Saved replies:** [chosen from the keyboard](#saved-replies-from-the-keyboard), with `/` in the editor.
- **Editor:** an **Inline code** button, after Underline in the toolbar of the reply and note editors, and of those that take their toolbar from them, like editing a thread and the Saved Replies module’s, marks the selected text as code, in a `<code>` element; a selection across lines gets one per line. On text that’s all code already, it takes the mark off, and with nothing selected, off the code the caret is in. Pasting a URL over selected text links the text, in every editor, rather than replacing it with the URL; not when the text is a URL itself or has a link in it, nor in chats. Cmd/Ctrl+Shift+V pastes the URL as it is. Both can be undone, and save the draft as typing does. Text copied from FreeScout’s pages, but from the editors, leaves its backgrounds behind, like a note’s yellow or a message’s blue, which Chrome and Safari would copy with it, and keeps the rest of its formatting: the backgrounds are transparent while the browser copies, through the `wporgsite-copying` class in `Public/css/site.css`, which comes off before the page is painted again. Pasting stays the browser’s own, which cleans what it pastes; text copied from elsewhere keeps its backgrounds. **Cmd+Enter** sends without adding a horizontal rule and a new line first, as Summernote’s own shortcut did before core’s handler sent the reply; only that key is taken off Summernote’s keymap, which every editor shares (core’s attempt replaced the whole keymap, FreeScout issues #4909 and #5572). It’s in `Public/js/editor.js`.
- **Discarding a reply or note:** an empty one, without text, images, or attachments, is discarded at once, without asking. Otherwise, core's "Discard this draft?" dialog opens next to the discard button, rather than at the top of the window, a long way from it; so it does for the drafts' Discard links. For an empty one, the dialog is answered without showing, so core discards it as it would. **Escape** discards it too, as its button does, from the editor or with nothing in particular focused, not from the form's other fields, like the recipients': in the dialog, Yes has the focus, so Enter confirms, and Escape again cancels, back to where the caret was. Escape that closes something first, like the Saved Replies menu, only closes that. It's in `Public/js/discard.js`.
- **Sidebar:** [collapses to its icons](#collapsing-the-sidebar), on desktops.
- **Conversation sidebar panels:** a panel the agent closes, like Previous Conversations or Plugin Review, stays closed in other conversations and after a reload, until they open it again. The browser remembers which, in `localStorage` (`wporgsite.panels`), and the script in the page's head hides them before the page shows; it's in `Public/js/panels.js`. Only wider than 1100px, where the sidebar is next to the conversation: narrower, core shows the panels the other way around.
- **Automated notes:** any agent who can see a conversation can delete the notes of the WordPress.org users that run automated actions (user IDs 1, 81 and 153 on production, `PinnedNote::AUTOMATED_USERS`), from the note's menu, as they can their own; core lets agents delete only their own notes, admins included. Not other agents' notes, nor those users' replies, nor a note that starts the conversation, which core's menu doesn't offer to delete either. It's a `Gate::before()` check of core's `delete` policy for threads, which the menu and its `delete_thread` action both ask, in `Services/AutomatedNotes.php`; anything else is core's to decide.
- **Pinned note:** agents who choose so in their profile see [a conversation's latest note at its top](#pinned-note).
- **Pinned header:** [a conversation's header can stay in view](#pinned-header) while the agent reads the emails below it.
- **Alternate conversation design:** agents who choose so in their profile get [conversations laid out otherwise](#alternate-conversation-design), oldest email first, with Reply and Note at the bottom.
- **Conversations:** [keyboard shortcuts](#keyboard-shortcuts); the status and assignee selectors pinned to the top of the window while their menu is open, further down long conversations where the toolbar has scrolled out of view, so they can be chosen there, like after pressing `s` or `a`; the subject at 18px and the threads’ authors at 16px, rather than core’s 23px and 18px, so more of the conversation fits; and clicking the number next to the subject copies it, without the `#`. Its tooltip says when it’s copied; where the browser doesn’t let the page write to the clipboard, it copies through a selected field instead. New threads that arrive while the conversation is open show at once, faded in, rather than behind core’s **View new message** link, which core only clicks itself in chats. It’s all in `Public/js/conversation.js`.

## HelpScout's links

HelpScout's links, `https://secure.helpscout.net/conversation/{ID}/{number}/`, are all over Slack, Trac, and docs. Imported conversations keep HelpScout's number, but not its ID. With FreeScout's address in front, with or without the number, such a link redirects to the conversation it was imported as.

- **The IDs** are in the `wporgsite_helpscout_conversations` table, so they outlive the importer. Its migration copied the importer's table, which stays in the database. It's in `Services/HelpScoutLinks.php`.
- **`/conversation/{ID}/{number}`** is this module's route, in `Http/Controllers/HelpScoutLinksController.php`; the number is ignored.
- **`/conversation/{ID}`** is core's route. Where core answers with a 404, `Http/Middleware/RedirectHelpScoutLinks.php` redirects instead, so FreeScout's own conversations are untouched.
- **Agents** are redirected once logged in, and only to a conversation they may see; otherwise, it's a 404.

## Replies to HelpScout's emails

HelpScout doesn't give out the Message-IDs of the emails its agents sent, so the importer couldn't keep them, and core would start a new conversation for every reply to one. Those Message-IDs name HelpScout's conversation, though, `reply-<mailbox>-<conversation>-<thread>-<time>-<random>@helpscout.net`, and replies quote them.

- **The conversation** is the one the IDs above say it was imported as, even for emails HelpScout sent after the last import, and even once the importer is gone. The reply goes after its latest email, without the emails it quotes, as core does with replies it matches itself.
- **Only participants:** Message-IDs aren't secret, so like core, the reply has to come from the conversation's sender, or from someone on one of its emails, and to its mailbox. Anyone else starts a conversation.
- **Merged conversations** have no emails left, so a reply to one starts a conversation.
- It's `Services/HelpScoutReplies.php`, on core's `fetch_emails.data_to_save` filter, which only applies it to senders' emails core didn't match itself.

## Keyboard shortcuts

In a conversation, while the agent isn't typing in a field or the editor, and no modal is open:

| Key | Does |
| --- | --- |
| `r` | Opens the reply form, and scrolls to it when it's out of view. |
| `n` | Opens the note form, the same way. |
| `t` | Opens the Tags module's tag field. |
| `w` | Opens the Workflows module's Run Workflow, in mailboxes with manual workflows. |
| `m` | Opens Merge. |
| `s` | Opens the status menu, or closes it. |
| `a`, `p`, `c` | With the status menu open: makes the conversation active, pending, or closed. |
| `a` | With the status menu closed: opens the assignee menu, or closes it. The arrow keys and Enter choose in it. |
| `!` | Marks the conversation as spam, with the status menu open or not. |
| `k` | The previous conversation in the folder (core's "Newer"). |
| `j` | The next conversation in the folder (core's "Older"). |

The buttons' tooltips show their key, like "Reply (r)"; menu items, which have no tooltip, like the statuses, Workflow, and Merge, show it next to their name. Shortcuts with Ctrl, Alt, or Cmd, and capitals typed with Shift, are left alone; Caps Lock doesn't matter.

The shortcuts click FreeScout's own buttons and links, and the modules', so they do what a click does: core's checks and hooks run, a shortcut whose button the agent doesn't have, or whose module is off, does nothing, and changing the status goes on to the next conversation if the agent's settings say so. Like a click, `r` or `n` with a form already open don't switch it to the other kind, which would leave its draft behind; they bring the open one back into view instead. Choosing the status the conversation already has only closes the menu.

## Saved replies from the keyboard

With the Saved Replies module, which adds the Saved Replies menu to the reply and note editors' toolbar, a reply can be picked without the mouse. It's all in `Public/js/saved-replies.js`.

- **`/`** at the start of a line, the text's or a new one's after Enter or Shift+Enter, opens the menu instead of typing a `/`. Anywhere else, like in "and/or", "asd/", or after a space, it's a `/`. The editor says "Type `/` for saved replies" while it's empty.
- **The search**, which the module adds once a mailbox has more than 20 saved replies, gets the focus whenever the menu opens, `/` or a click, and starts empty, rather than with the last search. Without it, `/` puts the focus on the first reply.
- **↓ and ↑** go from the search to the replies and back up to it. Typing on a reply types into the search, at its end, and Backspace deletes the search's last character, so the agent can go on refining it.
- **Enter** inserts the reply that has the focus, where the `/` was. In the search, it inserts the first reply found; with nothing searched, it does nothing. Without this, Enter in the search would send the reply form, which the search is in: core's form has a hidden submit button.
- **Escape** closes the menu, back to where the caret was. After a `/`, the next `/` is a `/`, so a line can start with one, like a path.

The keys in the menu don't reach the conversation's shortcuts, so typing `j` there doesn't go to another conversation.

## Collapsing the sidebar

On desktops, 992px wide and up, where the sidebar is next to the page, a round button on the line between them collapses it; it shows while the pointer is on the sidebar, or the keyboard on the button. Expanded, as it always was, is the default.

- **Collapsed**, the sidebar takes only the width of its icons, animating there. The folders and menu items show only their icons; the title, like the mailbox's name, shows its initial on a color of its own; and the mailbox's email address is hidden. The mailbox's settings and new conversation buttons go one above the other, and buttons without an icon, like New User, are hidden.
- **While the pointer or the keyboard is in it**, or one of its menus is open, it opens to its full width over the page, after a moment so passing over it doesn't, without moving the page. It closes again as they leave.
- **Expand sidebar**, the same button, gives it its space back.

The browser remembers it, in `localStorage` (`wporgsite.sidebar`), so it's per browser, not per agent. A script in the page's head applies it before the page shows, so a collapsed sidebar doesn't show expanded first; it's in `Public/js/sidebar.js` and `Public/css/site.css` otherwise. Below 992px, core's own menu takes its place, and nothing changes.

## Pinned note

Notes keep the context of a conversation, but core shows the newest threads first, so newer emails push them down, out of sight. An agent who checks **Pinned note: Keep the latest note at the top of conversations** in their profile, off by default, sees a copy of a conversation’s latest note above its threads, once an email came after it. Only status changes or drafts after it leave it near enough to the top, and nothing is pinned. Notes by the WordPress.org users that run automated actions (user IDs 1, 81 and 153 on production, `PinnedNote::AUTOMATED_USERS`) are never pinned: the latest note by anyone else is. Locally, the admin you log in as is user 1 too, so try it with another agent’s notes.

- **The copy** shows the note as its thread does, with its author, when, links to its attachments, and **Go to the note**, which goes to it.
- **The note itself** stays where it is, dimmed, labeled **Pinned to the top**, which goes back up to the copy. It's at full strength while the pointer or the keyboard is on it, or the copy's link went to it.

The choice is kept with core's options, as `wporgsite_pin_note_{user ID}`, and forgotten when the user is deleted. It's in `Services/PinnedNote.php`, through core's `conversation.before_threads` and `thread.info.prepend` hooks, with the views in `Resources/views/`. Print views are left as they are.

## Pinned header

A pushpin button at the end of a conversation's toolbar pins its header, the toolbar, the subject, and the reply and note forms, to the top of the window, so it stays in view while the agent scrolls through the emails below it. The same button unpins it. Unpinned, the default, the header scrolls away as in core. The browser remembers it, in `localStorage` (`wporgsite.header`), so it's per browser, not per agent, and the script in the page's head applies it before the page shows, as for the sidebar.

- **The editor**, pinned, keeps the header within 55% of the window, so a good part of the emails still shows below it: rather than growing with the reply, it scrolls within what's left of that.
- **Use the whole window for the editor**, a button next to Save Draft while the header is pinned, gives the editor all the window, for long replies; again, it gives it less.
- **The status and assignee selectors** are in the header, so they stay in view with it rather than pinning themselves.
- **Opening a form** doesn't scroll the page, as core does to bring it into view: pinned, it's in view already, and it would only move the emails.

Core's `#app` has `overflow: hidden`, which the header would stick to, and which never scrolls; pinned, it's `overflow: clip`, which clips the same. It's in `Public/js/header.js` and `Public/css/site.css`.

## Alternate conversation design

An agent who checks **Conversation layout: Oldest email first, with Reply at the bottom** in their profile, off by default, gets conversations laid out otherwise:

- **A pre-header**, always in view at the top: the subject on one line, the tags, and the actions, Reply and Note aside, whose menus, like Tag's and More Actions', open to the left, as they're at its end.
- **The subject block** below it, as in core, scrolling away with the threads; its tags are in the pre-header.
- **At the top of the sidebar**, which stays in view and scrolls on its own: the number, which copies itself when clicked, the previous and next conversations, and the assignee and status selectors, which `a` and `s` open there.
- **The threads oldest first**, opening at the newest, the end of the conversation; unless the address points at a thread. Their text starts under the author’s photo, 16px below the thread’s header, rather than indented past the photo, with 8px either side.
- **Reply and Note buttons** at the bottom, floating over the threads as they scroll, without a background of their own, which `r` and `n` click too. The form they open takes their place there, as one floating box the conversation's width, with the editor at its top, and, for replies, the recipients, and Cc/Bcc as a button at the start of the editor's toolbar, whose fields open in the box, above the editor; notes have neither. The space under the editor for its errors, like an empty reply's, is only there while there are any. The box grows with the text up to 55% of the conversation's height under the pre-header, after which it scrolls; the button next to Save Draft gives it all of it. Closing the form brings the buttons back. At the end of the conversation, the space they take is under the threads, and the conversation keeps the newest threads above the form as it grows. The form's menus open up, into the threads.
- **Scrolling:** the page doesn’t scroll itself; the conversation does, with its scrollbar by its side, and each sidebar on its own, the left one without a scrollbar. The navigation slides away while the conversation is scrolled from its top, and its WordPress mark stays where it was, at the top of the left sidebar. Scrolled to the end, the conversation stays there as new threads arrive, or their images load.
- **The pinned note**, for agents who pin it too, is at the bottom, by the newest threads, as the threads go the other way; the note itself is labeled **Pinned to the bottom**.

The page's footer is hidden. Below 1100px, where core stacks the customer sidebar, it goes above the conversation, taking up to 35% of the height. The header can't be pinned, as the pre-header is.

The body gets the `wporgsite-alt-conversation` class, through core's `body.class` hook. `Public/js/alt-conversation.js` then moves core's own elements, so their handlers go with them and core's code still finds them, as it runs at the end of the page, before core and the other scripts set it up, and gives the page the `wporgsite-alt-layout` class that `Public/css/site.css` lays it out by. If anything it moves isn't there, it leaves the page as core lays it out. The choice is kept as `wporgsite_alt_conversation_{user ID}`, in `Services/AltConversation.php`.

## Merging conversations through the API

The API & Webhooks module's API has no merge, which the plugins team's tools need. Some senders' replies arrive as a conversation of their own, and core opens a new conversation when a reply comes from an address other than the conversation's sender's. The tools find which conversation the reply belongs to and merge it there.

**`POST /api/conversations/{conversationId}/merge`**, with `{"mergeConversationId": 123}`, merges conversation 123 into `conversationId`. It uses core's own merge, `Conversation::mergeConversations()`, as the web interface does:
- every thread moves;
- both conversations get a "merged" line item;
- 123 goes to Deleted;
- the status of `conversationId` is core's: FreeScout after 1.8.255 makes it active when 123 was active, so the reply doesn't stay hidden in Closed, and keeps it otherwise.

It answers `{"conversationId": …, "mergedConversationId": 123}`.

- **Who merges:** a personal API key acts as its owner, and may only send `byUser` with its owner's ID. The global key needs `byUser`.
- **What's refused:** the same as the web interface refuses, plus conversations of different mailboxes, since a merge changes who can read the threads. Both conversations must exist (404), be visible to that user and be in a mailbox the key may access (403), and be published, so neither drafts nor deleted ones, and differ (422). Errors come in the API's own shape, `{"message": …}`.
- **Concurrent changes:** both conversations are locked and read again before the checks, in one transaction with the merge. A change made before, like a move to another mailbox or another request merging the same conversation, is refused by the checks. One made meanwhile waits for the merge to commit. When the locks can't be had in time (a lock wait timeout or a deadlock), nothing is merged and it answers 409, which can be retried. A failure halfway rolls the whole merge back.
- **Availability:** the route is only there while the API & Webhooks module is on, behind its API keys. If finding that module fails, the failure is logged and the module's other routes stay. WPOrgHotfixes' guard for that module's requests lets personal keys that aren't an administrator's call it (`mergeConversations`), and checks `byUser` the way it does for the module's own endpoints.
- **Code:** `Http/Controllers/ApiMergeController.php` and `Services/MergeConversations.php`.

## Assigning conversations through the API

The API & Webhooks module's `assignTo` refuses the Teams module's teams ("User not found"), which the plugins team's tools assign conversations to. The Teams module stores a team as a user with the deleted status. Core's assignee list, `Mailbox::usersAssignable()`, leaves deleted users out, and the Teams module adds the mailbox's teams back to it, so the web interface lists them.

**`POST /api/conversations/{conversationId}/assign`**, with `{"assignTo": 99}`, assigns `conversationId` to user or team 99. It does what the web interface does, `Conversation::changeUser()`: an "assigned" line item, and the events that run workflows. It answers `{"conversationId": …, "assignTo": 99}`.

- **Who can be assigned:** whoever the web interface lists as an assignee of the conversation's mailbox: its agents and administrators who don't hide it and aren't deleted, and, with the Teams module, the teams that have the mailbox. Anyone else is refused (422, at `assignTo`). It knows nothing about teams itself, so it doesn't need the Teams module.
- **Who assigns:** like the merge endpoint, a personal API key acts as its owner, and may only send `byUser` with its owner's ID. The global key needs `byUser`. That user must be able to update the conversation, as in the web interface (403), and the key must be allowed its mailbox (403). A missing conversation is 404.
- **Sending it again:** assigning a conversation to whoever it's already assigned to changes nothing and answers the same, so a request can be retried.
- **Concurrent changes:** as when merging, the conversation is locked and read again before the checks, in one transaction with the assignment, so the new assignee and its line item are saved together or not at all. Two requests assigning it at once make one change, not two. When the lock can't be had in time, nothing changes and it answers 409, which can be retried.
- **Availability:** the route sits next to the merge endpoint's, under the same conditions. WPOrgHotfixes' guard for the API & Webhooks module's requests lets personal keys that aren't an administrator's call it (`assignConversation`), and checks `byUser` the way it does for merging.
- **Code:** `Http/Controllers/ApiAssignController.php` and `Services/AssignConversation.php`. Both endpoints' controllers share `Http/Controllers/ApiRequests.php`, and their services `Services/LockedTransaction.php`.

## Setup

Nothing to configure.
