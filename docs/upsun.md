# Connecting Upsun

Pilot reads a team's Upsun projects so each task shows the preview environment for its pull request or branch, with its address, whether it's live and whether the last deploy worked, and people can read its recent deploy logs. Pilot only reads: it never deploys, redeploys, changes or deletes anything on Upsun.

## 1. Create a read-only machine user

Upsun API tokens can do whatever their user can do, and they can't be limited further. So don't use a person's token.

1. In the Upsun Console, invite a new user for Pilot, such as `pilot@your-agency.example`, to each project Pilot should see.
2. Give that user the **Viewer** role on the project, and no more on any environment type.
3. Sign in as that user and create an API token in the account settings, under **API tokens**.

Rotate the token now and then. If it leaks, revoke it in Upsun and add a new one in Pilot.

## 2. Add the token to Pilot

An owner or admin opens **Team → Hosting**, pastes the token and chooses **Save and verify**. Pilot checks the token with Upsun, stores it encrypted and only ever shows its last four characters.

## 3. Link each repository

In a project, open a repository's **Settings** and enter its Upsun project ID under **Preview sites on Upsun**. The ID is in the project's address in the Upsun Console, or run `upsun project:info id`. Pilot checks that the team's token can see the project before it saves the link.

## How previews are matched

Upsun's GitHub integration names a pull request's environment `pr-<number>`, and a branch's environment takes the branch name. Pilot looks for the pull request's environment first, then the branch's. For pull request environments to exist, the Upsun project's GitHub integration must have **Build pull requests** turned on. If **Build draft pull requests** is off, Upsun only builds the environment once the pull request is ready for review.

Until the pull request's environment is running, the task's preview card says what it's waiting for: a pull request, a draft pull request to be marked ready for review (with a link to it), or Upsun to build one for a pull request that's ready. Pilot learns that a pull request is a draft or ready for review from GitHub's `ready_for_review` and `converted_to_draft` webhooks, and checks again when someone opens the task. It doesn't use the branch's own environment for this, because Upsun keeps one switched off for every branch.

Pilot asks Upsun when someone opens a task page, and remembers the answer for a minute.

## Deploy activity and logs

The preview card's title row says how the preview stands: ready to open, deploying, paused, switched off or failed. Next to **Deploy logs**, **Open in Upsun** links to the environment's page in the Upsun Console, where Upsun keeps every activity and its full log. To build that address, Pilot reads the project's organisation and the organisation's name once a day; if the token can't read the organisation, the link uses the organisation's ID instead. If a pull request's environment is switched off, the card says so and links to the same page, where it can be activated.

Owners, admins and developers can also choose **View in Pilot** there, which shows the logs over the task. Pilot asks Upsun for that environment's last five deploys, with their result and the end of each build and deploy log (up to 300 lines). Each time someone opens them, it's recorded on the team's audit trail. Viewers can't open it.

Upsun's REST API doesn't offer application or PHP logs: those need SSH, so they're not shown.

## Watching the live site

An owner or admin can turn on **Watch the live site** for a linked repository on its project's **Settings** tab. Every 15 minutes Pilot reads these numbers for the project's production environment from Upsun's observability API, with the same token:

- CPU and memory per container, against their limits (`/observability/resources/summary`)
- disk use per mount, and how much it grew over the last day
- requests, 5xx responses and response times per page (`/observability/http/breakdown/urls`)
- how many log entries there were at each level (`/observability/logs/overview`). Pilot reads the counts only, never the log lines

Simple rules compare the last hour with the day before. Normal sensitivity raises a problem when memory or CPU is above 85 to 90% of its limit, a disk is 80% full or will fill within 14 days, more than 2% of requests fail with server errors, there are three times the usual log entries at or above the chosen level, or pages are twice as slow as usual and take over a second. Low and high sensitivity move those lines. No AI is used for the check.

A problem shows on the project page until it has been quiet for a day. Owners, admins and developers can start a task from it, which writes the numbers and the slowest page paths into the task for Claude to plan a fix, or dismiss it. Page paths are kept without their query strings, which can hold personal data.

If a check says Upsun refused, make sure the token's user can see the production environment.

## What Pilot sends where

Only the token goes to `auth.upsun.com`, to get a 15-minute access token, and Pilot only sends GET requests to `api.upsun.com`. Nothing from Upsun is sent to an AI provider on its own. When a person starts a task from a site watching problem, the task text holds that problem's numbers and page paths, and goes to Claude like any task. If a preview has HTTP access passwords, Pilot only shows that it's password protected and never stores or shows the passwords.

No environment variables or operator settings are needed.
