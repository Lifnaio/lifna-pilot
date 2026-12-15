# Connecting Vallic Cloud

Pilot reads a team's Vallic Cloud projects so each task shows the development environment for its branch, with its address, whether it's running and whether the last deploy worked, and people can read its recent build and deploy logs. Pilot only reads: it never deploys, redeploys, rolls back, changes or deletes anything on Vallic Cloud.

## 1. Create a read-only user for Pilot

Vallic Cloud personal access tokens have no scopes: a token can do whatever its user's role in the team allows, and a Developer can deploy. So don't use a person's token.

1. In the console, invite a new user for Pilot, such as `pilot@your-agency.example`, with the **Viewer** role, and limit it to the projects Pilot should see.
2. Sign in as that user and create a token under **Your account → Access tokens**. Each token belongs to one team.

Tokens expire after 7, 30 or 90 days, and Vallic Cloud emails the user 14 days before. Add the new token in Pilot before the old one runs out. If it leaks, revoke it in the console and add a new one in Pilot.

## 2. Add the token to Pilot

An owner or admin opens **Team → Hosting**, pastes the token into the Vallic Cloud card and chooses **Save and verify**. Pilot checks the token with `GET /me`, stores it encrypted and only ever shows its last four characters.

## 3. Link each repository

In a project, open a repository's **Settings** and enter the project's machine name (as in the console address and `vallic.yaml`) or its number under **Preview sites on Vallic Cloud**. Pilot checks that the team's token can see the project and stores its number, which never changes.

## How previews are matched

Vallic Cloud doesn't build environments for pull requests. Development environments each track one branch (named `dev-` and the branch), and no two environments in a project track the same branch. Pilot shows the staging or development environment whose branch is the task's branch, never production. For Pilot's branches to get one, add a development environment for the branch with **Deploy on push** on.

Pilot asks Vallic Cloud when someone opens a task page, and remembers the answer for a minute.

## Deploy activity and logs

Owners, admins and developers can open **Deploy activity and logs** from a task's preview card. Pilot lists that environment's last five builds and deploys from `GET /tasks`, with their result and the end of each log (up to 300 lines, from `GET /tasks/{id}/log`). Each time someone opens the page, it's recorded on the team's audit trail. Viewers can't open it.

Vallic Cloud doesn't store application logs, so there are none to show.

## Site watching

Not yet. Vallic Cloud's API gives CPU, memory and disk readings but not their limits, request counts, errors or response times, so Pilot's rules can't run on it.

## What Pilot sends where

Only GET requests go to `https://console.vallic.com/api/vc/v1`, which is pinned in code, with the token as a bearer token. Nothing from Vallic Cloud is sent to an AI provider.

No environment variables or operator settings are needed.
