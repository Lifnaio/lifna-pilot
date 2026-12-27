<?php

namespace App\Services\Feedback;

use App\Services\GitHub\GitHubApp;
use Closure;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pilot's own GitHub repository: its releases, and the feature issues people vote on. GitHub is only called when the
 * operator names a repository. The answers are kept for a while, and the last good ones are shown when GitHub fails.
 */
class PilotRepository
{
    private const FRESH_SECONDS = 600;

    private const RETRY_SECONDS = 60;

    private const PER_PAGE = 100;

    private const MAX_PAGES = 5;

    public function __construct(private readonly GitHubApp $github) {}

    public function isConfigured(): bool
    {
        return preg_match('#^[\w.-]+/[\w.-]+$#', $this->name()) === 1;
    }

    public function name(): string
    {
        return (string) config('pilot.feedback.repository');
    }

    /**
     * Open issues with the feature label, newest first. Null when GitHub has never answered.
     *
     * @return list<array{number: int, title: string, summary: string, url: string}>|null
     */
    public function features(): ?array
    {
        return $this->remember('features', function () {
            $issues = [];

            for ($page = 1; $page <= self::MAX_PAGES; $page++) {
                $batch = $this->get('/issues', ['state' => 'open', 'labels' => $this->label(), 'per_page' => self::PER_PAGE, 'page' => $page]);
                $issues = [...$issues, ...$batch];

                if (count($batch) < self::PER_PAGE) {
                    break;
                }
            }

            return collect($issues)
                // GitHub lists pull requests as issues too.
                ->reject(fn (array $issue) => isset($issue['pull_request']))
                ->map(fn (array $issue) => [
                    'number' => (int) $issue['number'],
                    'title' => (string) $issue['title'],
                    'summary' => $this->summary((string) ($issue['body'] ?? '')),
                    'url' => (string) $issue['html_url'],
                ])->values()->all();
        });
    }

    /**
     * Published releases, newest first, each with the commit its tag points at. Null when GitHub has never answered.
     *
     * @return list<array{tag: string, notes: string, url: string, published_at: string, commit: ?string}>|null
     */
    public function releases(): ?array
    {
        return $this->remember('releases', function () {
            $commits = collect($this->get('/tags', ['per_page' => self::PER_PAGE]))->pluck('commit.sha', 'name');

            return collect($this->get('/releases', ['per_page' => 30]))
                ->reject(fn (array $release) => $release['draft'] ?? false)
                ->map(fn (array $release) => [
                    'tag' => (string) $release['tag_name'],
                    'notes' => Str::limit((string) ($release['body'] ?? ''), 20000),
                    'url' => (string) $release['html_url'],
                    'published_at' => (string) $release['published_at'],
                    'commit' => $commits[$release['tag_name']] ?? null,
                ])->values()->all();
        });
    }

    /** The releases as last read, without asking GitHub. */
    public function keptReleases(): ?array
    {
        return Cache::get($this->key('releases'))['value'] ?? null;
    }

    /** Whether the GitHub App is installed on the repository, which creating an issue needs. */
    public function canCreateIssues(): bool
    {
        return $this->installation() !== null;
    }

    /** @return array{number: int, url: string} */
    public function createFeature(string $title, string $body): array
    {
        $issue = $this->github->createIssue((int) $this->installation(), $this->name(), $title, $body, [$this->label()]);
        Cache::forget($this->key('features'));

        return $issue;
    }

    /** The open or closed issue with this number, or null when there is none. Pull requests don't count. */
    public function issueExists(int $number): bool
    {
        $response = $this->client()->get("/issues/{$number}");

        if (in_array($response->status(), [404, 410], true)) {
            return false;
        }

        return ! isset($response->throw()->json()['pull_request']);
    }

    /** The issue's first paragraph as plain text. The rest is written for developers, and is a click away on GitHub. */
    private function summary(string $body): string
    {
        $html = Str::markdown($body, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $text = preg_match('#<p>(.*?)</p>#s', $html, $match) ? html_entity_decode(strip_tags($match[1]), ENT_QUOTES) : '';

        return Str::limit(Str::squish($text), 400);
    }

    private function label(): string
    {
        return (string) config('pilot.feedback.label');
    }

    /** @param  array<string, mixed>  $query */
    private function get(string $path, array $query): array
    {
        return $this->client()->get($path, $query)->throw()->json();
    }

    private function client(): PendingRequest
    {
        $client = Http::baseUrl(rtrim((string) config('services.github.api_url'), '/').'/repos/'.$this->name())
            ->acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->timeout(8);

        // A public repository can be read without the App, only with a lower hourly limit.
        $installation = $this->installation();

        return $installation ? $client->withToken($this->github->installationToken($installation)) : $client;
    }

    private function installation(): ?int
    {
        return once(fn () => $this->github->isConfigured() ? $this->github->repositoryInstallation($this->name()) : null);
    }

    private function remember(string $what, Closure $fetch): ?array
    {
        $kept = Cache::get($this->key($what));

        if ($kept && $kept['until'] > now()->getTimestamp()) {
            return $kept['value'];
        }

        try {
            $entry = ['value' => $fetch(), 'until' => now()->getTimestamp() + self::FRESH_SECONDS];
        } catch (Throwable $e) {
            Log::warning('Pilot could not read its own GitHub repository', ['what' => $what, 'error' => $e::class.': '.$e->getMessage()]);
            $entry = ['value' => $kept['value'] ?? null, 'until' => now()->getTimestamp() + self::RETRY_SECONDS];
        }

        Cache::forever($this->key($what), $entry);

        return $entry['value'];
    }

    private function key(string $what): string
    {
        return 'pilot-repository:'.$what.':'.sha1(strtolower($this->name()).'|'.$this->label());
    }
}
