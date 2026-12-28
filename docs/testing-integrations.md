# Testing GitHub, GitLab and Jira safely

How to try Pilot against real code hosts and a real Jira site without risking real repositories, real tickets or anyone's own credentials. Everything here is for a test installation, such as the review site for a pull request, never production.

The idea is the same for all three: **a separate test account, owning only throwaway test data, with credentials that are only ever entered into the test installation.** If one leaks or a test goes wrong, you delete the account or the data and nothing real is touched.

## Before you start

- Use a test installation with its own database and its own `APP_KEY`. Pilot encrypts tokens with `APP_KEY`, so tokens saved on the test site can't be read by production, and the other way round.
- Keep `MAIL_MAILER=log` (or a test inbox such as Mailpit) so notifications never reach real people.
- Use a separate Claude API key with a low spending limit set in the Anthropic console, and set a monthly budget for the test team in Pilot's **Usage and spend** report, with **Pause the agent when the budget is reached** ticked.
- Store every credential below in the test host's secret store or a local `.env` that is not committed. Never paste one into a ticket, a pull request, a chat or a screenshot.
- Pilot never merges and never deploys. Even so, test only against repositories where a merge or a broken branch wouldn't matter.
- When you finish, revoke the tokens and delete the test accounts' apps (see "Cleaning up").

## GitHub

### Accounts and repositories

1. Create a GitHub organisation for testing, such as `acme-pilot-test`. A free organisation is enough. Don't use your company's organisation.
2. Create two or three small repositories in it, for example `shop` and `api`, so you can try a task across several repositories. Give each a README, a little code and a simple GitHub Actions workflow (one that passes and can be made to fail is useful for the CI fix limit).
3. Create a second GitHub account (a "test reviewer") and add it to the organisation with **read** access to `shop` only. You will use it to check that repository access is respected.
4. Optional: turn on Dependabot alerts in one repository and add an old dependency with a known advisory, to try the security update workflow.

### A GitHub App just for the test site

Each installation has its own GitHub App (`docs/github-app.md`). Register a new one for the test site, owned by the test organisation:

- Name it so it is obviously a test, such as "Lifna Pilot (test)".
- Point every URL at the test site's `APP_URL`.
- Under **Where can this GitHub App be installed?** choose **Only on this account**, so it can't be installed anywhere else.
- Give it the permissions and webhook events listed in `docs/github-app.md`, and nothing more.
- Install it on the test organisation and select only the test repositories.

Put its App ID, slug, client ID, client secret, private key and webhook secret in the test site's environment (`GITHUB_APP_*`). If the test site can't receive webhooks from GitHub (a laptop, for example), Pilot still checks pull requests when you open a task and every ten minutes, so everything works, only more slowly. A tunnel such as `cloudflared` or `ngrok` gives GitHub a public URL for the webhook if you want it instant.

### What to try

| Check | How |
| --- | --- |
| Repository access | Set the test team to **Follow GitHub and GitLab** on **Repositories**. Sign in as the test reviewer (linked to the second GitHub account under **Your account**). They should see `shop` and its tasks, and nothing on `api`. A task that works on both should be hidden from them entirely, and opening its address should give "not found". |
| A task across repositories | Start a task on `shop`, add `api`, and ask for a change that needs both. The plan should have a section per repository and a merge order. Approve it: each repository gets its own branch and draft pull request, and each pull request lists the others. |
| CI and Fix with Pilot | Make a check fail in one repository's pull request. Task details shows the failure on that repository only, with its own **Fix with Pilot**. Pilot fixes it on its own up to the workflow's limit (3 by default), then stops and asks. |
| A check the task didn't cause | On a failing check, press **Follow up in new task**: a new task starts on that repository with what the check said, and the button becomes **See follow-up task**. Then press **Ignore** and give a reason: the task can be reviewed and tested, and Task details says who ignored it and why. Push another commit: the failure is back, and Pilot leaves it to people instead of trying to fix it. |
| Completion | Merge one pull request on GitHub. The task stays open and says what is left. Merge the other: the task finishes and archives itself. |
| Restricted review | Ask the test reviewer to review a task on `api`. They should see the restricted-access screen with who invited them and **Request access**, and nothing about the task. |

### Repository access without a real second person

GitHub is the source of truth for who can read what, so access can only be tested with a second real GitHub account. Use the test reviewer account for this and don't borrow a colleague's.

## GitLab

### Accounts and projects

1. Create a new account on gitlab.com used only for testing. Don't test on git.drupalcode.org: its token policy needs approval for automation, and test merge requests would be visible to the Drupal community (`docs/gitlab.md`).
2. Create a group, such as `acme-pilot-test`, with one or two small private projects.
3. Optional: create a second gitlab.com test account and add it to one project as **Reporter**, to check per-person access.

