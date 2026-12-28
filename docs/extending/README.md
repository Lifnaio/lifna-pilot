# Extending Pilot

Pilot talks to other services through small interfaces, and each kind of service is a list of classes in `config/pilot.php`. There is no plugin system: a new provider is a pull request to this repository, or a class in your own copy.

| To add | Read | Interface |
| --- | --- | --- |
| A hosting platform, for previews, deploy logs and site watching | [Adding a hosting provider](hosting-provider.md) | `App\Services\Hosting\HostingProvider` |
| A log service, so the agent can search a live site's errors | [Adding a log provider](log-provider.md) | `App\Services\Logs\LogProvider` |

Other extension points in the [architecture guide](../architecture.md#extension-points) are planned, or have no guide yet.

## Before you start

- Open an issue, or comment on one, so the approach is agreed first. [CONTRIBUTING.md](../../CONTRIBUTING.md) has the setup and what a pull request needs.
- Check what the service's credential can do. Pilot only reads, so prefer one that can't change anything. If its tokens can't be limited, say in the provider's guide how to make one that is as limited as possible.
- Work out what data would reach Pilot, and whether any of it could reach the AI provider. If it is a new kind of data, raise it in the issue: [AGENTS.md](../../AGENTS.md) asks for open questions like that to be settled before the code is written.

## Rules for every provider

- **Read only.** Send only requests that read. Where a search needs `POST`, call that one address and nothing else.
- **Pin the address in code.** A constant, not a setting, so nobody can point a team's token at another server. If people have to type the address, as with Lifna, use `App\Services\Hosting\PublicHttp`, which refuses private networks.
- **Refuse redirects** (`withoutRedirecting()`) and set a timeout of 15 seconds or less: someone is usually waiting for the page.
- **Keep the credential in.** It is encrypted when stored. Mark the parameter `#[\SensitiveParameter]`, and never put it in a log, an exception, a URL or a cache key.
- **Turn failures into the interface's own exceptions**, with a short message that has no response body or credential in it. The services that call you turn them into words for people.
- **Treat every answer as untrusted.** Check a value's type before using it, and turn only `https://` addresses into links.
- **Never change a `key()`** once it is released. It is stored on connections and repositories, in columns of 30 characters.
