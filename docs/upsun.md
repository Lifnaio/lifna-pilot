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

Upsun's GitHub integration names a pull request's environment `pr-<number>`, and a branch's environment takes the branch name. Pilot looks for the pull request's environment first, then the branch's. For pull request environments to exist, the Upsun project's GitHub integration must have **Build pull requests** turned on.

Pilot asks Upsun when someone opens a task page, and remembers the answer for a minute.

## Deploy activity and logs

Owners, admins and developers can open **Deploy activity and logs** from a task's preview card. Pilot asks Upsun for that environment's last five deploys, with their result and the end of each build and deploy log (up to 300 lines). Each time someone opens the page, it's recorded on the team's audit trail. Viewers can't open it.

Upsun's REST API doesn't offer application or PHP logs: those need SSH, so they're not shown.

## What Pilot sends where

Only the token goes to `auth.upsun.com`, to get a 15-minute access token, and Pilot only sends GET requests to `api.upsun.com`. Nothing from Upsun is sent to an AI provider yet. If a preview has HTTP access passwords, Pilot only shows that it's password protected and never stores or shows the passwords.

No environment variables or operator settings are needed.
