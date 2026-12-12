# Hosting Lifna-managed Pilot

Status: control plane decided (A11). Worker backend provisional (D9).

This page is about the hosted service Lifna runs. Self-hosted installs choose their own infrastructure, so nothing here may become a requirement of the open-source app: no Laravel Cloud- or Bunny-specific code outside an adapter.

## Principle

Lifna runs the application, not servers. Server setup, patching and kernel-level isolation are bought from providers.

## Layout

| Part | Where | Notes |
| --- | --- | --- |
| Control plane (Laravel web, queue workers, scheduler) | Laravel Cloud, London or Frankfurt region | Managed containers on AWS. Managed MySQL and Reverb available |
| Static assets and edge | Bunny CDN | Lifna already uses Bunny |
| Execution workers | Managed sandbox service (Bunny Sandbox, provisional) | One sandbox per job, destroyed afterwards |
| Model calls | Proxied through the control plane (D7) | AI keys never enter a sandbox |

Laravel Cloud cannot run untrusted code itself: no root, no Docker, no custom runtime. That is why workers live elsewhere. The worker protocol is pull-based and over HTTPS, so the two can sit with different providers.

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
