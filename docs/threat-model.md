# Threat model

Status: proposed. "Control" columns describe the design; a control only counts as present once it has a test. Current state is in the last column.

## Assets

Customer source code (often private); git and AI provider credentials; organisation data, tasks, tickets and conversations; the audit trail; the control-plane database and app key; worker hosts; preview environments and any data in them.

## Trust boundaries

1. Browser / API client → control plane (authenticated users, API tokens).
2. Control plane → execution worker (worker token, job lease).
3. Worker sandbox → everything else (untrusted repository code and model-driven tools run here).
4. Control plane / worker → AI providers (data leaves the installation unless local).
5. Control plane ↔ Lifna Core, GitHub, Jira (third-party APIs, webhooks).

## Actors

Outside attacker; malicious or compromised tenant user; malicious repository contents (code, build scripts, dependencies, AGENTS.md, issue text); a compromised or misbehaving model; a compromised worker host; a compromised integration (Core, Jira webhook).

## Threats and controls

| # | Threat | Control | State |
| --- | --- | --- | --- |
| T1 | Cross-tenant read or write through a missing scope | `organisation_id` on every tenant row, `visibleTo()` scopes, policies on every route, cross-tenant tests for each model | Projects, orgs, GitHub installations and project repositories: tested |
| T2 | Privilege escalation inside an organisation (e.g. removing the last owner, reviewer approving own code) | Role matrix in one enum, last-owner guard with row lock, approval rules forbid self-approval when the policy requires it | Role matrix and last-owner guard: tested |
| T3 | Hostile repository code escapes the sandbox (postinstall scripts, test suites, compromised dependencies) | Hardened sandbox (D3), no host Docker socket, read-only base image, non-root, seccomp, CPU/memory/disk/time limits, destroyed after each job | Not built |
| T4 | Sandbox reaches internal services (metadata endpoints, control-plane DB, other workspaces) | Default-deny egress; allow only git host, package registries and permitted model endpoints; separate network per job | Not built |
| T5 | Credential theft from the workspace | Per-job, per-repository, short-lived git tokens (GitHub App installation tokens limited to one repo), injected per command, never written to `.git/config`, revoked at job end; AI keys held by the control plane when a model proxy is used | Not built |
| T6 | Prompt injection via repo files, tickets or issues ("ignore instructions, push to main", "send ~/.ssh to…") | Untrusted content is labelled and never changes policy; tool permissions are fixed by the lease, not by the model; push only to the task branch; no merge or deploy tools exist in the sandbox; network egress limits contain exfiltration | Not built |
| T7 | Data sent to an external provider against policy | Routing decided in the control plane; `local_only` leases carry no cloud credentials or endpoints; tests assert no external call in local-only mode | Not built |
| T8 | Secrets leaked to providers or logs | Secret scanning and redaction before context leaves the sandbox; log redaction; secrets encrypted at rest and never in API responses | Organisation AI keys: encrypted at rest, hidden from serialisation, never re-displayed or flashed to the session, audited by last four characters only, base URL pinned (tested). Redaction: not built |
| T9 | Stale or forged approvals (approve plan A, ship plan B) | Approvals bound to revision ID and commit SHA; new revision marks approvals stale; approvals are audit events | Not built |
| T10 | Duplicate or conflicting runs on one branch | Unique lease per task revision, lock on `(repository, branch)`, idempotent step keys | Not built |
| T11 | Stolen or rogue worker | Hashed revocable worker tokens, scoped to organisation or pool; leases only give the minimum for one job; revocation cancels leases | Not built |
| T12 | Forged Core callbacks or replayed requests | HMAC signatures with timestamp window, nonce/idempotency key store, scoped integration credentials | Contract drafted |
| T13 | Audit tampering | Append-only model (update/delete throw); retention pruning by query job only; later: hash chain or external export | Append-only: tested |
| T14 | Workspace data retained too long | Retention policy per organisation; workspace destroyed on job end; checkout volumes wiped | Not built |
| T15 | Supply chain of Pilot itself | `composer audit` in CI, pinned actions, signed releases (phase 5), Dependabot without auto-merge | `composer audit` in CI |
| T16 | Production impact | Pilot has no production credentials; never merges or deploys by default; production actions go through the host platform's own approval (e.g. Core) | By design |
| T17 | Model generated changes that weaken security | Review stage checks for weakened auth, new dependencies, unrelated files; human code review stage mandatory by default | Not built |
| T18 | Claiming someone else's GitHub installation by forging the `installation_id` in the setup redirect | The id is accepted only if GitHub lists it in `/user/installations` for the user who just authorised via OAuth (state + PKCE) and that user is the personal account or an active admin of the organisation it is installed on; repository ids are re-checked against the installation's live repository list on every add | Tested |
| T19 | Team takeover or unwanted access through members and invitations | Only owners can create, demote or remove owners; a team always keeps one owner; invitation tokens are random, stored only as SHA-256, expire after 7 days, are single-use, replaced when re-sent, and accepted only by an account with the invited email; every change is audited | Tested |
| T20 | Prompt injection through task text, repository files or chat messages | The agent chat cannot run code, change the repository or approve anything. Its only tools read the task's own repository on the default branch (list a directory, find files by path, code search, read a file), through the project's short-lived GitHub installation token or, for GitLab, the linking person's token against that one project's endpoints; code search qualifiers that could reach another repository are stripped, secret-looking files are never read or shown (same rule as T21), and lookups are capped per reply and count towards the reply and task token limits. Repository context and tool results are framed as data in the prompt, and replies are rendered as escaped Markdown with unsafe links removed. Overnight (batch) replies get no tools | Tested |
| T21 | Agent-written changes reaching the repository unreviewed, or touching secrets and CI | Changes start only after a person approves that exact plan version; files are committed to a new `pilot/…` branch and opened as a draft pull request, never merged; the agent may write only the files it listed, never `.env`-style, key or credential files or `.github/workflows/`, and secret-looking files are never read into a prompt | Tested |
| T22 | Imported GitHub issues used to inject instructions, duplicate work or leak across teams | Issue text becomes the task description and is framed as untrusted data like any task text (T20); issues are fetched only through repositories already linked to the project, with the project's own installation token; one task per issue per project (unique index), and Pilot never writes to the issue: the pull request says "Refs #n" so GitHub links it without Issues write access or closing the issue on merge | Tested |
| T23 | Jira tokens leaking, a member seeing tickets beyond their Jira access, or crafted filters rewriting a Jira search | Atlassian OAuth 2.0 with `read:jira-work`, `write:jira-work` and `offline_access`; write access only posts a support-triage comment after a member with approval rights reviews and submits it, as that member, marked internal, audited, and only from the latest unposted draft, or makes the status moves and pull request comments an owner or admin turned on for a linked Jira project, as the member who picked the ticket up, only through Jira's own workflow transitions, never backwards past a later stage's status, and audited whether it succeeds or fails; ticket and model text never chooses a status or a comment's content; state checked on the callback; access and refresh tokens are per person, per team, encrypted at rest and never shown or logged; searches run as the signed-in person, so Jira's permissions apply; a team's site is set only by an owner or admin, and only to a site their own sign-in can open; filters map to fixed JQL clauses, the project key is validated and search text is quoted and escaped; a revoked sign-in unlinks the account; ticket text is untrusted task text (T20) | Tested |
| T24 | A hosting token (Upsun) leaking, being used to change a site, or reaching another team | One token per team, added and removed only by owners and admins, verified with the platform before saving, encrypted at rest, hidden from serialisation, kept out of flashed form input and audited by its last four characters only; Upsun's auth and API addresses are pinned in code; Pilot only sends GET requests; a repository can link only a project its own team's token can see, the project ID is checked against a fixed pattern before it reaches a URL, and preview lookups always use the repository's own team's token; access passwords the platform returns are dropped, and only https preview addresses become links; deploy logs are fetched only when an owner, admin or developer opens them, are cut to their last 300 lines, rendered escaped, and every viewing is audited. Upsun can't scope a token, so the setup guide asks for a Viewer-only machine user (O1). Nothing from the hosting platform is sent to an AI provider yet (O2) | Tested |
| T25 | A GitLab token leaking, reading beyond its owner's access, or Pilot being pointed at another host | Each token is one person's, per team and host, added only by owners and admins on a project they manage, verified with GitLab before saving, encrypted at rest, hidden from serialisation, kept out of flashed form input and audited by its last four characters only; Pilot calls only the hosts the operator lists, over HTTPS, without following redirects; repositories are re-checked against the token's own project list on every add; a token is deleted when its owner leaves the team and is never used for a repository on another team or host or once its owner is no longer a member; the token only reads for now (O5 to O8) | Tested |

## Provider data flows

When a cloud model is used, the prompt (task text, selected file excerpts, diffs, test output) is sent to that provider and is subject to its retention terms. Pilot will show, per organisation, which providers are allowed and what categories of data each stage sends. Pilot never sends data for training and will set provider opt-outs where an API offers them, but cannot guarantee a third party's behaviour. Local-only mode keeps all inference on infrastructure the operator controls.

## Related decisions

Sandbox mechanism (D3, D9), git credentials via a GitHub App (D5) and model calls proxied through the control plane (D7) are decided; see `docs/decisions.md`.
