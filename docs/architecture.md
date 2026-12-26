# Architecture

Status: agreed. Decision references (D2–D9) point to `docs/decisions.md`.

## Shape

One modular Laravel application (the **control plane**) plus separate **execution workers**. No microservices, no Kubernetes.

```
 Browser (Blade + Livewire)         Lifna Core / Cloud (optional)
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

| Module | Responsibility | First increment |
| --- | --- | --- |
| Tenancy | Organisations, memberships, roles, projects | Done |
| Audit | Append-only audit events | Done |
| Repositories | Git provider connections, repositories per project | Next |
| Tasks | Task records, revisions, lifecycle state, event log | Phase 2 |
| Workflows | Workflow definitions, stages, runs, approvals | Started: team workflows with fixed stages and versions (A24) |
| AI | Providers, models, capabilities, routing policy, usage | Phase 2 |
| Execution | Workers, job leases, sandboxes, logs | Phase 2 |
| Context | Retrieval, redaction, prompt assembly | Phase 2 |
| Hosting | Hosting provider interface, preview environments (Upsun first, Vallic Cloud), generic URL, Lifna | Phase 4 (Upsun previews built early) |
| Monitoring | Findings from every check in one list, and their path to a task. A read model over `site_findings` and `repository_vulnerabilities` for now (`docs/monitoring.md`) | Screens only, behind `PILOT_MONITORING` |
| Testing | Suites, browser journeys, runs and regressions. Tests run in CI or a worker, never here | Screens only, simulated in a demonstration |
| Integrations | GitHub, Jira, Figma (`docs/figma.md`), Lifna Core API | Phases 1–4 |

## Tenancy model

- People who sign up choose a **personal organisation** or a **team** they own; people who join through an invitation only get the team they joined. Agencies are organisations with several members.
- Roles: owner, admin, developer, reviewer, viewer (`app/Enums/OrganisationRole.php`).
- Every tenant-owned row carries `organisation_id` directly (denormalised where needed) so isolation is one indexed `WHERE`, and policies check membership.
- Settings resolve **agency policy → project → agent → user**, with any policy field marked *enforced* at agency level unable to be loosened below it.

## Task lifecycle vs workflow stage

Two separate things, so workflows can be configured without changing the state machine:

- **Task status** (fixed, small): `draft → queued → running → awaiting_human → completed`, plus `blocked`, `paused`, `cancelled`, `failed`. Enforced by an enum with `canTransitionTo()`; every change writes a `task_events` row.
- **Workflow stage** (configurable): the current step of the task's workflow run, e.g. "Plan review". A stage is `automated`, `ai`, `human`, `preview` or `condition`.

Approvals reference `task_revision_id` and, where relevant, a commit SHA or artifact hash. A new revision (changed plan, new commit) marks earlier approvals for that stage `stale`.

## Workflows

A workflow is versioned JSON stored in the database, validated by a schema: an ordered list of stages, each with type, enabled flag, assignee rule, conditions and `on_changes_requested` target stage. Mandatory stages set by agency policy (e.g. human code review) cannot be disabled by a project. Runs pin the workflow version they started with.

The first increment (A24) stores each version's options as JSON in `workflow_versions`, read through `WorkflowSettings`; a task records the version it started with in `tasks.workflow_version_id`. Plan review and merge are not options at all, so no stored workflow can turn them off.

## AI providers and runtimes

- `ModelProvider` interface: `chat()`, `capabilities()` (context window, tool calling, streaming, JSON mode), `estimateCost()`. Adapters: OpenAI-compatible (covers OpenAI, Ollama, vLLM, LM Studio and the future Lifna-managed service), Anthropic.
- `AgentRuntime` interface: runs inside the worker sandbox and does the edit loop (D4).
- Routing policy is evaluated in the control plane before any job is leased: `local_only`, `approved_cloud_only`, `local_preferred_cloud_with_approval`, `local_preferred_cloud_auto`. A job leased under `local_only` carries no cloud credentials at all, so a fallback cannot happen by accident.
- Capability checks fail closed: a model without tool calling is never offered for implementation stages.

## Execution workers

- **Pull-based**: workers poll `POST /api/worker/v1/leases` with a worker token. No inbound connections to workers, so they can sit on private networks.
- Registration produces a hashed, revocable worker token, scoped to one organisation or to a shared pool.
- A lease contains: task revision, repo URL, a **per-job, per-repository, short-lived git credential**, model routing details, time and resource limits. It expires; heartbeats extend it; an expired lease is reassigned safely because every step is idempotent and keyed by `job_id + step`.
- One task branch has one writer: a DB-level lock on `(repository_id, branch)` prevents conflicting runs, and manual edits bump the revision so an AI run on an older revision cannot push.
- Sandbox mechanism: gVisor for self-hosted workers, a managed microVM sandbox for Lifna-managed workers (D3, D9). In both cases: no host Docker socket, no access to the control-plane database, egress restricted to the git host, package registries and the allowed model endpoints.

## Real-time

The database is authoritative. Livewire components poll a cheap `updated_since` endpoint backed by `task_events`; Laravel Reverb broadcasts can be added to reduce latency, with polling kept as the fallback. A reload always rebuilds state from the database.

## API-first

Every UI action calls the same service as the JSON API (`/api/v1`, Sanctum tokens). Livewire is a client of the services, not a home for logic.

## Extension points

Interfaces with one working reference implementation each, documented in `docs/extending/` as they land: `ModelProvider`, `AgentRuntime`, `GitProvider` (read side: GitHub and GitLab; GitLab merge requests in `PlanImplementer`, see `docs/gitlab.md`), `TaskSource` (GitHub Issues, Jira; Linear and GitLab later), `HostingProvider` with capability interfaces such as `ProvidesPreviews` (Upsun, Vallic Cloud, Lifna Core; a manual URL later), `LogProvider` for searching a live site's logs (Logz.io; hosting platforms' own logs later), workflow stage handlers, test reporters, notification channels. Registered in config; no plugin marketplace.

## Operating models

The same codebase runs standalone, Lifna-managed or integrated. Managed services (inference, workers) plug in as an OpenAI-compatible provider and as registered workers, so self-hosters lose nothing.
