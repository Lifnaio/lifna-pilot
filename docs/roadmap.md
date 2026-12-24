# Roadmap

Each line is meant to be one small, reviewable pull request. Order follows the first milestone: a developer installs Pilot, connects GitHub, submits a task, approves a plan, and receives a tested pull request, with no Lifna services.

## Phase 1: standalone foundation

1. ✅ Laravel 13 app, DDEV, CI (Pint, `composer audit`, Pest on SQLite and MySQL), organisations, roles, projects, tenant isolation tests, append-only audit log, AGENTS.md, architecture docs.
2. ✅ Authentication with Fortify: registration (can be turned off), login with rate limiting, password reset, personal organisation on sign-up, `__Host-` session cookie. (D6.) Sanctum API tokens move to the first API endpoint.
3. ✅ Lifna UI shell: `lifnaio/lifna-ui` with bundled icons and font, sidebar navigation, organisation switcher, projects list, create and view.
4. GitHub connection: GitHub App installation with an OAuth ownership check, repositories per project. (D5.) Installation IDs are public identifiers, so they are stored in plain text; installation tokens are never stored. Webhooks (installation removed, repositories changed) follow in their own PR.

## Phase 2: working AI lifecycle

5. Task model, revisions, lifecycle enum, event log, manual task creation (UI + API).
6. ✅ (part) Organisation Claude API key: verified against Anthropic, encrypted at rest, owner/admin only. Still to do: AI provider registry: OpenAI-compatible adapter (OpenAI, Ollama) and Anthropic adapter; capability checks; organisation routing policy with `local_only` enforcement tests.
7. Worker protocol: registration, leases, heartbeats, cancellation, revocation; a reference worker in the same repo.
8. Sandbox: run a checkout and a test command in the chosen isolation mechanism. (D3.)
9. Planning step: context retrieval with secret redaction, plan generation, plan approval bound to a revision.
10. Implementation step via the chosen agent runtime (D4), test run, branch push, PR creation (draft by default).
11. Real-time task page: polling over `task_events`, logs, test results.

## Phase 3: agency workflows

Configurable workflow definitions and builder, agency/agent policies and limits, parallel tasks, human code review actions, simplification review stage, testing instructions, usage and cost tracking, Jira and GitHub Issues task sources, embedded workspace (file tree, diffs, Monaco editing with revision locks).

## Phase 4: previews and Lifna integration

Preview provider interface, manual URL provider, Lifna Core provider, signed integration API and callbacks (`docs/api/core-integration-v1.md`), security-remediation tasks, end-to-end tests against a Core stub.

## Monitoring and testing

Each step waits for the project owner's approval of the one before (`docs/monitoring.md`).

1. Screens and demonstration, behind `PILOT_MONITORING`. In review.
2. The website record, and findings in one table with history (O20), fed by the checks that already work: vulnerability alerts, site watching.
3. Checks that need no new access: error log groups, site security settings, SEO.
4. The reporting API for queues, scheduled jobs, site search and a team's own figures (O24), then the Drupal module and Laravel package.
5. Browser journeys and regressions, where O21 decides they run.
6. Business figures (O19, O22, O23).

## Phase 5: open-source and commercial readiness

Installation guide, signed releases and update process, contributor guide, external security review, backup and restore, monitoring, more providers.
