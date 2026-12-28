# Architecture

Status: current implementation and agreed target architecture. Decision references (D2–D9, A12 and later amendments) point to `docs/decisions.md`. The module table below describes what exists today; the target execution architecture is not yet shipped.

## Shape

Today, Pilot is one Laravel application with a Blade interface and JavaScript. It reads repository files and, after plan approval, submits file edits through the GitHub or GitLab API. Two follow-ups on its own GitHub pull requests need no new approval, unless the workflow turns them off: a plan that only fixes failed checks is approved automatically, and merge conflicts are resolved (decision A17). It can observe repository CI checks and record human testing, but does not run repository code or tests. Composer lock regeneration is an optional, restricted exception for dependency resolution (decision A40), not repository execution.

The target architecture below adds separate isolated **execution workers** to the control plane. No microservices, no Kubernetes.

```
 Browser (Blade + JavaScript)       Lifna Core / Cloud (optional)
          │                                  │  signed REST, /api/integrations/v1
          ▼                                  ▼
 ┌────────────────────────── Control plane (Laravel) ─────────────────────────┐
 │ HTTP + JSON API → Services → Models (MySQL)       Queue workers (Laravel)  │
 │ Tasks · Workflows · Approvals · Policies · Audit · Integrations · Usage    │
 └──────────────▲──────────────────────────────────────────────────────────────┘
                │ HTTPS, worker token, pull-based job leases
 ┌──────────────┴─────────────── Execution worker(s) ─────────────────────────┐
 │ Lease job → create sandbox → checkout with per-job repo credential         │
 │ → run agent runtime (model calls via control-plane proxy or direct, per    │
 │   policy) → run tests → push branch → stream structured logs → destroy     │
 └─────────────────────────────────────────────────────────────────────────────┘
```

The control plane owns state, permissions, workflows, approvals, scheduling, integrations and audit. Workers own checkouts, agent execution, dependency installs, tests and git operations. The database is the single source of truth; workers hold nothing durable.

## Modules

Each module is a folder of services, models and policies in the one app. Modules talk through services, not each other's tables.

| Module | Responsibility | Current implementation |
| --- | --- | --- |
| Tenancy | Organisations, memberships, roles, projects | Implemented (`app/Models/Organisation.php`, `Membership.php`, `Project.php`) |
| Audit | Append-only audit events | Implemented (`app/Services/AuditLogger.php`) |
| Repositories | Git connections and repository access | GitHub and GitLab connections, settings and access checks (`app/Services/Repositories/`) |
| Tasks | Task records, plans, lifecycle and review | Task creation, ticket pickup, conversation, plan approval, PR/MR follow-up and human testing (`app/Services/Tasks/`) |
| Workflows | Workflow definitions, stages, versions and approvals | Versioned team workflows, repository and task selection, configurable steps and approval requirements (`app/Services/Workflows/`) |
| AI | Credentials, models, usage and routing | Anthropic credentials and model selection, chat and usage reporting (`app/Services/AI/`, `Reports/`); other providers and local-model routing are planned |
| Execution | Implement approved plans, then run code and tests in isolated workers | Repository API edits and PR/MR creation (`PlanImplementer`); isolated workers, leases and local test execution are planned |
| Context | Repository retrieval, redaction and prompt assembly | Repository tools, notes and prompt secret masking (`RepositoryTools`, `RepositoryNotes`, `PromptSecrets`) |
| Hosting | Hosting connections and previews | Registered hosting providers, preview lookup and deployment information (`app/Services/Hosting/`) |
| Monitoring | Findings from every check in one list, and their path to a task. A read model over `site_findings` and `repository_vulnerabilities` for now (`docs/monitoring.md`) | Screens only, behind `PILOT_MONITORING` |
| Testing | Suites, browser journeys, runs and regressions. Tests run in CI or a worker, never here | Screens only, simulated in a demonstration |
| Integrations | Git and ticket providers, design imports | GitHub, GitLab, Jira and Figma services; Lifna Cloud is connected as a hosting provider (`docs/api/lifna-hosting-v1.md`); the Lifna Core integration API is a draft |
| Web interface | Task-first workspace, settings and reports | Blade views and JavaScript (`resources/views/`, `resources/js/`) |

## Tenancy model

- People who sign up choose a **personal organisation** or a **team** they own; people who join through an invitation only get the team they joined. Agencies are organisations with several members.
- Roles: owner, admin, developer, reviewer, viewer (`app/Enums/OrganisationRole.php`).
- Every tenant-owned row carries `organisation_id` directly (denormalised where needed) so isolation is one indexed `WHERE`, and policies check membership.
- Settings resolve **agency policy → project → agent → user**, with any policy field marked *enforced* at agency level unable to be loosened below it.

