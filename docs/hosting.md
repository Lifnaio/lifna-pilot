# Hosting Lifna-managed Pilot

Status: control plane decided (A11). Worker backend open (D9).

This page is about the hosted service Lifna runs. Self-hosted installs choose their own infrastructure, so nothing here may become a requirement of the open-source app: no Laravel Cloud- or Bunny-specific code outside an adapter.

## Principle

Lifna runs the application, not servers. Server setup, patching and kernel-level isolation are bought from providers.

## Recommended stack

| Layer | Lifna-managed | Self-hosted default |
| --- | --- | --- |
| Application | Laravel 13, PHP 8.3+, Blade + Livewire 4, `lifnaio/lifna-ui` (Tailwind 3) | Same |
| Web hosting | Laravel Cloud (London) | Any PHP host, DDEV locally |
| Database | Laravel Cloud MySQL 8 | MySQL 8 |
| Cache and locks | Laravel Cloud Valkey (Redis-compatible) | Redis/Valkey, or database driver |
| Queues | Laravel queue on Valkey, Cloud worker cluster | Redis or database queue + `queue:work` under a supervisor |
| Real-time | Laravel Reverb (managed on Cloud), polling fallback | Polling by default, Reverb optional |
| File storage (attachments, archived logs) | S3-compatible: Laravel Cloud object storage or Bunny Storage | Any S3-compatible store or local disk |
| CDN | Bunny CDN | Optional |
| Email | Resend (already used by Lifna) | Any SMTP |
| Execution sandbox | Managed sandbox service; see ranking below | Pilot worker running jobs in gVisor (`runsc`) containers |
| AI | Provider adapters: OpenAI-compatible (OpenAI, Ollama, vLLM, future Lifna inference) and Anthropic; calls proxied through the control plane | Same, often Ollama only |
| Git | GitHub App (per-repo, 1-hour tokens) | GitHub App or fine-grained PAT |
| CI | GitHub Actions: Pint, `composer audit`, Pest on SQLite and MySQL | Same |

Laravel Cloud cannot run untrusted code itself: no root, no Docker, no custom runtime. That is why workers live elsewhere. The worker protocol is pull-based and over HTTPS, so the two can sit with different providers.

## Managed sandbox ranking (December 2026)

| Provider | Isolation | Egress allowlist set from outside | Secrets kept out of the sandbox | UK/EU region | Company | Verdict |
| --- | --- | --- | --- | --- | --- | --- |
| Vercel Sandbox | microVM | Yes: deny-all or domain allowlist, changeable at runtime | Yes: credential brokering injects tokens at the firewall | London, Frankfurt, Dublin, Paris, Stockholm | US | **Best fit today** |
| Daytona | Not stated | Yes: domain allowlist (up to 100) or block-all | Outbound proxy only | Not confirmed | US | Good second |
| E2B | microVM | Yes: allow/deny rules | No | Managed service not in EU; self-host or bring your own cloud | US | Good if self-hosted on our own cloud |
| Bunny Sandbox | gVisor | **No** (gateway planned) | No | Yes, many | EU | Revisit when the gateway ships; 20-app limit |
| Vallic Cloud | Podman, no root Docker | **No**: egress is all-or-nothing (`egress: internet`) | No | EU (Croatia-based) | EU | **Ruled out** (owner confirmed, 12 Dec 2026) |

Vercel's credential brokering matters most: the per-job GitHub token and model access can be injected at the network edge, so even code that fully compromises the sandbox never sees a credential. Its SDKs are TypeScript and Python, so Pilot needs a thin HTTP client or a tiny sidecar; check that before committing.

## Requirements for any worker provider

Use this list to evaluate any host.

1. **Strong isolation for hostile code**: microVM (Firecracker, Kata, Cloud Hypervisor) or gVisor. Plain shared-kernel containers are not enough.
2. **Egress control set from outside the sandbox**: deny by default, allow named hosts (git host, package registries, Pilot's control plane).
3. **Credentials kept out of the sandbox**, or at least per-sandbox environment variables that never appear in logs.
4. **API** to create a sandbox from an image, run a command with a timeout, read output, copy files and delete. Callable from PHP over HTTP.
5. **Lifecycle**: per-job sandboxes created in seconds, deleted on demand, with a hard maximum lifetime as a backstop.
6. **Concurrency**: at least 50 simultaneous sandboxes to start, raisable.
7. **Resources per sandbox**: 2–4 vCPU, 4–8 GB RAM, 10–20 GB disk; enough for `composer install` and a test suite.
8. **Data handling**: storage wiped on delete, region pinning (UK or EU), a DPA, no use of customer data for anything else.
9. **Isolation between customers' sandboxes** on the network.
10. **Price**: per-second or per-minute billing, nothing charged while idle.

## Bunny Sandbox: what fits

- Isolation is gVisor, the same mechanism Pilot recommends for self-hosted workers, so one isolation model is tested.
- EU company, EU and UK regions (London, Frankfurt, Amsterdam and others), and the sandbox CLI takes a region.
- Per-second billing: about $0.02 per CPU core-hour and $0.005 per GB-hour of memory. Nothing to pay while idle.
- Up to 8 CPUs and 32 GiB per instance, 10 GiB workspace.
- A sandbox lives until it is deleted, so Pilot controls the lifecycle and must delete it on success, failure, cancellation and lease expiry.
- Magic Containers has a public OpenAPI spec, so Pilot can drive it from PHP without the JavaScript SDK.

## Bunny Sandbox: checks before committing (D9)

| # | Check | Why it matters | Current answer from public docs |
| --- | --- | --- | --- |
| B1 | Per-sandbox egress allowlist (git host, package registries, control plane only) | Threat model T4 and T6: limits exfiltration of customer code by prompt-injected or malicious code. Controls set inside the sandbox don't count, because untrusted code runs as root there | **Not available.** Only SMTP ports are blocked. A "built-in gateway" is described as planned |
| B2 | Concurrency limit | Each sandbox is a Magic Containers app; standard accounts allow 20 apps | **20 per account.** Needs a raised limit or sandboxes exempted |
| B3 | Data deletion and retention after delete, including the `/workplace` volume and logs | Customer code must not outlive the job | Not documented |
| B4 | Region pinning so code stays in the chosen region | Data residency claims | Region flag exists on create; pinning guarantee not documented |
| B5 | API for create, exec with timeout, file copy, delete | Needed by the worker adapter | Exists (CLI and OpenAPI); directory copy not supported, so use git clone inside the sandbox |
| B6 | Network isolation between sandboxes of different customers | Cross-tenant attacks | Containers use isolated VXLAN networks; confirm sandboxes cannot reach each other |
| B7 | DPA and sub-processor terms covering customer source code | Agencies will ask | Not checked |

B1 and B2 are blockers. Questions for Bunny support:

1. Can outbound traffic from a sandbox be restricted to an allowlist of hostnames or IPs, set from outside the sandbox? If not, when is the gateway expected?
2. Can the 20-application limit be raised for sandbox use, and to what?
3. What happens to the `/workplace` volume, logs and snapshots when a sandbox is deleted, and how soon?
4. Is a sandbox guaranteed to stay in the region it was created in?

## Fallback

If B1 or B2 can't be met, use another managed microVM sandbox service with egress controls (for example E2B), behind the same worker adapter. Until then, development continues against the self-hosted gVisor worker, which every install needs anyway.
