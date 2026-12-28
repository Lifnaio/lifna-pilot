# Adding a hosting provider

A hosting provider lets a team connect its hosting platform with a token, link repositories to sites on it, and see each task's preview. Read the [rules for every provider](README.md#rules-for-every-provider) first.

## The interfaces

Every provider implements `App\Services\Hosting\HostingProvider`:

| Method | What it does |
| --- | --- |
| `key()` | A short, permanent name, such as `upsun` |
| `name()` | The name people see |
| `verify($credential)` | Checks a token before it is saved. Throws `CredentialRejected` or `HostingUnavailable` |
| `isValidSiteId($siteId)` | Checks a typed ID's shape before any call. It arrives in lower case, with at most 64 characters |
| `site($connection, $siteId)` | The site if this team's token can see it, otherwise `null` |

It then implements only what its platform offers. Pilot looks for these interfaces and leaves the rest out of the page:

| Interface | Adds |
| --- | --- |
| `ProvidesPreviews` | The preview card on a task, from the environment for its branch or pull request |
| `ProvidesDeployments` | **Deploy logs** on that card. Pass each log through `HostingDeployment::tail()`, which masks secrets and keeps the end |
| `ProvidesSiteSignals` | **Watch the live site**: counts and usage only, never log lines, and page paths without query strings |

## Working examples

- `app/Services/Hosting/Vallic/VallicProvider.php` is the one to copy: a plain bearer token, previews and deploy logs, tested in `tests/Feature/VallicHostingTest.php`.
- `app/Services/Hosting/Upsun/UpsunProvider.php` implements everything, including site watching. Its tests are `tests/Feature/HostingTest.php` and `tests/Feature/SiteWatchTest.php`.
- `app/Services/Hosting/Lifna/LifnaProvider.php` connects by signing in rather than with a pasted token, so it has its own controller and card. Follow it only if your platform needs that.

## Steps

### 1. Write the class

This is the smallest useful provider, for an imaginary platform called Acme. Put it in `app/Services/Hosting/Acme/AcmeProvider.php`:

```php
<?php

namespace App\Services\Hosting\Acme;

use App\Models\HostingConnection;
use App\Services\Hosting\CredentialRejected;
use App\Services\Hosting\HostingEnvironment;
use App\Services\Hosting\HostingProvider;
use App\Services\Hosting\HostingSite;
use App\Services\Hosting\HostingUnavailable;
use App\Services\Hosting\ProvidesPreviews;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class AcmeProvider implements HostingProvider, ProvidesPreviews
{
    // Pinned, not configurable, so a changed setting can't send a team's token to another host.
    public const API_URL = 'https://api.acme.example/v1';

    public function key(): string
    {
        return 'acme';
    }

    public function name(): string
    {
        return 'Acme';
    }

    public function isValidSiteId(string $siteId): bool
    {
        return preg_match('/^[a-z0-9-]{1,64}$/', $siteId) === 1;
    }

    public function verify(#[\SensitiveParameter] string $credential): void
    {
        $this->get($credential, '/me');
    }

    public function site(HostingConnection $connection, string $siteId): ?HostingSite
    {
        if (! $this->isValidSiteId($siteId)) {
            return null;
        }

        $site = $this->read($connection, '/sites/'.$siteId);

        return is_string($site['id'] ?? null) ? new HostingSite($site['id'], (string) ($site['name'] ?? $site['id'])) : null;
    }

    public function preview(HostingConnection $connection, string $siteId, ?string $branch, ?int $pullRequest): ?HostingEnvironment
    {
        if ($branch === null || ! $this->isValidSiteId($siteId)) {
            return null;
        }

        $match = collect($this->read($connection, '/sites/'.$siteId.'/environments')['environments'] ?? [])
            ->first(fn ($environment) => is_array($environment) && ($environment['branch'] ?? null) === $branch);

        if (! $match) {
            return null;
        }

        $url = $match['url'] ?? null;

        return new HostingEnvironment(
            id: (string) $match['id'],
            name: $branch,
            status: match ($match['state'] ?? null) {
                'running' => HostingEnvironment::STATUS_ACTIVE,
                'deploying' => HostingEnvironment::STATUS_BUILDING,
                default => HostingEnvironment::STATUS_INACTIVE,
            },
            url: is_string($url) && str_starts_with($url, 'https://') ? $url : null,
        );
    }

    /**
     * A token that stopped working later is an unavailable platform to the rest of Pilot: only verify() reports a rejection.
     *
     * @return array<string, mixed>|null null when the site doesn't exist or this token can't see it
     */
    private function read(HostingConnection $connection, string $path): ?array
    {
        try {
            return $this->get($connection->credential, $path);
        } catch (CredentialRejected) {
            throw new HostingUnavailable('Acme no longer accepts the token.');
        }
    }

    /** @return array<string, mixed>|null */
    private function get(#[\SensitiveParameter] string $credential, string $path): ?array
    {
        try {
            $response = Http::baseUrl(self::API_URL)->withToken($credential)->acceptJson()->withoutRedirecting()->timeout(10)->get($path);
        } catch (ConnectionException) {
            throw new HostingUnavailable('Acme could not be reached.');
        }

        return match (true) {
            in_array($response->status(), [401, 403], true) => throw new CredentialRejected('Acme rejected the token.'),
            $response->status() === 404 => null,
            ! $response->successful() => throw new HostingUnavailable('Acme returned an error ('.$response->status().').'),
            default => (array) $response->json(),
        };
    }
}
```