### Tokens

Create a **personal access token** on the test account with an expiry of a week or two:

- `read_api` to try reading and planning only.
- `api` to try merge requests as well.

Pilot only calls the hosts in `PILOT_GITLAB_HOSTS`; `gitlab.com` is included by default. In Pilot, an owner or admin adds the repository with the token (**Add repository → GitLab**). Each member who should see GitLab repositories while the team follows GitHub and GitLab adds their own token under **Your account → GitLab accounts**: Pilot asks GitLab, as that person, what they may see. Someone with no token of their own sees no GitLab repositories in that mode.

### What to try

- Plan and approve a change: Pilot opens a draft merge request with an AI-assisted note, and never comments on it or merges.
- Merge or close it on GitLab, then open the task: Pilot notices on the next check.
- Sign in as the second test account with its own token: it sees only the project it is a member of. Remove its token and it sees none.

## Jira

### A site of its own

1. Create a free Jira Cloud site for testing at atlassian.com (up to 10 users are free), such as `acme-pilot-test.atlassian.net`. Use a new Atlassian account for it, not your work account.
2. Create a Scrum or Kanban project, such as `PIL`, with a few tickets. Add a `UAT` status to its workflow if you want to try UAT.
3. Optional: invite a second test Atlassian account to see that "Assigned to me" runs as each person.

### An Atlassian app just for the test site

Register a new OAuth 2.0 (3LO) app in the Atlassian developer console under the test account (`docs/jira.md`):

- Name it as a test app, with the callback URL on the test site.
- Scopes `read:jira-work` and `write:jira-work` only.
- Leave distribution off ("not sharing"), so only the test account's sites can use it.

Set `ATLASSIAN_CLIENT_ID` and `ATLASSIAN_CLIENT_SECRET` on the test site. Leave the Forge app variables empty unless you are testing Pilot as its own Jira user; that needs the Forge app deployed to a development environment with `forge deploy` and installed on the test site only.

### What to try

- Connect the test site from **Jira**, link a Jira project on the team's settings, and import a ticket.
- Ticket updates: in the workflow's settings, leave ticket updates as **Suggest**. Moving the task on should create suggestions you can accept, change or decline, and nothing should change in Jira until you accept. The exception is an approved plan: with **Comment with the plan once someone approves it** on, it is posted straight away. Press **Send to Jira** twice afterwards and check that no comment is repeated. For a drafted triage reply, take the network away while it posts, then post it again with an edit two minutes later: Pilot should show the wording that is on the ticket.
- Label pickup: turn on pickup for `PIL`, add the `lifna-pilot` label to a ticket, and run `php artisan pilot:pickup-jira` (or wait five minutes with the scheduler running).
- Security tickets: in a security update workflow's ticket setting, try **Suggest creation** first, then **Create automatically**, and check that a second scan of the same vulnerability doesn't create a duplicate.

## Figma

1. Create a Figma account used only for testing, and a file with two frames, one for desktop and one for a phone.
2. Register a private OAuth app under it (`docs/figma.md`) with the test site's callback URL, and set `FIGMA_CLIENT_ID` and `FIGMA_CLIENT_SECRET` on the test site.

Then check:

- Connect from **Settings, Integrations, Figma**. Cancel once first: nothing should be connected.
- Paste a link to a frame into a task's message box, and one to the whole file: the second should say how to copy a link to a frame.
- Put a link in a test Jira ticket and pick it up. The design should be in Task details, and the plan should have a **Design** section.
- Change some text in the frame, wait an hour, and open the task: the plan should show both versions.
- Sign in as someone whose Figma account can't open the file. They should see the saved copy, and adding the same link themselves should say their account can't open it.

## Cleaning up

| Where | What to remove |
| --- | --- |
| GitHub | Uninstall the test GitHub App from the test organisation, then delete the App (its private key and client secret stop working). Delete the test organisation or its repositories when you're done. |
| GitLab | Revoke the personal access tokens on the test accounts (**Preferences → Access tokens**), or let them expire. In Pilot, remove them from **Your account** too. |
| Jira | Delete the test OAuth app in the developer console and remove Pilot under the test account's **Connected apps**. Delete the test site if you no longer need it. |
| Figma | Delete the test OAuth app, and remove it under the test account's **Settings, Security, Connected apps**. |
| Claude | Revoke the test API key in the Anthropic console. |
| Pilot | Drop the test site's database. Tokens in it are encrypted with that site's `APP_KEY` and can't be used elsewhere. |

If a credential is ever exposed (committed, pasted or shown in a recording), revoke it straight away and create a new one: test credentials cost nothing to replace.
