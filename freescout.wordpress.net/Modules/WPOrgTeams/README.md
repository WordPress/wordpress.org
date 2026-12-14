# WP.org Teams

Grants mailbox access and user permissions through the Teams module's teams, so agents are users rather than administrators, and nobody's access is set one user at a time. Each member gets exactly what their teams have.

## How it works

- **A team's page** (Manage » Teams) gets a Permissions group under its mailboxes, with core's user permissions, those of modules like Workflows included. A team's mailboxes and permissions are what its members get.
- **Members' access is written to them.** Core reads mailbox access from `mailbox_user` and permissions from the user's `permissions` column, without a hook, so each member's rows are updated whenever a team's members, mailboxes, or permissions change, the team is deleted, or the member's role changes. A mailbox a member keeps keeps its other settings, like muting it.
- **Failed updates are retried.** If a member's access can't be written, the module logs it and tries again on the queue, for about a day. After that, the update is listed under failed jobs on Manage » System, which can retry it, until core clears failed jobs at the end of the week. Saving any of the member's teams also writes it again.
- **Teams only.** Users get nothing beyond what their teams grant: someone who leaves their last team has no mailboxes. Permissions a team doesn't grant are left unset, so Manage » Settings' defaults for all users still apply. "Can see only assigned conversations" isn't a team permission and stays as it is. Administrators aren't changed: they have everything anyway.
- **A user's Teams page** replaces core's Permissions page, which redirects to it, except for robots, whose mailboxes are still set there. Administrators, and members of a team with "Users are allowed to manage users", change a user's teams there; those allowed to manage users can't change administrators'. It also lists what the teams give.
- **Create a New User** asks for teams instead of mailboxes.
- **A new mailbox** gives the users checked on its form no access: add it to a team instead.
- **A mailbox's Permissions page** lists its teams and their members instead of every user, with the access settings (Edit Mailbox, Permissions, Auto Replies, Email Signature) per team. Core saves them on the team's own `mailbox_user` row; each member gets a setting if any of their teams has it. As in core, those with the Permissions setting can change other teams' settings but not their own teams'. “Hide from Assign list” is offered for administrators only, since they have access without a team. Saving keeps the mailbox's teams, their members, and users in no team yet who had access.

## The team form

The Teams module's form has no hook to add fields with. The module serves `teams::update` from its own `Resources/views/teams/`, which renders the Teams module's form and adds the Permissions group before the form group of its Save button (`Services/TeamForm.php`). Updates to the Teams module's form come through; if its Save button can't be found anymore, the form shows without the permissions, and the module logs it.

A hidden field tells the save that the permissions were on the form, so a form without them never clears a team's permissions.

## Notifications about team conversations

The Teams module treats team conversations as each member’s own, for notifications too. Here, **A conversation is assigned to one of my teams**, on the Notifications page and in Manage » Settings » Alerts, decides by medium whether they notify: being assigned to the team, and customer and user replies to its conversations. The “assigned to me” rows then cover only conversations assigned to the agent personally. The row starts unchecked for new agents. Agents still hear about team conversations they follow, which replying to one does.

## Without the Teams module

Everything stays as core has it. The module requires Teams in `module.json`, but checks that it's on before doing anything.
