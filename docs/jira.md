# Connecting Jira

Pilot imports Jira Cloud tickets as tasks. Each Pilot installation registers its own Atlassian OAuth 2.0 (3LO) app. A team's owner or admin connects one Jira site, and then each person links their own Atlassian account, so searches such as "Assigned to me" run as them and respect their Jira permissions.

Pilot reads Jira, and only changes a ticket when a person approves a comment or a workflow says to (see below).

## 1. Create the Atlassian app

1. Go to the [Atlassian developer console](https://developer.atlassian.com/console/myapps/) and choose **Create → OAuth 2.0 integration**.
2. Under **Permissions**, add **Jira API** and enable the `read:jira-work` and `write:jira-work` scopes. Pilot uses write access to post comments a person has approved and, where a workflow says so, to move, assign and comment on tickets.
3. Under **Authorization**, set the callback URL to `https://pilot.example.com/integrations/jira/callback`, using your `APP_URL`.
4. Under **Distribution**, make the app shareable if people from more than one Atlassian organisation will connect.
5. Copy the client ID and secret from **Settings**.

## 2. Configure Pilot

```dotenv
ATLASSIAN_CLIENT_ID=...
ATLASSIAN_CLIENT_SECRET=...
```

Until both are set, the Jira page in Pilot says it isn't set up.

## 3. Connect a team

1. An owner or admin opens **Settings**, then **Jira**, and chooses **Connect Jira**. If their account can open several Jira sites, they pick the team's site.
2. Everyone else opens the same page and chooses **Link my Atlassian account**.
3. On the same page (**Settings → Integrations → Jira**), owners and admins choose **Connect a Jira project**, search for it by name or key, and say which repository its tickets go to. A project already connected can't be added again. Under **Advanced** on the project's own page, choose what Pilot does with its tickets: **Build changes** or **Triage support**. A team might link its development project to build changes and its service desk to triage support.
4. On a project, **Import → Jira ticket** lists tickets assigned to you that aren't done, starting in the project's first Jira project set to build changes. Filter by Jira project, status, current sprint or text. Once a Jira project is chosen, the status list includes that project's own workflow statuses. Owners and admins can also show everyone's tickets.

Imported tasks keep the ticket key and link. Use `{jira}` in a repository's branch pattern or pull request title format, such as `feature/{jira}-{slug}`, and the pull request description links back to the ticket.

The list of connected projects says which repository and workflow each one's tickets end up with, and whether that was chosen or is the team's default. Each project opens on its own page and is saved on its own, so changing one never touches another. Its settings are one line each, saying what is saved; a changed line says **Not saved**. A team can connect up to 50.

## Choose the repository

A ticket's repository is decided in this order: a label rule, then the repository chosen on its Jira project's page, then the team's default. Label rules and the default are under **Advanced routing rules** on the Jira page. Rules apply to tickets picked up by hand and automatically, and are listed by repository name. If a ticket's labels match two repositories, the first one listed wins.

## Hand tickets to Pilot with a label

Under **Automatic pick-up**, an owner or admin can turn on **Pick up tickets automatically** for any linked Jira project. Every five minutes the scheduler (`pilot:pickup-jira`) looks in that Jira project for tickets with the label that aren't done, and starts a task for each new one on the project's first repository, so a plan is waiting for approval. Under **Overnight planning**, tick **Tickets Pilot picks up automatically** to plan at half price with the Message Batches API.

- The search runs as the Pilot app if your team turned it on, otherwise as the person who turned pickup on, so it only sees what that account can see. If they leave the team or unlink Atlassian, pickup pauses and the settings page says why.
- At most 10 tickets per linked Jira project per run, so relabelling a whole backlog can't start dozens of AI replies at once.
- A picked-up task someone deleted is not picked up again.
- Change the label with `PILOT_JIRA_LABEL`. The scheduler must be running (see `docs/deploy-laravel-cloud.md`).

## Plan To Do tickets overnight

The first workflow automation. Under **Overnight planning**, an owner or admin can tick **To Do tickets nobody has picked up** for a Jira project set to **Build changes**. Each night at 1 AM UK time the scheduler (`pilot:plan-ahead`) looks for that Jira project's tickets in the To Do status category, skipping hidden statuses, and starts a task for each one Pilot hasn't seen, planned overnight at half price with the Message Batches API.

- Each ticket is planned once. A ticket that already has a task, including one someone deleted, is never planned again.
- At most the chosen number of tickets per Jira project a night (10 by default, up to 50), most recently updated first. The rest wait for the next night.
- The task waits with no owner. It stays out of the sidebar, the overview and the approval queue, doesn't move the Jira ticket, and doesn't count towards Starter's monthly tasks. Nobody can approve its plan or chat until someone picks the ticket up, from the Tickets tab, the task page or automatic pickup. Then it is an ordinary task belonging to that person: it counts towards the plan's limit that month, and Jira updates run as them.
- The agent is told nobody can answer questions yet, so it writes its best plan with open questions and assumptions at the top. If it judges the ticket needs design first (new screens, layouts or user journeys nobody has decided on), it says what needs designing instead of planning. The task shows **Needs design** and Pilot adds the `needs-design` label to the ticket.
- **Comment on the ticket with the draft plan** (off by default) posts the plan, the design note or the agent's questions, marked as not yet approved.
- The search, the label and comments run as the Pilot app if your team turned it on, otherwise as the person who turned it on. If they leave the team or unlink Atlassian, the team has no Claude key, or the monthly AI budget is reached, planning ahead pauses and the settings page says why. Audited as `task.planned_ahead`, `jira.ticket_planned_ahead`, `jira.ticket_needs_design`, `jira.plan_ahead_commented` and `task.picked_up`.

## Update Jira as tasks move on

A workflow decides what happens to a ticket at each step. Open **Settings → Workflows**, choose the workflow, then **Edit** beside **Jira tickets**. Every moment is one line in that step. One choice covers every connected Jira project set to **Build changes**, and a project whose statuses differ can have its own (A99).

| Step | Move the ticket | Comment | Also |
| --- | --- | --- | --- |
| When a ticket is picked up | Yes | | Assign it to whoever picked it up |
| Once the plan is approved | Yes | The approved plan | |
| When the pull request opens | Yes | The pull request link | |
| When someone presses **Move to UAT** | Yes | The test steps | The press is the go-ahead |
| When testing passes | Yes | | The tester chooses whether to post the result |
| When it is merged | Yes | | |

Each step is set to **Ask me first** or **Do it automatically**, separately for moving and commenting. New steps ask first. Asking puts a suggestion on the task that someone accepts, changes or declines.

An automatic move is only made when the ticket hasn't been started, or is in a status the workflow chose for an earlier step. If someone has put it anywhere else, Pilot asks instead of moving it.

Assigning a ticket to whoever picked it up only happens while that still holds. Once a pull request opens, a tester is asked, the task is finished or archived, or someone else is given the ticket in Jira, Pilot withdraws the offer and leaves the ticket with whoever has it. A move or comment suggested alongside it still waits for an answer.

**Checks.** A status the Jira project doesn't have can be saved as a draft but not published. On the last step, **Check these moves in Jira** looks at a real ticket in each status and says whether Jira's own workflow allows the next move. Jira only tells for one ticket at a time, so a status with no tickets in it isn't checked. A move Jira refuses is a warning, not a block.

**Overview.** The last step follows an example ticket from pickup to done, for the Jira project you choose, and marks what differs from the published version. It only reads settings and Jira: it never changes a ticket, comments or starts work.

**Existing set-ups.** Workflows published before this keep doing what they did, from the choices saved on each Jira project, until someone publishes a change to them. Tasks keep the workflow version they started with. A Jira project linked later starts with the plan and test step comments on.

The **Jira** settings page lists each Jira project with the repository and workflow its tickets go to.

- Once a task has a pull request and its workflow includes UAT, people who can approve plans get a **Move to UAT** button under **Jira updates** on the task. It moves the ticket to the chosen status and posts the test steps (if that's turned on). Audited as `jira.uat_requested`.
  - **The approved plan** posts each plan a person approves, with the approver's name. It goes as soon as the plan is approved unless the step asks first, because approving is already a person's go-ahead. While this is off, the task's details say the plan wasn't posted. Follow-up plans Pilot approves itself to fix failing checks are not posted.
  - **The test steps** posts the approved plan's steps for testers when someone presses **Move to UAT**, or **Reviewed** on the pull request in the task. The review card has a box for it, ticked when this setting is on. With the setting off the box starts unticked, so a repository that publishes its own testing comment doesn't get a second one. The agent writes these steps as part of every plan, in plain English with no code or file paths, and they are approved with the plan. Each plan's steps are posted once, from the latest approved plan that has them. Neither button posts steps the ticket already has. If a later plan changes them, the new steps are posted and say they replace the earlier ones. If a review's steps don't reach Jira, the task offers **Retry posting to Jira**, which doesn't need another review.
  - **When someone is asked to test.** Under **Delegate testing**, people who can approve plans also get **Post the testing notes to the ticket** and **Assign the ticket to the tester in Jira**. Both start ticked, whatever this Jira project's other settings are. With **Move to UAT** ticked too, the ticket is moved, then the notes are posted, then it is assigned. Notes already on the ticket aren't posted again. If the notes don't reach Jira, the ticket isn't assigned, and **Retry posting to Jira** then does both. Whoever Pilot acts as needs Jira's **Assign issues** permission. Pilot finds the tester's Jira account from their own linked Atlassian account, provided a ticket is assigned to them or reported by them. Otherwise it looks at the people on the Jira project's 100 most recently updated tickets, by the email they confirmed in Pilot. It never goes by name. When Jira hides the email or it can't be certain, it assigns nobody and lists those people, so someone who approves plans can say which account is the tester's (audited as `jira.account_confirmed`). Pilot remembers that for the team until it is removed on the Jira page, the person leaves the team or the site is disconnected. Whenever a ticket isn't assigned, the conversation says why, and **Retry assigning in Jira** tries again without posting the notes again. **I'll test it myself** doesn't change the ticket.
- Triage support doesn't go through a workflow's steps. Its two moves, **When it is picked up, suggest** and **When a reply is posted, suggest**, are under **Advanced**, **Updates to Jira** on the Jira project's page, and always ask first.

The list shows that Jira project's own statuses. Pilot moves a ticket through Jira's workflow, so Jira's own rules apply: if the workflow has no move from where the ticket is to the chosen status, nothing changes. A ticket already in the chosen status, or in a status chosen for a later stage, is left where it is, so a late or repeated event never moves it backwards. Neither does accepting an old suggestion: a ticket that is done, or in progress with a pull request, isn't put back, and nor is the ticket of a merged or archived task. Choosing a status by name, or pressing **Move to UAT**, is taken as meant.

Moves and comments run as the Pilot app if your team turned it on (see below). Otherwise they run as the person who picked the ticket up (for automatic pickup, the person who turned pickup on), so they show in Jira under that person's name and need their Jira permissions. If that person has left the team or unlinked Atlassian, or Jira refuses, the task carries on and its chat says what didn't happen. Every move, comment and failure is in the audit log (`jira.uat_requested`, `jira.test_steps_requested`, `jira.status_moved`, `jira.pull_request_commented`, `jira.plan_commented`, `jira.test_steps_commented`, `jira.test_result_commented`, `jira.assign_requested`, `jira.assigned`, `jira.assigned_to_owner`, `jira.assign_outdated`, `jira.assign_failed`, `jira.status_move_failed`).

Someone who can approve plans can press **Send to Jira** on the task to post comments that are missing, such as after a failure. It never changes the ticket's status. It posts the approved plan, and the test steps of the latest approved plan once someone has reviewed the pull request with the steps ticked, been asked to test (testing it yourself counts) or moved the ticket to UAT. Pilot then says what is on the ticket and what isn't, and why. Each comment is posted once, however many people or retries ask for it: Pilot claims it in `jira_deliveries` before calling Jira and keeps an id on the comment (the `lifna.pilot` comment property). If Jira refuses, it can be retried at once. If Jira never answers, Pilot waits 90 seconds and then looks for that id on the ticket before posting again. The delivery keeps the exact text and who submitted it, saved before Jira is called. If the earlier comment turns out to be on the ticket, that text and person are what Pilot records, and an edited retry is told its changes weren't posted. If it isn't there, the edited text is posted instead.

**When a tester records a result.** The tester gets **Post the result to the ticket**, ticked, whatever this Jira project's other settings are. It posts whether testing passed or failed, who tested which commit, the test steps the tester ticked off and their note. Steps they didn't tick are only counted ("5 of 7"), and nothing is said about steps when none are ticked. Ticking it is that person's go-ahead, so a tester who can't approve plans can do it, for their own result only. It never changes the ticket's status. If they untick it, the result stays in Pilot and **Send to Jira** leaves it out too. **Send to Jira** posts a result that is missing for any other reason, while it still covers the latest commit and either the test step comments are on or the ticket already has the test steps. Audited as `jira.test_result_requested`, `jira.test_result_commented` and `jira.test_result_kept`.

## Let Pilot work as its own Jira user

Optional. With the Pilot Forge app installed on your Jira site, Pilot picks up tickets, moves them and posts comments as "Pilot" instead of as a person. The app user doesn't use a Jira licence. Searching and picking up tickets by hand still use each person's own Atlassian account, so people still only see the tickets they can see in Jira.

### For whoever runs Pilot: create the app

Do this once per Pilot installation. On pilot.lifna.io, Lifna has already done it.

1. Install the [Forge CLI](https://developer.atlassian.com/platform/forge/getting-started/) and run `forge login`.
2. In `forge/manifest.yml`, `remotes[0].baseUrl` is set to `https://pilot.lifna.io`. If you host Pilot yourself, change it to your `APP_URL`.
3. From the `forge` folder, run `forge register` (this writes your own app id into the manifest), then `forge deploy -e production`.
4. In the [developer console](https://developer.atlassian.com/console/myapps/), open the app, go to **Distribution**, choose **Sharing** and copy the installation link.
5. Set these and redeploy Pilot:

```dotenv
ATLASSIAN_FORGE_APP_ID=...        # the UUID at the end of app.id in forge/manifest.yml
ATLASSIAN_FORGE_INSTALL_URL=...   # the installation link from step 4
```

The app has no code. Forge calls `POST /integrations/jira/forge` on install, on upgrade and every hour. Each call is signed by Atlassian, and carries the app's token for that Jira site, which lasts a few hours. Pilot checks the signature against Atlassian's published keys and keeps the latest token. Forge charges nothing for apps that only call out to their own server.

### For each team

1. A Jira admin opens **Pilot in Jira** on Pilot's Jira page and chooses **Install the Pilot app in Jira**.
2. In Jira, give the app access only to the projects Pilot works on. By default, Jira gives apps access to every project through the *atlassian-addons-project-access* role.
3. Back in Pilot, an owner or admin who is also a Jira admin on that site chooses **Work as the Pilot app**. Pilot checks their Jira admin rights with their own Atlassian account.

From then on, Pilot never falls back to a person. If the app stops checking in, for example because it was removed from Jira, Pilot doesn't pick up, move or comment on tickets. The page and each affected task say why. **Go back to working as people** turns it off.

## Ticket comments and follow-ups

- While replying, the agent can read Jira tickets with a `read_jira_ticket` tool: the task's own ticket, as the Pilot app or the person who picked it up, and tickets a team member links or mentions in the chat (by key or by a link such as `…?selectedIssue=WEB-5188`), as the member who mentioned them. It sees the summary, status, description and the latest 30 comments. No other ticket can be read, so ticket text, repository files or model output can't point the agent elsewhere in Jira, and nothing is stored.
- While a task's pull request is open, new comments on its ticket come into the task chat as **Jira** activity every 10 minutes (`pilot:check-jira-comments`, as the Pilot app or the person who picked the ticket up), and the agent answers, usually with a follow-up plan, unless the task's workflow turns off answering reviews and comments. The people on the task are told about every new comment, whatever the agent answers (see below). Like GitHub review comments, a follow-up plan for a Jira comment waits for approval. Comments from before the pull request opened, and comments Pilot posted itself (marked with the `lifna.pilot` comment property), are left out. Audited as `task.jira_feedback`. See open question O17.

### Who hears about a comment

- A new comment puts the task under **Needs you** for the people on it, even while someone is testing, and shows the comment in the task with **Plan a fix** and **Mark as read**. It is pushed at once and emailed after 10 minutes, under the existing **Tasks that need me** switches. It stays until someone writes in the task, presses either button, or decides a plan Pilot wrote after the comment. Audited as `task.jira_comment_read`.
- Nobody is told about their own comment. Pilot recognises a person by their linked Atlassian account, an account confirmed for them, or their confirmed email, never by name.
- For 30 days after the merge, Pilot still reads the ticket, about once an hour. A new comment brings the task back from the archive. Pilot does no work on it until someone presses **Start a follow-up task**, which starts a new task on the same repositories with the comment in it as untrusted Jira activity. **Mark as read and archive** puts the task away again. Audited as `task.restored` and `task.follow_up_started`.
- If Pilot can't read an open task's ticket, the task says why and who can put it right, and shows under **Needs you** for that person. This isn't pushed or emailed, because one lapsed Atlassian link affects every task of theirs. Pilot keeps its place and reads what it missed once it can. Jira being briefly unavailable isn't reported.
- When this was added, tasks that had merged in the 30 days before started from comments made in the last 7 days.

## Comment instead of a plan

When a ticket turns out to need no code change, someone who can approve plans can choose **Reject plan** on the plan and **Comment on** the ticket. The agent drafts the comment from the ticket, the conversation and the reason they gave. As with support triage, nothing reaches Jira until a person reads it, edits it and chooses **Post to Jira**; it is then posted as that person (or the Pilot app) through the same one-delivery protection, and the task is done. **Finish without posting** ends the task with nothing sent, unless the comment is being posted or Jira hasn't yet confirmed whether it took it; choosing **Post to Jira** again after two minutes settles that. A new plan or a newer draft replaces an unposted one, which can't be posted afterwards. It isn't offered while the task has an open pull request. Audited as `task.plan_rejected`, `jira.comment_posted` and `task.finished_without_comment`.

## Support triage

A ticket imported or picked up from a Jira project set to **Triage support** becomes a triage task instead of a change task. The agent investigates the ticket against the repository and drafts a Jira comment: what it found, the likely cause, what else is needed from the reporter and a suggested next step. It doesn't write a code plan.

The draft appears in the task chat. Someone with approval rights can edit it and choose **Post to Jira**; it's posted as them (or as the Pilot app, if your team turned it on, with the approver recorded in the audit log), as an internal note on service desk tickets, and audited. A newer draft from the agent replaces an unposted one, so an old draft can't be posted by mistake. If the ticket needs a code change, start a separate task.

## Security

- Pilot asks for `read:jira-work`, `write:jira-work` and `offline_access`. Write access is used for posting a triage comment a person approved, as that person, marked internal on service desk tickets, and for the moves, assignments and comments an owner or admin set in a workflow. Accounts linked before write access was added must unlink and link again to post comments.
- Access and refresh tokens are stored encrypted, one pair per person per team, and are never shown or logged. Atlassian rotates refresh tokens, and Pilot saves each new one.
- If a person revokes Pilot in their Atlassian account, Pilot unlinks them and asks them to connect again.
- Disconnecting the site removes every person's link for that team and turns off the Pilot app for it. Imported tasks stay.
- The Pilot app's token is stored encrypted, one per Jira site, and is never shown or logged. Calls to `/integrations/jira/forge` are accepted only with a valid invocation token that Atlassian signed for this installation's app.
- The Pilot app acts across the whole Jira site, up to whatever access Jira gives it. That's why only someone who is both a Pilot owner or admin and a Jira admin on the site can turn it on for a team.

To try this safely with test accounts and short-lived credentials, see `docs/testing-integrations.md`.
