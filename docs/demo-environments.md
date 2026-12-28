# Demonstration environments (Laravel Cloud previews)

A demonstration environment is a disposable copy of Pilot, such as a Laravel Cloud preview for a pull request, filled with test accounts and tasks in every state of the approved designs. Everything outside Pilot is simulated: GitHub, GitLab, Jira, Claude, Lifna Cloud previews and email. Nothing leaves the server, no AI provider is paid, and no real repository, ticket or inbox is touched. Decision A56 in `docs/decisions.md` records the rules.

## What demo mode does

`PILOT_DEMO=true` turns it on, and only where it is safe. It stays off, whatever the variable says, when:

- `APP_ENV` is `production`. Previews use `APP_ENV=preview`.
- `APP_URL`'s host is listed in `PILOT_DEMO_FORBIDDEN_HOSTS` (default `pilot.lifna.io`).

When it is on:

- GitHub, GitLab, Jira, Figma, Claude (chat and batch), the Lifna Cloud hosting provider and email are replaced by simulations. Their state is kept in the database (the `cache` table, under `demo:`), so it survives deployments and is removed with the database.
- Laravel's HTTP client refuses every outbound request, as a last line of defence. Push notifications don't go through it and stay off unless `PILOT_DEMO_PUSH=true`.
- Email goes to an in-app outbox (**/demo/outbox**). Each person sees only the email sent to them and the invitations they sent. After a password reset or sign-up, an **Open the simulated email** button on the page opens that message; a signed-out browser sees only the messages it caused, never a shared test account's.
- Sign-up, invitations and email changes accept only `@demo.lifna.test` addresses, so nobody types a real one and the next deployment's seed isn't refused.
- Connecting a service is simulated from start to finish: GitHub shows a page standing in for its install and authorise steps, the AI key is `sk-ant-demo`, and any text works as a GitLab token. Real-looking keys (`sk-ant-api…`, `glpat-…`) are refused, so none is stored in a preview.
- Queued work runs in the request that asked for it (`QUEUE_CONNECTION=sync`), and background work Pilot does after a response (agent replies, writing a change, waiting for CI) is paced so it can be watched, then stops. Nothing polls, and nothing runs again on its own.
- Every scheduled command is skipped, so a preview scaled to zero is never woken by Pilot.
- Public registration is off unless `PILOT_DEMO_REGISTRATION=true` (`PILOT_REGISTRATION` is ignored in demo mode). While it is off, **/register** shows a "Sign-ups are closed" page pointing to the test accounts, and the sign-in page has no "Create an account" link. Set `PILOT_DEMO_REGISTRATION=true` to try the sign-up and first-run journey: new accounts then confirm their address through the simulated email, as they would for real. Billing, GitHub sign-in, Composer and package downloads are off.
- Every response carries `X-Robots-Tag: noindex, nofollow, noarchive`.
- Test accounts never show GitHub avatars: their GitHub ids are made up and would belong to real people.

Seeding and resetting are also refused whenever the database holds any account whose email is not on the reserved `demo.lifna.test` domain, so neither command can touch a real database.

## Laravel Cloud setup

Do this once, on the Pilot application's target environment (the one previews are made from), under **Settings → Preview environments → New automation**.

### Automation rules

| Setting | Value | Why |
| --- | --- | --- |
| Auto-deploy on creation | **Off** | You start each preview's first deployment by hand |
| Delete on merge or close | On | The preview and its database go with the pull request |
| Enable branch filtering | Optional | |

### Replication settings

| Resource | Value |
| --- | --- |
| Compute | **Create new and scale to zero** |
| Database | **Create new and scale to zero** (Laravel MySQL) |
| Cache | **Create new and scale to zero** (Valkey). Never share the production cache |
| Object storage | **Create new bucket** (only needed for chat screenshots) |
| WebSockets | No WebSockets |

