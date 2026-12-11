# Lifna Core integration API, v1 (draft)

Optional. Pilot works fully without it. This contract lets a Lifna Core or Cloud installation submit authorised tasks to Pilot and receive results, and lets Pilot ask Core for preview environments. Pilot never touches Core's database or hosting servers.

## Connection and authentication

- An organisation admin in Pilot creates a **Core connection**, which yields a connection ID and a shared secret shown once. Core stores them; Pilot stores Core's base URL and its own copy of Core's callback secret (encrypted).
- Every request in either direction is signed:
  - `X-Lifna-Connection: <connection id>`
  - `X-Lifna-Timestamp: <unix seconds>` (rejected if more than 300 s from now)
  - `X-Lifna-Nonce: <random 128-bit>` (rejected if seen in the last 10 minutes)
  - `X-Lifna-Signature: v1=<hex HMAC-SHA256(secret, timestamp + "." + nonce + "." + method + "." + path + "." + sha256(body))>`
- Mutating requests require `Idempotency-Key`. Repeating a key with the same body returns the original response; with a different body returns `409`.
- Each connection has scopes: `tasks:create`, `tasks:read`, `tasks:cancel`, `previews:respond`. Secrets can be rotated (two active during overlap) and revoked.
- Versioned by path (`/api/integrations/v1`). Breaking changes mean `v2`; additive fields may appear at any time.

## Core → Pilot

### `POST /api/integrations/v1/tasks`

```json
{
  "external_id": "core:site:812:finding:4471",
  "project_ref": "pilot-project-slug",
  "type": "security_remediation",
  "title": "Fix CVE-2026-1234 in drupal/core",
  "description": "Composer audit reports …",
  "acceptance_criteria": ["composer audit reports no advisory for drupal/core"],
  "repository": { "provider": "github", "full_name": "acme/site", "base_branch": "main" },
  "repository_access": { "type": "github_app_installation", "installation_id": 123 },
  "workflow_ref": "security-remediation",
  "context": { "site": { "name": "Acme", "drupal_version": "11.2" } },
  "callback_url": "https://core.example/api/pilot/v1/callbacks"
}
```

`201` → `{ "task_id": "tsk_…", "status": "queued", "url": "https://pilot.example/tasks/tsk_…" }`.

Rules: the connection must be mapped to the Pilot organisation owning `project_ref`; `repository` must already belong to that project (Core cannot add repositories); `context` is treated as untrusted text; the organisation's workflow and AI policy apply, Core cannot loosen them.

### `GET /api/integrations/v1/tasks/{task_id}`

Returns status, current stage, PR URL, commit SHA, test summary, preview and timestamps.

### `POST /api/integrations/v1/tasks/{task_id}/cancel`

## Pilot → Core callbacks

`POST {callback_url}` with the same signing scheme and an `event_id` for de-duplication:

```json
{
  "event_id": "evt_…",
  "event": "task.pull_request_opened",
  "task_id": "tsk_…",
  "external_id": "core:site:812:finding:4471",
  "occurred_at": "2026-12-11T12:00:00Z",
  "data": { "pull_request_url": "…", "head_sha": "…", "tests": { "passed": 41, "failed": 0 } }
}
```

Events: `task.accepted`, `task.status_changed`, `task.awaiting_human`, `task.pull_request_opened`, `task.tests_completed`, `task.completed`, `task.failed`, `task.cancelled`, `preview.requested`.

Delivery: retries with exponential backoff for 24 h; any 2xx acknowledges. Callbacks carry no source code.

## Previews through Core

Pilot asks; Core decides and provisions.

- `POST {core}/api/pilot/v1/previews` `{ task_id, repository, branch, commit_sha }` → `202 { preview_id }`
- `GET {core}/api/pilot/v1/previews/{preview_id}` → `{ status, url, commit_sha, health, last_deployed_at, logs_url }`
- `DELETE {core}/api/pilot/v1/previews/{preview_id}`

Core applies its own authorisation, data sanitisation and quotas. Pilot never receives hosting credentials, and production data is never copied without Core's sanitisation policy.

## Disconnecting

Revoking a connection stops new Core tasks and callbacks. Existing tasks stay in Pilot and keep working as standalone tasks.
