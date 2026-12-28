# Adding a log provider

A log provider lets the agent search a live site's error logs while it plans a fix. Read the [rules for every provider](README.md#rules-for-every-provider) first, and take particular care here: what a provider returns can reach the AI provider.

## The interface

A provider implements `App\Services\Logs\LogProvider`:

| Method | What it does |
| --- | --- |
| `key()` | A short, permanent name, such as `logzio` |
| `name()` | The name people see |
| `regions()` | Region codes (at most 8 characters) and their names. A service with one address returns one entry |
| `verify($region, $credential)` | Checks a token before it is saved, with the smallest search there is |
| `search($connection, $scope, $errors, $text, $hours, $limit)` | The newest matching entries, as a list of `LogEntry` |

These exceptions are the only ones to throw:

| Exception | When |
| --- | --- |
| `LogCredentialRejected` | The service refused the token |
| `LogQueryRejected` | It couldn't run the search. The message is shown to the owner or admin who wrote the filter, so keep it short and plain |
| `LogsUnavailable` | Anything else: a timeout, an error, a redirect |

## Who does what

Your class only searches. `App\Services\Logs\LogSearch` calls it and does the rest: it checks that the repository has filters and the task's live server logs switch is on, limits how many searches a reply may make, masks secrets and personal data, groups repeated lines, cuts long ones and records each search in the audit trail. So return messages as they are stored, and don't mask or log them yourself.

What is yours to get right is the **filters**:

- `$scope` says which logs belong to the site, and `$errors` what counts as an error. An owner or admin wrote both.
- `$text` comes from the agent. It must only ever **narrow** the filters. Send it as a separate clause that has to match as well, never joined into the same query string, where an `OR` or a bracket would reach logs outside the scope.
- Ask only for the time, the level and the message. Request headers, user IDs and other fields should never leave the service.

## Working example

`app/Services/Logs/Logzio/LogzioProvider.php`, tested in `tests/Feature/LogSearchTest.php`.

## Steps

### 1. Write the class

This is a complete provider for an imaginary service called Acme Logs, whose API takes a list of filters that must all match. Put it in `app/Services/Logs/Acme/AcmeLogsProvider.php`:

```php
<?php

namespace App\Services\Logs\Acme;

use App\Models\LogConnection;
use App\Services\Logs\LogCredentialRejected;
use App\Services\Logs\LogEntry;
use App\Services\Logs\LogProvider;
use App\Services\Logs\LogQueryRejected;
use App\Services\Logs\LogsUnavailable;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

class AcmeLogsProvider implements LogProvider
{
    // Pinned, not configurable, so a changed setting can't send a team's token to another host.
    public const HOSTS = ['eu' => 'https://eu.logs.acme.example', 'us' => 'https://us.logs.acme.example'];

    public function key(): string
    {
        return 'acme';
    }

    public function name(): string
    {
        return 'Acme Logs';
    }

    public function regions(): array
    {
        return ['eu' => 'Europe', 'us' => 'United States'];
    }

    public function verify(string $region, #[\SensitiveParameter] string $credential): void
    {
        $this->post($region, $credential, ['all' => [], 'limit' => 1]);
    }

    public function search(LogConnection $connection, string $scope, ?string $errors, ?string $text, int $hours, int $limit): array
    {
        // Each filter is its own clause and all must match, so the agent's text can't widen the admin's filters.
        $all = [['query' => $scope]];

        if (filled($errors)) {
            $all[] = ['query' => $errors];
        }

        if (filled($text)) {
            $all[] = ['message_contains' => $text];
        }

        $found = $this->post($connection->region, $connection->credential, [
            'all' => $all,
            'since' => now()->subHours($hours)->toIso8601String(),
            'newest_first' => true,
            'limit' => $limit,
            'fields' => ['time', 'level', 'message'],
        ]);

        return collect($found['entries'] ?? [])
            ->filter(fn ($entry) => is_array($entry) && is_string($entry['message'] ?? null) && trim($entry['message']) !== '')
            ->map(fn (array $entry) => new LogEntry($this->time($entry['time'] ?? null), is_string($entry['level'] ?? null) ? mb_substr($entry['level'], 0, 20) : null, $entry['message']))
            ->values()
            ->all();
    }

    private function time(mixed $value): ?CarbonImmutable
    {
        try {
            return is_string($value) ? CarbonImmutable::parse($value) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $search
     * @return array<string, mixed>
     */
    private function post(string $region, #[\SensitiveParameter] string $credential, array $search): array
    {
        $host = self::HOSTS[$region] ?? throw new LogsUnavailable('Unknown Acme Logs region.');

        try {
            $response = Http::baseUrl($host)->withToken($credential)->acceptJson()->withoutRedirecting()->timeout(15)->post('/search', $search);
        } catch (ConnectionException) {
            throw new LogsUnavailable('Acme Logs could not be reached.');
        }

        return match (true) {
            in_array($response->status(), [401, 403], true) => throw new LogCredentialRejected('Acme Logs rejected the token.'),
            $response->status() === 400 => throw new LogQueryRejected(mb_substr((string) $response->json('message'), 0, 200)),
            ! $response->successful() => throw new LogsUnavailable('Acme Logs returned an error ('.$response->status().').'),
            default => (array) $response->json(),
        };
    }
}
```

### 2. Register it

Add the class to `logs.providers` in `config/pilot.php`. That is enough for the Logs settings page, the repository settings and the agent's search tool. There is no migration, route or controller to write.

A repository uses one log provider at a time.

### 3. Check the default error filter

`LogSearch::DEFAULT_ERRORS` fills in **What counts as an error** for every provider, and is written in the Lucene syntax that Logz.io uses. If your service has another syntax, that default would be refused. Say so in the issue: the interface needs a way for each provider to give its own, which it doesn't have while there is only one.

### 4. Tell people how to use it

- `resources/views/settings/logs.blade.php`: under the token field, how to create a token that can only search.
- `resources/views/privacy.blade.php`: that Pilot searches this service, and that masked lines can go to the AI provider.
- [`docs/logs.md`](../logs.md): the token, the filters and what the agent sees.
- `docs/threat-model.md`: add the service to T28.

The logo comes from lifna-ui's brand list, by `name()`. If the service isn't in it, add it there rather than here.

## Tests

Put them in `tests/Feature/AcmeLogsTest.php`. Fake every address with `Http::fake()` and call `Http::preventStrayRequests()`, so a test can never reach the real service. `LogSearchTest.php` has examples:

- [ ] An admin saves a token for a region; it is encrypted in the database, and never on the page again
- [ ] A rejected token or an unknown region isn't saved
- [ ] Filters are saved only after the service accepts them, and a refused one names the field and says why
- [ ] **The agent's text is a separate clause**, tested with text that tries to escape, such as `x OR type:other`
- [ ] Only the time, level and message are asked for
- [ ] Secrets and personal data in a message are masked in what the agent gets
- [ ] A token the service stops accepting comes back to the agent as a message, not a failure
- [ ] **A team never uses another team's token**, and another team's admin can't change a repository's filters
