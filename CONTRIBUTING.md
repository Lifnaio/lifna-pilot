# Contributing to Lifna Pilot

Thank you for your interest in contributing. Please read [AGENTS.md](AGENTS.md) for project boundaries and engineering rules, and check [docs/decisions.md](docs/decisions.md) if your change touches an open design decision.

## Security reports

Do **not** open a public issue, pull request, or discussion for security vulnerabilities. Report them privately through GitHub's **Report a vulnerability** button on the [Security tab](https://github.com/Lifnaio/lifna-pilot/security/advisories/new). See [SECURITY.md](SECURITY.md) for details.

## Local setup

### With DDEV

```bash
ddev start
ddev composer install
ddev artisan migrate
ddev artisan test
```

### Without DDEV

You need PHP 8.3+, Composer, and Node.js (`^20.19.0 || >=22.12.0`; CI uses Node 22).

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate
npm ci && npm run build
```

## Running tests and checks

CI (`.github/workflows/tests.yml`) runs these checks against both SQLite (`:memory:`) and MySQL 8:

```bash
./vendor/bin/pest          # PHP test suite (Pest)
npm test                   # JavaScript tests in tests/js/
./vendor/bin/pint --test   # Code style check (Laravel Pint)
composer audit             # PHP dependency audit
npm audit --audit-level=high
```

## What a pull request needs

- **Keep changes small and focused.** Only implement the requested scope; avoid unrelated refactors.
- **Follow existing patterns.** Business logic belongs in `app/Services/`, and authorisation should reuse `app/Policies/`. See [AGENTS.md](AGENTS.md) for the code map and tenant isolation rules.
- **Include tests.** Add Pest tests in `tests/Feature/` for behaviour changes (and cross-tenant tests for new tenant-owned models).
- **Respect security boundaries.** Record security-relevant actions with `AuditLogger::record()`, keep secrets encrypted at rest, never add telemetry, and do not load third-party CDN assets at runtime.
- **Justify new dependencies.** Include a one-line justification in the PR description for any added dependency.
- **Check CI.** Ensure Pint, Pest (SQLite and MySQL), `npm test`, `composer audit`, and `npm audit --audit-level=high` pass.
- **Human review.** Do not expect automatic merging or deployment; pull requests are reviewed and merged by maintainers.

## Licence

By contributing, you agree that your contributions will be licensed under the Apache License 2.0. See [LICENSE](LICENSE) and [NOTICE](NOTICE).
