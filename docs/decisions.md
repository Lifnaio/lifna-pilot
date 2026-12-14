# Decisions

## Decided

| # | Decision | Why |
| --- | --- | --- |
| A1 | Target repo is `lifnaio/lifna-pilot` | Named as authoritative by the project owner |
| A2 | Laravel 13 (latest), PHP 8.3+ | New app; Laravel 11 security support is ending. Requires `lifna-ui` to accept Laravel 13 |
| A3 | MySQL 8 in DDEV and production; SQLite for fast tests; CI runs both | Matches Lifna's stack |
| A4 | Pest 4 | Matches Lifna's test style |
| A5 | Organisation model: everyone who signs up gets a personal organisation; agencies are multi-member organisations; five roles. People who join through an invitation get no personal organisation and land in the team that invited them, and an empty personal organisation is hidden once its owner is in a team. Anyone can still create a team | Supports individuals and agencies with one code path. The invitation change was asked for by the project owner on 14 Dec 2026: invited members are there to work in that team |
| A6 | Append-only audit log from day one | Required by §15; cheap to start early, hard to retrofit |
| A7 | No Lifna Core code copied | The Lifna repo is private and this one is public; see D2 |
| A8 | Livewire not installed until the first UI PR | Keep each PR to one concern |
| A9 | Laravel skeleton's GitHub workflows removed (they belong to laravel/laravel and included Dependabot auto-merge) | §10/§24: no automatic merging |
| A10 | Licence: Apache-2.0 (replacing the initial MIT file) | Chosen by the project owner on 12 Dec 2026: permissive, with an explicit patent grant |
| A11 | Lifna-managed Pilot runs managed, not self-operated: control plane on Laravel Cloud (EU/UK region) behind Bunny CDN; workers on a managed sandbox service | Chosen by the project owner on 12 Dec 2026: Lifna runs the app, not servers. Self-hosted installs are unaffected; see `docs/hosting.md` |
| A12 | Until the sandbox worker lands, an approved plan may be carried out as file edits made through the GitHub API: Claude writes the full contents of the planned files and Pilot commits them to a `pilot/…` branch and opens a draft pull request. No repository code, installs or tests run, and nothing merges. Code changes that need tests wait for the sandbox | Chosen by the project owner on 13 Dec 2026, so docs and config tasks produce pull requests now |
| A13 | Each team sets the least senior role that may approve plans and sign off UAT (owners and admins, plus developers, or everyone except viewers; default everyone except viewers). A new plan supersedes any earlier one, so an approval never carries over to changed content | Requested by the project owner on 13 Dec 2026 for agencies |
| A14 | People can sign in with GitHub, but only into a Pilot account they already linked to GitHub under Your account. Accounts are matched by GitHub's numeric account id, never by email, and GitHub sign-in never creates accounts, so sign-up and invitations keep their own rules. Operators turn it on with `PILOT_GITHUB_SIGN_IN` (off by default). Any future 2FA must apply to it too | Chosen by the project owner on 13 Dec 2026, when the account settings page added GitHub linking. Matching by email would let anyone with a GitHub account using that address take the Pilot account over |
| A15 | Jira ticket attachments are read on demand and never stored. Pilot keeps only each attachment's name, type and size; links in the description stay in the ticket text. While replying live, the agent can open a listed attachment (text, PDF, Word .docx or image, up to 10 MB) with the Atlassian sign-in of the person who picked the ticket up; the file is held in memory for that reply and passed to the AI provider like the ticket text. Only files listed on the task can be opened, and the file's bytes, not its name, decide its type | Chosen by the project owner on 13 Dec 2026. Nothing new to encrypt, retain or delete, and Jira's own permissions still decide who can read each file |
| A16 | Jira status updates and pull request comments run as the person who picked the ticket up (for automatic pickup, the person who turned pickup on), never as the approver or a team-wide account. If that person has left or unlinked Atlassian, nothing is sent and the task says so | Chosen by the project owner on 13 Dec 2026: predictable, works for steps nobody clicks such as a merge, and Jira's own permissions for that person still apply |
| A17 | Pilot follows up on its own open pull requests. Reviews and comments from people with write access, and failed checks on the latest commit, come into the task as untrusted GitHub activity, and the agent answers. A follow-up plan for a review or comment needs approval like any plan (A13). A plan that only answers failed checks is approved automatically, at most three times per pull request, and merge conflicts are resolved automatically once per head commit: Pilot brings the base branch in as a merge commit, with Claude writing the files both sides changed, and leaves renames, deletions, workflow changes and more than ten files to people. Every change is a new commit on the same branch (as in A12); Pilot never force-pushes and never merges | Chosen by the project owner on 13 Dec 2026: approve review follow-ups in the chat, but let Pilot fix failing checks and merge conflicts on its own. Review comments are written outside Pilot's approval rules, so they can't trigger a push by themselves |
| A18 | A super admin can see every team on the installation: teams, people, project and task counts, and estimated AI spend (revenue once billing exists). It is granted and revoked only with `php artisan pilot:super-admin {email} [--revoke]`, never through the web app, and each change is recorded as a platform audit event with no organisation. The area asks for the password again, shows other people a 404, and never shows task chats, plans, code or credentials. Opening a team's page is recorded in that team's audit trail | Chosen by the project owner on 14 Dec 2026. Only people who already control the server can grant it, and it never matches on email at sign-in, which people can change themselves |
| A19 | Owners and admins can mark a developer or reviewer as a plan approver. A plan approver keeps their role and can also approve plans and sign off UAT, even when the team's setting (A13) is more senior than their role. Approvers may approve plans on tasks they started themselves. Viewers can never approve, and making a plan approver a viewer removes their approval. Changes are audited | Chosen by the project owner on 14 Dec 2026, so one developer can both work tasks and approve plans without becoming an admin |
| A20 | People contact support through an in-app form, not a mail link or an outside helpdesk. Each message is saved with the sender's team, recorded on the audit trail and emailed to the operator's `PILOT_SUPPORT_EMAIL`, with the sender as reply-to. The form is hidden until that address is set, so a self-hosted install never sends messages anywhere the operator didn't choose. Nothing in a message is sent to an AI provider | Chosen by the project owner on 14 Dec 2026, so there is a record of every request |