## Task lifecycle vs workflow stage

Two separate things, so workflows can be configured without changing the state machine. The model below is the target design. The current implementation uses the status constants in `app/Models/Task.php` (planning, plan ready, approved, implementing, PR open, merged or closed, among others) and workflow settings in `app/Services/Workflows/`.

- **Task status** (fixed, small): `draft → queued → running → awaiting_human → completed`, plus `blocked`, `paused`, `cancelled`, `failed`. Enforced by an enum with `canTransitionTo()`; every change writes a `task_events` row.
- **Workflow stage** (configurable): the current step of the task's workflow run, e.g. "Plan review". A stage is `automated`, `ai`, `human`, `preview` or `condition`.

Approvals reference `task_revision_id` and, where relevant, a commit SHA or artifact hash. A new revision (changed plan, new commit) marks earlier approvals for that stage `stale`.

## Workflows

A workflow is versioned JSON stored in the database, validated by a schema: an ordered list of stages, each with type, enabled flag, assignee rule, conditions and `on_changes_requested` target stage. Mandatory stages set by agency policy (e.g. human code review) cannot be disabled by a project. Runs pin the workflow version they started with.

The first increment (A24) stores each version's options as JSON in `workflow_versions`, read through `WorkflowSettings`; a task records the version it started with in `tasks.workflow_version_id`. Plan review and merge are not options at all, so no stored workflow can turn them off.

## AI providers and runtimes

The following is the target provider and worker design. Today `AnthropicChat` sends requests using the team’s Anthropic credential; other providers and worker runtimes are planned.

- `ModelProvider` interface: `chat()`, `capabilities()` (context window, tool calling, streaming, JSON mode), `estimateCost()`. Adapters: OpenAI-compatible (covers OpenAI, Ollama, vLLM, LM Studio and the future Lifna-managed service), Anthropic.
- `AgentRuntime` interface: runs inside the worker sandbox and does the edit loop (D4).
- Routing policy is evaluated in the control plane before any job is leased: `local_only`, `approved_cloud_only`, `local_preferred_cloud_with_approval`, `local_preferred_cloud_auto`. A job leased under `local_only` carries no cloud credentials at all, so a fallback cannot happen by accident.
- Capability checks fail closed: a model without tool calling is never offered for implementation stages.

## Execution workers

The worker architecture is planned. See the current repository-API implementation above.

- **Pull-based**: workers poll `POST /api/worker/v1/leases` with a worker token. No inbound connections to workers, so they can sit on private networks.
- Registration produces a hashed, revocable worker token, scoped to one organisation or to a shared pool.
- A lease contains: task revision, repo URL, a **per-job, per-repository, short-lived git credential**, model routing details, time and resource limits. It expires; heartbeats extend it; an expired lease is reassigned safely because every step is idempotent and keyed by `job_id + step`.
- One task branch has one writer: a DB-level lock on `(repository_id, branch)` prevents conflicting runs, and manual edits bump the revision so an AI run on an older revision cannot push.
- Sandbox mechanism: gVisor for self-hosted workers, a managed microVM sandbox for Lifna-managed workers (D3, D9). In both cases: no host Docker socket, no access to the control-plane database, egress restricted to the git host, package registries and the allowed model endpoints.

## Real-time

The database is authoritative. The current task chat polls for updates using JavaScript (`resources/js/task-chat.js`). A reload rebuilds state from the database. Event-cursor polling and Laravel Reverb broadcasts are possible later optimisations.

## API-first

The target is for every UI action to use the same service as a JSON API (`/api/v1`, Sanctum tokens). Today the Blade interface calls HTTP controllers which delegate business logic to services; the general API is planned.

## Extension points

[Extending Pilot](extending/README.md) has guides to adding a hosting provider and a log provider; other guides follow as their interfaces settle. Existing or planned interfaces: `ModelProvider`, `AgentRuntime`, `GitProvider` (read side: GitHub and GitLab; GitLab merge requests in `PlanImplementer`, see `docs/gitlab.md`), `TaskSource` (GitHub Issues, Jira; Linear and GitLab later), `HostingProvider` with capability interfaces such as `ProvidesPreviews` (Upsun, Vallic Cloud, Lifna Core; a manual URL later), `LogProvider` for searching a live site's logs (Logz.io; hosting platforms' own logs later), workflow stage handlers, test reporters, notification channels. Registered in config; no plugin marketplace.

## Operating models

The same codebase runs standalone, Lifna-managed or integrated. Managed services (inference, workers) plug in as an OpenAI-compatible provider and as registered workers, so self-hosters lose nothing.
