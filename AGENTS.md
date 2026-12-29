# Lifna Pilot: guide for coding agents

Read this before changing anything. `docs/architecture.md` has the detail.

## What Pilot is

An open-source, self-hostable platform that takes a development request (manual, GitHub issue, Jira ticket or API), gathers the relevant project context, plans and implements a change in an isolated workspace, tests it, and guides it to a pull request under human control.

It is **not** a chatbot and **not** an IDE. It is part of the Lifna ecosystem but must run with no Lifna Core, Lite or Cloud installation and no Lifna account.

## Boundaries (non-negotiable)

- **Humans decide.** Never merge a pull request or deploy anything automatically by default. Never publish a release, push a `v*` tag or run the Deploy workflow of this repository: only the release manager does (`docs/releasing.md`). Approvals belong to a specific task revision or commit; material changes invalidate them.
- **No Core coupling.** Never read Lifna Core's database or import its code. Integrations go through the versioned, authenticated API in `docs/api/`.
- **The web app never runs untrusted code.** Repository code, dependency installs, tests and AI agents run in execution workers, never in the Laravel process and never with the host Docker socket, the primary database or master credentials.
- **Untrusted input stays untrusted.** Repository files, tickets, issues and model output cannot grant permissions or override policy.
- **Local-only means local-only.** When an organisation's AI policy forbids external providers, nothing is sent to one, including on fallback or error paths.
- **Agency policy wins** over user, project and agent preferences.
- **No telemetry** or outbound connections beyond services the operator configured.

## Engineering principles

- Smallest correct change. Implement only the requested scope; no unrelated refactors.
- Follow existing patterns before inventing new ones. No speculative abstractions: add an interface when there is a second implementation or a documented extension point.
- Business logic lives in `app/Services/`. Controllers and Livewire components validate, authorise, delegate and render.
- Tenant isolation: every tenant-owned query goes through an organisation boundary (`Project::visibleTo()`, policies). Add a cross-tenant test for every new tenant-owned model.
- Record security-relevant actions with `AuditLogger::record()`. Audit events are append-only.
- Secrets are encrypted at rest (`encrypted` cast) and never logged, returned by APIs, or sent to AI providers.
- Every behaviour change ships with Pest tests in `tests/Feature/`.
- Comments explain *why*, not *what*.
- New dependencies need a one-line justification in the PR.
- No runtime calls to third-party CDNs: fonts and icons are bundled at build time.

## Commands

With DDEV:

```bash
ddev start
ddev composer install
ddev artisan key:generate
ddev artisan migrate
ddev exec DB_CONNECTION=sqlite DB_DATABASE=:memory: ./vendor/bin/pest
```

Don't run `ddev artisan test` on its own: DDEV points Pilot at your development database, and the tests would empty it.

Without DDEV (PHP 8.3+, Composer):

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate
./vendor/bin/pest
npm test
npm run build && npm run test:browser
./vendor/bin/pint
```

CI runs Pint, `composer audit`, `npm test` (the conversation's scripts, in `tests/js/`), Pest against SQLite and MySQL 8, and `npm run test:browser` (Playwright, in `tests/browser/`, against a demo Pilot it seeds itself, so every integration is simulated).

## Code map

| Path | What |
| --- | --- |
| `app/Enums/OrganisationRole.php` | Roles and what each may do |
| `app/Models/Organisation.php`, `Membership.php`, `Project.php` | Tenancy |
| `app/Models/AuditEvent.php`, `app/Services/AuditLogger.php` | Append-only audit trail |
| `app/Actions/Fortify/`, `app/Providers/FortifyServiceProvider.php` | Sign-up (creates a personal organisation), password reset, auth views |
| `resources/views/components/layouts/` | `guest` and `app` layouts, built from `<x-lifna::…>` components |
| `app/Services/Admin/`, `app/Console/Commands/SuperAdminCommand.php` | Super admin area across all teams (decision A18) |
| `app/Services/Feedback/` | What's new: the running release, votes on GitHub feature issues, feature requests (`docs/feature-votes.md`) |
| `app/Services/Notifications/` | Push notifications and the number on the app icon (`docs/notifications.md`) |
| `app/Services/Security/` | Vulnerability scans, the tasks and tickets they start, and Radar, which lists them for the whole team |
| `app/Services/` | All business logic |
| `app/Policies/` | Authorisation; reuse, never bypass |
| `docs/` | Architecture, threat model, API contracts, decisions. Planned work is in GitHub Issues (`docs/roadmap.md`) |

## Before you build

Check `docs/decisions.md`. If your change depends on an open decision, stop and raise it instead of choosing.
