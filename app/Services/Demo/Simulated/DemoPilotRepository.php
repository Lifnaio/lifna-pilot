<?php

namespace App\Services\Demo\Simulated;

use App\Services\Demo\DemoStore;
use App\Services\Feedback\PilotRepository;
use App\Services\GitHub\GitHubApp;

/** Pilot's own repository, simulated for demonstration environments (decision A56), so votes and requests can be tried. */
class DemoPilotRepository extends PilotRepository
{
    public function __construct(GitHubApp $github, private readonly DemoStore $store)
    {
        parent::__construct($github);
    }

    public function features(): ?array
    {
        return [...array_reverse($this->store->get('pilot-features', [])), ...array_map(fn (array $feature) => [
            'number' => $feature[0], 'title' => $feature[1], 'summary' => $feature[2], 'url' => $this->issueUrl($feature[0]),
        ], [
            [907, 'Sign in with a passkey', 'Sign in with your fingerprint, face or device PIN instead of a password and a code.'],
            [905, 'Sign in with GitLab', 'People whose code is on GitLab can use that account to sign in, as they can with GitHub.'],
            [904, 'Add a preview address by hand', 'For a site Pilot can\'t find a preview for, paste its address on the pull request.'],
            [902, 'Pick up issues from self-managed GitLab', 'Connect a GitLab site your organisation runs itself, as well as gitlab.com.'],
        ])];
    }

    public function releases(): ?array
    {
        $release = fn (string $tag, string $date, string $notes) => [
            'tag' => $tag, 'notes' => $notes, 'url' => 'https://github.com/'.$this->name().'/releases/tag/'.$tag, 'published_at' => $date, 'commit' => null,
        ];

        return [
            $release('v0.2.0', '2026-12-22T10:00:00Z', "## Changes\n\n- Vote on features and ask for new ones\n- Choose a plan or try Team for 14 days\n- Edit a workflow one question at a time"),
            $release('v0.1.0', '2026-12-15T10:00:00Z', "## Changes\n\n- The first numbered release of Pilot"),
        ];
    }

    public function canCreateIssues(): bool
    {
        return true;
    }

    public function createFeature(string $title, string $body): array
    {
        $added = $this->store->get('pilot-features', []);
        $number = 910 + count($added);
        $this->store->put('pilot-features', [...$added, ['number' => $number, 'title' => $title, 'summary' => $body, 'url' => $this->issueUrl($number)]]);

        return ['number' => $number, 'url' => $this->issueUrl($number)];
    }

    public function issueExists(int $number): bool
    {
        return collect($this->features())->contains('number', $number);
    }

    private function issueUrl(int $number): string
    {
        return 'https://github.com/'.$this->name().'/issues/'.$number;
    }
}
