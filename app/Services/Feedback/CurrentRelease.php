<?php

namespace App\Services\Feedback;

use Closure;

/** Which release this installation runs: the version the operator set, or the release made from the commit it was built from. */
class CurrentRelease
{
    public function __construct(private readonly PilotRepository $repository) {}

    /** The release's tag, such as v0.2.0, or null when it can't be told. May ask GitHub, so only for pages about releases. */
    public function tag(): ?string
    {
        return $this->from(fn () => $this->repository->releases());
    }

    /** The same, but only from what is already kept: for the menu on every page, which must never wait for GitHub. */
    public function keptTag(): ?string
    {
        return $this->from(fn () => $this->repository->keptReleases());
    }

    /** Whether the releases could be read. Without them, a missing tag doesn't mean the build isn't a release. */
    public function checked(): bool
    {
        return $this->repository->isConfigured() && $this->repository->releases() !== null;
    }

    /** The commit in the short form GitHub shows. */
    public function shortCommit(): ?string
    {
        return config('app.commit') ? substr((string) config('app.commit'), 0, 7) : null;
    }

    /**
     * Published releases, newest first. "0.2.0" and "v0.2.0" are the same release.
     *
     * @return list<array{tag: string, notes: string, url: string, published_at: string, commit: ?string, current: bool}>
     */
    public function history(int $limit = 5): array
    {
        if (! $this->repository->isConfigured()) {
            return [];
        }

        $tag = $this->tag();

        return collect($this->repository->releases())
            ->map(fn (array $release) => [...$release, 'current' => $tag !== null && ltrim($release['tag'], 'v') === ltrim($tag, 'v')])
            // An older release that is still running must not drop off the end of the list.
            ->filter(fn (array $release, int $index) => $index < $limit || $release['current'])
            ->values()->all();
    }

    /** @param Closure(): ?array $releases */
    private function from(Closure $releases): ?string
    {
        if (filled(config('app.version'))) {
            return (string) config('app.version');
        }

        $commit = config('app.commit');

        return $commit && $this->repository->isConfigured() ? collect($releases())->firstWhere('commit', $commit)['tag'] ?? null : null;
    }
}
