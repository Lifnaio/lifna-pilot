# UI plan

Status: proposed. Desktop first. Blade + Livewire, styled with Lifna's shared design system, [`lifnaio/lifna-ui`](https://github.com/Lifnaio/lifna-ui).

## Design system

`lifnaio/lifna-ui` already provides the Lifna look: tokens (primary `#6d28d9`, canvas `#f7f8fa`, white surfaces, Inter, 12 px card radius), a Tailwind 3 preset, and Blade components `<x-lifna::button>`, `card`, `badge`, `status-dot`, `alert`, `page-header`, `empty-state`, `input`, `label`, `field-error`, `confirm-modal`, `toast`, `usage-meter`.

Pilot uses these as they are. Prerequisites in `lifna-ui`, raised as separate PRs there:

1. Widen its `illuminate/*` constraint to include `^13.0`.
2. Tag a release (README refers to `v0.1.0`; no tag exists yet).

Components Pilot needs that are generic enough to add to `lifna-ui` rather than Pilot: `tabs`, `stepper` (workflow stages), `avatar`, `diff-stat`. Pilot-only components (task conversation, log stream, diff viewer) live in Pilot.

Icons: Iconify (`lucide:*`), as in Lifna. No hosting navigation (sites, backups, domains) appears anywhere in Pilot.

### lifna-ui audit (21 Dec 2026, now on v0.4.2)

Every screen is built from `lifna-ui` v0.4.2, the log viewer included: layout and navigation, page headers, cards, tables, tabs, form controls
(input, select, textarea, checkbox, toggle, combobox, search), buttons, links, badges, status dots, alerts, empty
states, steps, composer, activity summary, message and settings rows. Raw `<select>` and `<textarea>` elements and the
local logo wrapper were replaced with the shared components. What stays in Pilot, and why:

| Component | Why it is local |
| --- | --- |
| `task.decision` | The approved neutral decision card: colour only in its badge. `lifna-ui`'s `approval-panel` tints its border by tone, which the approved design rules out. Candidate for `lifna-ui` once the neutral rule is adopted there. |
| `task.details-card` | The compact Task details card (title row, verdict, divider) from the approved design; `card` has larger padding and no verdict slot. Candidate for `lifna-ui`. |
| `task.message` | Wraps `lifna-ui`'s message pattern with Pilot's avatar rules (photo, Pilot tile, phone heading line). |
| `sidebar.task` | One row of the task sidebar with Pilot's state, ticket and shared markers. |
| `avatar` | Photo over two initials; `lifna-ui` has no avatar yet (proposed). |
| `settings-page` | Pilot's You/Team settings navigation around `page-header`. |
| `plan-limit`, `form-errors`, `favicon`, `two-factor-code-input` | Pilot behaviour (plan limits, error focus, icons, 2FA code entry); the sign-in redesign proposes `code-input` for `lifna-ui`. |

Remaining raw controls: a few checkboxes inside settings forms whose label layout `x-lifna::checkbox` doesn't match yet.

## Navigation

Left sidebar, Lifna pattern: Dashboard · My tasks · All tasks · Projects · Workflows · Agents · Integrations · Settings. Organisation switcher at the top of the sidebar. Primary action "New task" (purple) in the page header.

## Screens

### Dashboard
Sections in this order, each a card with at most 5 rows and a "View all" link: **Needs my attention** (approvals assigned to me, clarification requests, failed tasks I own), Awaiting approval, In testing (with an "Open preview" button), Active, Blocked, Recently completed. Then Connected integrations and Recent activity. No charts.

### Task workspace
Two columns. Left (main): header with title, status badge, current stage and **the required human action as a prominent button group** (Approve plan / Request changes / Pause / Cancel). Tabs: Overview, Plan, Changes, Tests, Preview, Activity.
Right (fixed, ~380 px): conversation with the agent, execution progress (stage stepper), and live log tail.

- **Plan**: rendered plan, revision selector, approve / amend / ask for clarification.
- **Changes**: changed files, unified and side-by-side diff, "Request simplification", and (phase 3) Monaco editing with revision lock indicator.
- **Tests**: automated results separate from manual testing instructions.
- **Preview**: URL, status, source commit, health, last deploy, testing instructions, record feedback, approve acceptance.

### Workflow wizard
A workflow opens on a read-only summary of its published version: the rules, what happens to tickets in each Jira project, and an example from start to finish. Edit workflow opens the steps. One question per step (Plan, Build, Pull request, Testing, Security scan), then Jira tickets as a step of its own when Jira projects are connected, then Check and publish. Each stage in the summary links to its own step, and a changed step can go straight to the check: what happens to every task in the four states, what changed since the published version, and the fixed parts people always do. Wide screens list every step with its answer and open any of them; phones show progress and Skip to the end. A workflow that stops at the plan leaves out the questions about pull requests, testing and scans.

### Jira settings
One page for the connection, the connected projects (searchable, each with the repository and workflow it ends up with) and, folded, the routing rules. Each project opens on its own page and is saved on its own. Repository defaults only links there.

### Tickets
One list from every connected source. The status filter keeps the statuses every source has apart from Jira's own, which are listed once by name however many projects share them; choosing a Jira project leaves only its statuses. Whether a ticket already has a task is decided by its source and reference. An open task with no ticket and a similar title is only pointed out before pickup.

### Radar
One page: open alerts by severity, the list of vulnerable packages worst first with one action each, then when each repository was last scanned. A clean result is claimed only when every scan worked.

### Projects, Agents, Integrations, Settings
Standard Lifna list + detail pages built from `card`, `page-header`, `badge` and `empty-state`.

## Real-time

Livewire polling (`wire:poll.3s`, visible-only) over a `task_events` cursor; Reverb broadcasting later as an optimisation. Reload restores state from the database.

## Verification

Each UI PR includes before/after screenshots at 1440 px and a Pest browser or feature test for the primary action.
