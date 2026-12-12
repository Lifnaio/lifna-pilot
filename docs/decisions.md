# Decisions

## Decided

| # | Decision | Why |
| --- | --- | --- |
| A1 | Target repo is `lifnaio/lifna-pilot` | Named as authoritative by the project owner |
| A2 | Laravel 13 (latest), PHP 8.3+ | New app; Laravel 11 security support is ending. Requires `lifna-ui` to accept Laravel 13 |
| A3 | MySQL 8 in DDEV and production; SQLite for fast tests; CI runs both | Matches Lifna's stack |
| A4 | Pest 4 | Matches Lifna's test style |
| A5 | Organisation model: every user gets a personal organisation; agencies are multi-member organisations; five roles | Supports individuals and agencies with one code path |
| A6 | Append-only audit log from day one | Required by §15; cheap to start early, hard to retrofit |
| A7 | No Lifna Core code copied | The Lifna repo is private and this one is public; see D2 |
| A8 | Livewire not installed until the first UI PR | Keep each PR to one concern |
| A9 | Laravel skeleton's GitHub workflows removed (they belong to laravel/laravel and included Dependabot auto-merge) | §10/§24: no automatic merging |
| A10 | Licence: Apache-2.0 (replacing the initial MIT file) | Chosen by the project owner on 12 Dec 2026: permissive, with an explicit patent grant |
| A11 | Lifna-managed Pilot runs managed, not self-operated: control plane on Laravel Cloud (EU/UK region) behind Bunny CDN; workers on a managed sandbox service | Chosen by the project owner on 12 Dec 2026: Lifna runs the app, not servers. Self-hosted installs are unaffected; see `docs/hosting.md` |

## Open: need a human decision

| # | Question | Options | Recommendation |
| --- | --- | --- | --- |
| D2 | **Reusing private Lifna code.** May code from the private Lifna repo be copied into this public repo? | Clean-room only; port named generic pieces (Composer audit parser, GitHub checks normaliser) | Clean-room by default; port only named pieces with approval |
| D3 | **Sandbox for untrusted code.** | Self-hosted: gVisor (`runsc`) under Docker, or plain Docker behind an explicit "trusted workloads" setting. Lifna-managed: a managed sandbox service (A11) | Self-hosted: gVisor by default. Lifna-managed: Bunny Sandbox if it passes D9, otherwise another managed microVM service |
| D9 | **Bunny Sandbox as the Lifna-managed worker backend.** Provisional until Bunny confirms the checks in `docs/hosting.md` | Bunny Sandbox (gVisor, EU, existing vendor); another managed sandbox (e.g. E2B) | Bunny, if it can restrict egress per sandbox and lift the 20-app account limit |
| D4 | **Agent runtime.** | Build a minimal Pilot agent loop; wrap an existing open-source CLI agent (e.g. Aider, OpenHands, OpenCode) inside the sandbox | Define `AgentRuntime`, ship one wrapped open-source agent first (supports Ollama and cloud models), keep a minimal built-in loop as fallback |
| D5 | **GitHub access.** | GitHub App (per-repo installation tokens, 1 h); OAuth app; personal access tokens | GitHub App; fine-grained PAT only for local dev |
| D6 | **Authentication.** | Laravel's own auth (email/password + optional GitHub sign-in); OIDC/SAML for agencies later | Laravel auth now, OIDC in phase 3 |
| D7 | **Model calls from workers.** | Proxy all model calls through the control plane (keys never enter the sandbox, central policy and usage metering); workers call providers directly with short-lived keys | Proxy through the control plane |
| D8 | **Security contact.** | GitHub private vulnerability reporting only; also a security@ address | GitHub private reporting until an address exists |
