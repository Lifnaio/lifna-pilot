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
| Webhook → Active | Off for now. Webhooks arrive in a later release |

### Repository permissions

| Permission | Access | Why |
| --- | --- | --- |
| Metadata | Read-only | Mandatory; lists repositories |
| Contents | Read and write | Read files for planning; commit an approved plan's files to a new `pilot/…` branch |
| Pull requests | Read and write | Open draft pull requests for approved plans (never merges) |
| Issues | Read-only | Import GitHub issues as tasks |

### Organisation permissions

| Permission | Access | Why |
| --- | --- | --- |
| Members | Read-only | Checks that the person connecting an organisation's installation is an admin of that GitHub organisation |

Nothing else. Pilot never merges, so it needs no admin or workflow permissions. Asking for Contents and Pull requests now avoids every installer having to re-approve when step 10 ships.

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