Some things to know:

- `verify()` may throw `CredentialRejected`. The other methods may only throw `HostingUnavailable`, because pages that show a preview catch nothing else.
- Return the platform's permanent ID from `site()`, even if people typed a name that can change. What you return is what is stored.
- If the platform returns an environment's access password, set `passwordProtected` and drop the password.
- `PreviewFinder` keeps an answer for a minute, so don't add a cache of your own.

### 2. Register it

Add the class to `hosting.providers` in `config/pilot.php`. That is enough for the Hosting settings page, the repository settings and the preview card. There is no migration, route or controller to write.

### 3. Tell people how to use it

- `resources/views/settings/hosting.blade.php`: under the token field, how to create a token that can only read.
- `resources/views/projects/partials/settings/hosting.blade.php`: where to find the site's ID.
- `resources/views/help/guides/previews.blade.php` and the summary in `app/Services/Support/HelpGuides.php`: the in-app guide.
- `resources/views/privacy.blade.php`: that Pilot reads from this platform, and what.
- `docs/acme.md`, like [`docs/vallic.md`](../vallic.md): the token, linking, how previews are matched, and what Pilot sends where.
- `docs/threat-model.md`: add the platform to T24.

The logo comes from lifna-ui's brand list, by `name()`. If the platform isn't in it, add it there rather than here.

If the platform builds a preview for each pull request and can skip drafts, as Upsun does, `PreviewFinder::pullRequestWait()` is where the card explains the wait. It names Upsun today.

## Tests

Put them in `tests/Feature/AcmeHostingTest.php`. Fake every address with `Http::fake()` and call `Http::preventStrayRequests()`, so a test can never reach the real service. `VallicHostingTest.php`, `HostingTest.php` and `SiteWatchTest.php` have examples:

- [ ] An admin saves a token; it is encrypted in the database, and never on the page again
- [ ] A rejected token isn't saved
- [ ] A repository links to a site the token can see, and a malformed ID is refused without any call
- [ ] A task shows the environment for its branch, using only requests that read
- [ ] No environment, an expired token and an unreachable platform each show a clear message, not an error page
- [ ] Only `https://` addresses become links
- [ ] **A team never uses another team's token**, even with the same site ID
- [ ] With deploy logs: only owners, admins and developers can open them, it is audited, and secrets are masked
- [ ] With site watching: the numbers are right, and nothing with a query string or log text is kept