## Decided on 12 Dec 2026

The project owner accepted the recommendations below. The D numbers are kept so references elsewhere stay valid.

| # | Decision |
| --- | --- |
| D2 | Clean-room implementation. Private Lifna code is copied only for pieces the owner names explicitly. |
| D3 | Self-hosted workers run jobs in gVisor (`runsc`) containers by default. Plain Docker only behind an explicit "trusted workloads" setting. Lifna-managed workers use the managed sandbox chosen in D9. |
| D4 | An `AgentRuntime` interface. The first runtime wraps one existing open-source coding agent that supports both Ollama and cloud models; which one is chosen by a short evaluation in roadmap step 10. A minimal built-in loop is the fallback. |
| D5 | GitHub App with per-repository installation tokens. Fine-grained personal access tokens only for local development. |
| D6 | Laravel's own authentication (via Laravel Fortify) now; OIDC/SAML for agencies in phase 3. |
| D7 | All model calls are proxied through the control plane. Provider keys never enter a sandbox. |
| D8 | Security reports through GitHub private vulnerability reporting until a dedicated address exists. |
| D9 | Vercel Sandbox for Lifna-managed workers, behind the worker adapter. Revisit when an EU provider meets the requirements in `docs/hosting.md`. Vallic Cloud was ruled out on 12 Dec 2026 (no egress allowlist, no root containers); Bunny is waiting on its egress gateway. |

## Open

New open questions go here before anything they affect is built.

| # | Question | Recommendation (built this way until the project owner decides) |
| --- | --- | --- |
| O1 | Upsun API tokens can't be scoped: a token has its user's roles. What should a team connect? | A dedicated Upsun machine user with only the Viewer role, on only the projects Pilot should see. Pilot itself only sends GET requests (tested). See `docs/upsun.md` |
| O2 | What hosting data may be sent to Claude? | Nothing yet. People can read deploy logs themselves (requested by the project owner on 13 Dec 2026). Later: environment status and a redacted tail of a failed deploy log, only when the team turns it on, and never for a team whose AI policy is local-only. Runtime and PHP logs need SSH, so they wait for the sandbox worker |
| O3 | The planned `PreviewProvider` becomes a wider `HostingProvider`? | Yes: one interface per platform, with capability interfaces (`ProvidesPreviews` now; deployments, logs, backups and security findings when Lifna Core needs them), so a provider only implements what its platform offers |
| O4 | When do a plan's test steps go to the Jira ticket, and what if a later plan changes them? | When UAT starts by the repository's UAT setting (pull request opened, or merged if UAT happens after merging), once per task, from the latest approved plan with steps. Steps from a follow-up plan approved after that are shown in Pilot but not posted again. Revisit once Pilot has its own UAT sign-off step |