Never choose **Share with the target environment** for the database: demo data would be written into it. (Seeding would refuse anyway, because the target's database has real accounts.)

### Options

| Option | Value | Why |
| --- | --- | --- |
| HTTP basic authentication | **On**, with a password you share with testers | Keeps bots and link previews from waking a sleeping preview, on top of Pilot's own sign-in |
| Error monitoring | Disabled, or inherit | |

### Environment variables

Previews don't inherit variables, so the automation needs all of these. Cloud prefills `APP_KEY` and injects the database and cache credentials.

| Variable | Value |
| --- | --- |
| `APP_ENV` | `preview` (never `production`) |
| `APP_DEBUG` | `false` |
| `PILOT_DEMO` | `true` |
| `PILOT_DEMO_PASSWORD` | Required. A secret of at least 12 characters: the password of every test account. The seed command refuses without it, and never prints it |
| `PILOT_REGISTRATION` | `false` |
| `PILOT_DEMO_REGISTRATION` | `false`, or `true` to test sign-up and onboarding |
| `PILOT_DEMO_PUSH` | leave unset, or `true` to try push notifications on real devices. Needs `VAPID_PUBLIC_KEY` and `VAPID_PRIVATE_KEY` too: make a pair for previews only, never production's. Messages then go to the browsers' push services, the one thing a demonstration sends outside itself |
| `QUEUE_CONNECTION` | `sync` |
| `CACHE_STORE` | `redis` |
| `SESSION_DRIVER` | `redis` |
| `SESSION_COOKIE` | `__Host-pilot_session` |
| `SESSION_SECURE_COOKIE` | `true` |
| `MAIL_MAILER` | `log` (demo mode sends to the outbox anyway; no mail credentials) |
| `PILOT_CHAT_IMAGES_DISK` | the preview bucket's disk name, if you attach one |

Leave out every real credential: no `GITHUB_APP_*`, Jira, GitLab, Figma, Anthropic, Resend or Stripe keys. Optional: `PILOT_DEMO_STEP_SECONDS` (default `2`) sets how long each simulated step takes.

`APP_URL` can be left to Cloud's preview domain. If you set `PILOT_DEMO_FORBIDDEN_HOSTS`, include production's host.

### Build and deploy commands

Build commands are copied from the target environment and stay as in `docs/deploy-laravel-cloud.md`.

Deploy commands: add the seed command after the migration.

```bash
test -f public/build/manifest.json || { echo "public/build/manifest.json missing: check the npm build commands"; exit 1; }
php artisan migrate --force
php artisan lifna:demo:seed --if-enabled
```

Keep it in the deploy commands, so every deployment applies any newer version of the demonstration data. The command is built for that:

- With demo mode off (production, or any environment without `PILOT_DEMO=true`) it prints one line and succeeds, so the same deploy commands are safe on the target environment.
- On a preview's first deployment it runs the migrations and seeds, in about a second.
- On every later deployment it upgrades the data in place: it adds any account, team, membership, repository, workflow or scenario that is missing (a preview seeded by an older version gains Blake, Jamie and the newer scenarios), and keeps everything that is already there exactly as testers left it. It reports the dataset version it moved from and to, what it added, and any scenario it couldn't build.
- Each fixture is found by what identifies it (an email, a team's name and owner, a repository's full name, a scenario's ticket or title) and recorded in a ledger with the dataset version, so running it twice, or after an interrupted run, never makes duplicates. Each scenario is built in its own transaction.
- Accounts it adds use `PILOT_DEMO_PASSWORD`; accounts already there keep their password.
- If demo mode is asked for somewhere unsafe, it fails the deployment with the reason.

### Scheduler, workers and queues

- **Scheduler: off** on the preview's App cluster. Laravel Cloud wakes a sleeping cluster to run scheduled commands, so a preview with the scheduler on never stays asleep. Pilot skips every scheduled command in demo mode, but the wake-up itself costs. If the automation copies the target's scheduler setting, turn it off on the preview (**Infrastructure → App cluster**) before you start its first deployment.
- **No worker clusters and no managed queue.** Nothing is queued in demo mode.
- Background processes: none.

### Starting a preview

1. On the open pull request, in **Settings → Preview environments → Open pull requests**, choose **Create preview**.
2. **Check the preview has its own database attached** (its Infrastructure page shows a Laravel MySQL database). Without one, Laravel falls back to a SQLite file that doesn't exist on the server, and `lifna:demo:seed` and `lifna:demo:reset` stop with "No database is configured". If it's missing, add a database to the preview (or set the automation's Database to **Create new and scale to zero** and recreate the preview), then redeploy.
3. Check the preview's App cluster has the scheduler off.
4. Start the first deployment by hand. The deployment log ends with the test accounts.
5. Open the preview (HTTP basic auth: user `admin`), sign in as a test account, and open **/demo** for the guide.

## Test accounts

Every account uses `PILOT_DEMO_PASSWORD`. Emails are on `demo.lifna.test`, which can't receive mail.

| Account | Email | Role | Use it for |
| --- | --- | --- | --- |
| Chris Archer | `chris@demo.lifna.test` | Owner of Lifna, developer in Westbrook Studio | The main journey: plans, approvals, CI fixes, testing handover, merging |
| Morgan Ellis | `morgan@demo.lifna.test` | Admin | Members, integrations, workflows (has a draft workflow waiting) |
| Sam Okafor | `sam@demo.lifna.test` | Developer, plan approver | Asking for plan reviews; the only developer who sees the billing ledger task |
| Priya Shah | `priya@demo.lifna.test` | Reviewer, tester | Recording a UAT pass or fail on FERN-71 |
| Taylor Brooks | `taylor@demo.lifna.test` | Developer without lifna-core access | The restricted-access screen for a review request |
| Jordan Reyes | `jordan@demo.lifna.test` | Viewer | Read-only access |
| Alex Kim | `alex@demo.lifna.test` | Personal team only | The first-run experience |
| Riley Chen | `riley@demo.lifna.test` | Owner of Westbrook Studio | A second team on GitLab, kept apart from Lifna |
| Blake Morgan | `blake@demo.lifna.test` | Owner of a new, empty team | Setting a team up from the first step |
| Jamie Lowe | `jamie@demo.lifna.test` | Owner of Fernhill Digital | Coming back to a half-finished setup: GitHub is connected, so it resumes at adding a repository |
| Avery Quinn | `avery@demo.lifna.test` | Super admin | The super admin area |

A pending invitation for `casey@demo.lifna.test` shows on the members page.

## What is in the data

Lifna has eight repositories on the simulated GitHub, grouped by Git organisation (Lifnaio and the fictional client fernhill), a simulated Jira site (projects PIL, CORE and FERN), simulated Lifna Cloud hosting for three of them, and every workflow template. Westbrook Studio has one repository on the simulated GitLab. All client names are fictional.

Twenty-four tasks, listed with links and what each is for in **/demo**. Between them they cover:

- **Planning:** the main multi-repository journey (PIL-431, plan v2 waiting, with a Figma design that has changed since), questions before a plan, a plan review request, a plan changed after approval, an investigation, and an archived investigation.
- **Building and checks:** a build that failed and can be tried again, checks that still fail after Pilot's automatic fixes (PIL-412, where the next plan needs approval first), and a failed check left for a person to fix with **Fix with Pilot**.
- **Review and testing:** changes requested in code review, merge conflicts, a tester at work (FERN-71), a failed test, a retest after a new commit, testing after merging, and a pull request ready to merge.
- **Finished work:** a merged task, and a pull request closed without merging.
- **Access:** a restricted review across repositories, a private repository, and a second team on GitLab.
- **Security:** an update started from a Dependabot alert.
- **Monitoring:** a finding with a plan waiting, and a merged fix that hasn't been confirmed yet.

**Monitoring** and **Testing** (`docs/monitoring.md`) are always on in a demonstration, with six simulated websites, findings of every kind, and suites, browser journeys, runs and regressions. Between them the websites show every state a check can be in. Actions change only this team's simulated data: a task or investigation started from a finding is an ordinary simulated task, a ticket is made in the simulated Jira, and running a journey records a made-up result. Owners and admins see Business; Jordan and Priya show what other people see.

Usage and spend shows made-up token counts and says so. No AI provider is called.

### Doing things

Everything a person does starts the same work Pilot would do, simulated:

- Approve a plan and Pilot writes the change file by file, opens draft pull requests on the simulated GitHub, waits for CI, and reports the result. A failure starts Pilot's automatic fix, up to the workflow's limit.
- Pull request links open a simulated GitHub page where you can mark it ready, approve or request changes, merge, close, or re-run the checks (with or without a failure). Merging a multi-repository task's last pull request finishes the task.
- Any Figma frame link can be pasted into a message or added in Task details; each opens the same sample design. Links to Figma itself go nowhere real.
- Ticket links open the simulated Jira, where you can move or assign tickets.
- Preview links open a placeholder for the preview site.

### Setting up from nothing

Blake, Alex and Jamie can finish setting up without any real service. Simulated GitHub offers the `northfield` organisation (`storefront`, `design-kit`) and simulated GitLab offers `handbook`. Each step returns to Overview until the first task has started. To repeat it with a new account, turn registration on and sign up with any `@demo.lifna.test` address.

## Resetting

Only by hand, from the preview's **Commands** tab:

```bash
php artisan lifna:demo:reset --force
```

It deletes everything in the preview's database and seeds it again. It refuses in production, on a forbidden host, with demo mode off, and whenever the database has an account that isn't a test account. Deleting and recreating the preview does the same. It is never run automatically.

## Changing the demonstration password

After changing `PILOT_DEMO_PASSWORD`, redeploy, then run by hand from the **Commands** tab:

```bash
php artisan lifna:demo:passwords --force
```

It sets every test account's password to the new secret and changes nothing else. It has the same refusals as a reset and never prints the password.

## When something goes wrong

| Message | Cause | Fix |
| --- | --- | --- |
| `No database is configured: DB_CONNECTION is not set` | The preview has no database attached, so Laravel would use its default SQLite file | Attach a database to the preview, redeploy, run the command again |
| `Database file at path [.../database/database.sqlite] does not exist` (from a version before this check) | Same as above | Same as above |
| `The database has N account(s) that are not test accounts` | The preview shares a real database | Give the preview its own database. Never share the target's |
| `APP_ENV is production` | The preview copied the target's variables | Set `APP_ENV=preview` on the preview |

## Limitations

- Simulated work runs after the response in the web process. A long chain (a multi-repository change followed by several failed-check fixes) takes up to a minute or two of one PHP worker.
- The task page shows background progress as it polls; Task details catch up when the page is reloaded.
- Chat screenshots need the preview bucket; without it they are lost on the next deployment.
- Lifna Cloud's own demo data lives in lifna-core and isn't part of this.
