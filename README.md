# Lifna Pilot

Open-source, self-hostable AI development workflow platform. Pilot takes a development request, understands the project, implements a small change in an isolated workspace, tests it and hands a pull request to humans for review, with approvals at every stage you choose.

**Status: early foundation.** Sign-in, organisations, projects, roles and the audit log exist. Tasks, AI providers, execution workers and the UI are on the [roadmap](docs/roadmap.md).

## Principles

- Human oversight: nothing is merged or deployed automatically by default.
- Provider independence: cloud models, local models (Ollama, OpenAI-compatible) or Lifna-managed inference.
- Security and privacy first: isolated workers, scoped credentials, local-only mode, no telemetry.
- Small, maintainable pull requests.
- Works on its own. Lifna Core and Cloud integration is optional.

## Run it locally

```bash
ddev start
ddev composer install
ddev artisan key:generate
ddev artisan migrate
ddev artisan test
```

Or with PHP 8.3+ and Composer: `composer install`, copy `.env.example` to `.env`, `php artisan key:generate`, `php artisan migrate`, `./vendor/bin/pest`.

## Documentation

- [AGENTS.md](AGENTS.md): objectives, boundaries and engineering rules (for people and coding agents)
- [Architecture](docs/architecture.md)
- [Threat model](docs/threat-model.md)
- [Roadmap](docs/roadmap.md)
- [Lifna Core integration API (draft)](docs/api/core-integration-v1.md)
- [UI plan](docs/ui-plan.md)
- [Decisions](docs/decisions.md)
- [Hosting Lifna-managed Pilot](docs/hosting.md)
- [Deploying to Laravel Cloud](docs/deploy-laravel-cloud.md)
- [Releasing](docs/releasing.md)

## Security

Please report vulnerabilities privately through GitHub's "Report a vulnerability" on this repository, not in public issues. See [SECURITY.md](SECURITY.md).

## Licence

Apache License 2.0. See [LICENSE](LICENSE) and [NOTICE](NOTICE).
