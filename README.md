# Lifna Pilot

Open-source, self-hostable AI development workflow platform. Pilot takes a development request, gathers context, helps a team agree a plan, and prepares a pull request for people to review.

**Available today:**

- Teams, roles, repository connections to GitHub and GitLab, and the audit log.
- Tasks started from a description or a GitHub, GitLab or Jira issue, with a conversation, repository context and plan review.
- Anthropic model selection and team credentials, configurable workflows with versioned settings and required human plan approvals.
- File edits from approved plans through the GitHub or GitLab API, with pull requests or merge requests, check results, preview links where configured, and human testing and review. On its own GitHub pull requests, Pilot can also fix failed checks and resolve merge conflicts without a new approval; a workflow can turn either off.
- A task-first web interface for tasks, repositories, workflows, settings and integrations.

**Not yet available:** isolated execution workers, local models and other AI providers. Pilot does not run repository code or tests itself; it can read checks run by the repository's CI and record human testing. See the [roadmap](docs/roadmap.md) for planned work.

## Principles

- Human oversight: nothing is merged or deployed automatically by default.
- Provider independence is a goal: Anthropic today; other cloud and local models (Ollama, OpenAI-compatible) or Lifna-managed inference are planned.
- Security and privacy first: scoped credentials and no telemetry; isolated workers and local-only model execution are planned.
- Small, maintainable pull requests.
- Works on its own. Lifna Core and Cloud integration is optional.

## Run it locally

```bash
ddev start
ddev composer install
ddev artisan key:generate
ddev artisan migrate
ddev exec DB_CONNECTION=sqlite DB_DATABASE=:memory: ./vendor/bin/pest
```

Don't run `ddev artisan test` on its own: DDEV points Pilot at your development database, and the tests would empty it.

Or with PHP 8.3+ and Composer: `composer install`, copy `.env.example` to `.env`, `php artisan key:generate`, `php artisan migrate`, `./vendor/bin/pest`.

To run it on your own server, follow [Installing and updating a self-hosted Pilot](docs/self-hosting.md).

## Documentation

- [AGENTS.md](AGENTS.md): objectives, boundaries and engineering rules (for people and coding agents)
- [Architecture](docs/architecture.md)
- [Extending Pilot](docs/extending/README.md): adding a hosting or log provider
- [Threat model](docs/threat-model.md)
- [Roadmap](docs/roadmap.md)
- [Lifna Core integration API (draft)](docs/api/core-integration-v1.md)
- [UI plan](docs/ui-plan.md)
- [Decisions](docs/decisions.md)
- [Installing and updating a self-hosted Pilot](docs/self-hosting.md)
- [Backing up and restoring](docs/backup-and-restore.md)
- [Hosting Lifna-managed Pilot](docs/hosting.md)
- [Deploying to Laravel Cloud](docs/deploy-laravel-cloud.md)
- [Releasing](docs/releasing.md)

## Security

Please report vulnerabilities privately through GitHub's "Report a vulnerability" on this repository, not in public issues. See [SECURITY.md](SECURITY.md).

## Licence

Apache License 2.0. See [LICENSE](LICENSE) and [NOTICE](NOTICE).
