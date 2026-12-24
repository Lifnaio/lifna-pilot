# Registering the GitHub App

Each Pilot installation uses its own GitHub App (decision D5). Pilot sees only the repositories an installer selects, and gets short-lived tokens for them. Until the variables below are set, Pilot runs without GitHub and says so on the project page.

## 1. Create the App

On GitHub, go to **Settings → Developer settings → GitHub Apps → New GitHub App** (under an organisation's settings if the App should belong to the organisation). Replace `https://pilot.example.com` with your `APP_URL`.

| Field | Value |
| --- | --- |
| GitHub App name | Anything unique, such as "Lifna Pilot (Acme)". The URL slug GitHub derives from it is `GITHUB_APP_SLUG` |
| Homepage URL | `https://pilot.example.com` |
| Callback URLs | Add all three: `https://pilot.example.com/github/callback` (connecting an installation), `https://pilot.example.com/settings/account/github/callback` (each person linking their own GitHub account) and `https://pilot.example.com/login/github/callback` (sign in with GitHub) |
| Expire user authorization tokens | On |
| Request user authorization (OAuth) during installation | **Off**. Pilot runs its own OAuth step after installation so it can check state and PKCE |
| Enable Device Flow | Off |
| Setup URL | `https://pilot.example.com/github/setup` |
| Redirect on update | On, so changing repository access returns to Pilot |
| Webhook → Active | On. Webhook URL `https://pilot.example.com/github/webhook`, with a random secret that you also set as `GITHUB_APP_WEBHOOK_SECRET` |

### Repository permissions

| Permission | Access | Why |
| --- | --- | --- |
| Metadata | Read-only | Mandatory; lists repositories |
| Contents | Read and write | Read files for planning; commit an approved plan's files to a new `pilot/…` branch |
| Pull requests | Read and write | Open draft pull requests for approved plans (never merges) |
| Issues | Read and write | Import GitHub issues as tasks; create an issue for a task written in Pilot when someone asks (never edits or closes issues) |
| Checks | Read-only | Read why checks failed on Pilot's own pull requests, so the agent can propose a fix |
| Actions | Read-only | Read the end of a failed GitHub Actions job's log for the same reason |
| Dependabot alerts | Read-only | Optional. Lets the security update workflow read a repository's open alerts (A48). Without it, scans say so and nothing else changes |

### Organisation permissions

| Permission | Access | Why |
| --- | --- | --- |
| Members | Read-only | Checks that the person connecting an organisation's installation is an admin of that GitHub organisation |

### Webhook events

Subscribe to these events:

| Event | Why |
| --- | --- |
| Pull request | Marks a task done when its pull request is merged, or stopped when it is closed |
| Pull request review | Brings reviews of Pilot's own pull requests, with their inline comments, into the task |
| Issue comment | Brings comments on Pilot's own pull requests into the task |
| Check suite | Tells Pilot when checks fail on the latest commit of its own pull requests |
| Workflow run | Tells Pilot when a GitHub Actions workflow finishes, as a second route to the same check |

Pilot only acts on pull requests it opened, and only on reviews and comments from people with write access to the repository. Write access is checked with GitHub when a review or comment shows its author as a contributor, since GitHub reports members whose organisation membership is private that way. If a webhook doesn't arrive, Pilot still brings in any review or comment it hasn't seen when someone opens the task and every ten minutes in `pilot:check-pull-requests`, and the agent can read every comment on its open pull request itself with a read-only tool. The agent answers reviews and comments in the task, usually with a follow-up plan, and nothing is pushed until someone at the team's approver role approves it. Fixes for failed checks, repeated until the checks pass, and merge conflicts are pushed without approval (decision A17). Either way Pilot adds a commit to the same pull request and never merges.

The agent can also read a pull request or branch it didn't open, once a team member links or names it in the chat (A74). Reading needs no further permission. When the team asks, a plan can also add commits to such a pull request (A75): the approver confirms the pull request and branch, and the task then follows it as it would its own, including check and conflict fixes. Pilot reads whether the branch is protected with `GET /repos/{owner}/{repo}/branches/{branch}`, which Contents already allows. Forks and protected or default branches are refused, and Pilot never force-pushes. A plan can also build on an open pull request (A77): Pilot starts a new branch from it and opens a separate pull request into it. GitHub moves that one to the base branch when the other's branch is deleted on merging.

If GitHub refuses to show Pilot the checks, the task says "Checks can't be read", with the reason and a link to the page on GitHub that fixes it. Usually the permission was added after the App was installed: GitHub applies a new permission to an account only once an owner there accepts it. Until then Pilot can't see or fix failed checks, and it can still show a pull request as ready to merge, so look at the checks on GitHub.

Nothing else. Pilot never merges, so it needs no admin or workflow permissions. Asking for Contents and Pull requests now avoids every installer having to re-approve when step 10 ships.

GitHub also tells the App when an account accepts new permissions, with no subscription needed. Pilot then reads the checks it couldn't read before straight away. Otherwise it looks again when someone presses **Check again** on the task, or within ten minutes.

**Where can this GitHub App be installed?** "Only on this account" for a private installation; "Any account" if other GitHub users or organisations will connect their repositories.

## 2. Collect the credentials

On the App's settings page:

- **App ID** → `GITHUB_APP_ID`
- **Client ID** → `GITHUB_APP_CLIENT_ID`
- **Generate a new client secret** → `GITHUB_APP_CLIENT_SECRET`
- **Generate a private key** downloads a `.pem` file → `GITHUB_APP_PRIVATE_KEY`. Either paste the PEM as it is, or, on hosts that only take one-line values, base64-encode it first: `base64 -w0 key.pem` on Linux, `base64 -i key.pem` on macOS. Delete the downloaded file once it is stored.

The client secret and private key are secrets: keep them in your host's secret store, never in git.

## 3. Connect from Pilot

Open a project, choose **Add repository → Connect GitHub**. GitHub asks where to install the App and which repositories it may see, then asks you to authorise Pilot. Pilot attaches the installation to your current organisation only if your GitHub account administers it: you are the personal account it is installed on, or an admin of the GitHub organisation. GitHub would otherwise let anyone with read access to one repository claim the installation, and through it reach every repository it covers.

Owners and admins of a Pilot organisation can connect GitHub and add or remove repositories. Developers, reviewers and viewers can see which repositories a project uses.

## 4. Linking personal GitHub accounts

Anyone can link their own GitHub account under **Your account**. Pilot runs the App's OAuth step with state and PKCE, reads the account's id and username from `GET /user`, and discards the user token. Linking identifies the person, for example to show the GitHub issues assigned to them; it grants no repository access. One GitHub account can be linked to only one Pilot user.

With `PILOT_GITHUB_SIGN_IN=true`, the sign-in page also offers **Sign in with GitHub**. It signs in only the Pilot user whose linked account GitHub vouches for (matched by GitHub's account id, never by email) and never creates accounts (decision A14).

To try GitHub safely with a test organisation and a test App, see `docs/testing-integrations.md`.
