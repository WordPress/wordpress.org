# WP.org Teams

Grants mailbox access and user permissions through the Teams module's teams, so agents are users rather than administrators, and nobody's access is set one user at a time. Each member gets exactly what their teams have.

## How it works

- **A team's page** (Manage » Teams) gets a Permissions group under its mailboxes, with core's user permissions, those of modules like Workflows included. A team's mailboxes and permissions are what its members get.
- **Members' access is written to them.** Core reads mailbox access from `mailbox_user` and permissions from the user's `permissions` column, without a hook, so each member's rows are updated whenever a team's members, mailboxes, or permissions change, the team is deleted, or the member's role changes. A mailbox a member keeps keeps its settings, like hiding it.
- **Failed updates are retried.** If a member's access can't be written, the module logs it and tries again on the queue, for about a day. After that, the update is listed under failed jobs on Manage » System, which can retry it, until core clears failed jobs at the end of the week. Saving any of the member's teams also writes it again.
- **Teams only.** Users get nothing beyond what their teams grant: someone who leaves their last team has no mailboxes. Permissions a team doesn't grant are left unset, so Manage » Settings' defaults for all users still apply. "Can see only assigned conversations" isn't a team permission and stays as it is. Administrators aren't changed: they have everything anyway.
- **A user's Teams page** replaces core's Permissions page, which redirects to it, except for robots, whose mailboxes are still set there. Administrators, and members of a team with "Users are allowed to manage users", change a user's teams there; those allowed to manage users can't change administrators'. It also lists what the teams give.
- **Create a New User** asks for teams instead of mailboxes.
- **A new mailbox** gives the users checked on its form no access: add it to a team instead.
- **A mailbox's Permissions page** shows who has access but can't change it: saving it keeps the mailbox's teams' members, and users in no team yet who had it. Its access settings, like who manages the mailbox, still work.

## The team form

The Teams module's form has no hook to add fields with. The module serves `teams::update` from its own `Resources/views/teams/`, which renders the Teams module's form and adds the Permissions group before the form group of its Save button (`Services/TeamForm.php`). Updates to the Teams module's form come through; if its Save button can't be found anymore, the form shows without the permissions, and the module logs it.

A hidden field tells the save that the permissions were on the form, so a form without them never clears a team's permissions.

## Notifications about team conversations

The Teams module makes every member an assignee of their team’s conversations, so core’s notifications about “my” conversations cover all of them: being assigned, and replies by customers and by other users. The plugin team keeps reviews and cases assigned to its teams while they’re open, so every member heard about every reply.

A row of its own on a user’s Notifications page, **A conversation is assigned to one of my teams**, decides that for team conversations, by medium: where it’s unchecked, they don’t notify like the user’s own. Conversations assigned to the user aren’t affected. Replying to a conversation assigned to someone else, a team included, makes core follow it for the user, so with the row off they still hear about the ones they replied to through **A conversation I’m following is updated**.

The row is stored as one more of core’s subscriptions, event `TeamNotifications::EVENT`, so core’s form saves it, and Manage » Settings » Alerts sets it for new users. The table’s hook only adds rows at the end of its first section; the script moves it under **A conversation is assigned to me**. A migration started it as each user’s **A conversation is assigned to me**, and in the defaults for new users, so nobody’s notifications changed with it.

## Switching over

Only the members of a team that changes are updated. Before switching the module on, set up the teams' members and mailboxes so that each user's teams grant what they have now. Then switch it on, and save each team once with its permissions: that writes its members' access. Users who were never in a team keep what they have, until they join one.

## Without the Teams module

Everything stays as core has it. The module requires Teams in `module.json`, but checks that it's on before doing anything.
