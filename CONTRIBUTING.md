# Contributing to Lifna Pilot

Thanks for helping. Pilot is at an early stage, so check the [roadmap](docs/roadmap.md) to see what exists and what is planned.

[AGENTS.md](AGENTS.md) holds the boundaries and engineering rules for everyone, people and coding agents alike. Read it before you change anything.

## Report a security problem privately

Don't open a public issue, pull request or discussion for a vulnerability. Use the private **Report a vulnerability** button on the [Security tab](https://github.com/Lifnaio/lifna-pilot/security/advisories/new), as described in [SECURITY.md](SECURITY.md).

## Before you start

- Search the existing issues first.
- For a bug or a new feature, open an issue with the bug or feature form, so the change can be agreed before you build it.
- Check [docs/decisions.md](docs/decisions.md). If your change depends on an open decision, raise it in the issue instead of choosing.

## Set up

With [DDEV](https://ddev.com/):

```bash
ddev start
ddev composer install
ddev artisan key:generate
ddev artisan migrate
ddev npm ci
ddev npm run build
```

Without DDEV you need PHP 8.3+, Composer and Node.js 22 (the version CI and DDEV use):

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm ci
npm run build
```

`.env.example` uses SQLite: the first `php artisan migrate` offers to create `database/database.sqlite`, so answer yes. `npm run build` downloads the Inter and JetBrains Mono fonts from Bunny Fonts, so it needs network access.

## Run the tests

CI runs these on every pull request. Run them before you push:

```bash
./vendor/bin/pest          # with DDEV, use the command below
npm test                   # the scripts in tests/js/
npm run build && npm run test:browser   # tests/browser/, in Chromium at four window sizes (once: npx playwright install chromium)
./vendor/bin/pint --test   # code style; ./vendor/bin/pint fixes it
composer audit
npm audit --audit-level=high
```

With DDEV, don't run `ddev artisan test` on its own. DDEV points Pilot at your development database, and the tests would empty it. Name the in-memory database instead:

```bash
ddev exec DB_CONNECTION=sqlite DB_DATABASE=:memory: ./vendor/bin/pest
```

Outside DDEV, Pest uses an in-memory SQLite database by default (`phpunit.xml`). CI also runs Pest against MySQL 8. To do the same locally, create an empty database, because the tests wipe it, and point Pest at it with your own credentials. CI uses these:

```bash
DB_CONNECTION=mysql DB_DATABASE=pilot DB_HOST=127.0.0.1 DB_USERNAME=root DB_PASSWORD=root ./vendor/bin/pest
```

## What a pull request needs

- One focused change, linked to its issue. Keep to the requested scope, with no unrelated refactors.
- Pest tests in `tests/Feature/` for every behaviour change. A new tenant-owned model also needs a cross-tenant test.
- Business logic in `app/Services/`. Controllers and Livewire components validate, authorise, delegate and render.
- A one-line reason in the description for each new dependency.
- No secrets in code, logs, test fixtures or screenshots.
- No runtime calls to third-party CDNs. Fonts and icons are bundled at build time.
- Comments that explain why, not what.
- Passing CI: `npm run build`, `npm test`, `npm run test:browser`, Pint, `composer audit`, `npm audit` and Pest on SQLite and MySQL.
