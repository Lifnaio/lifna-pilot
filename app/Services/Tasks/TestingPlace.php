<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Services\Hosting\HostingEnvironment;
use App\Services\Hosting\PreviewFinder;

/**
 * Where a tester can try a change. A preview is only offered when the hosting platform says it is up and its last
 * deploy worked; otherwise the tester is told why there isn't one and which branches to run instead, so Pilot never
 * asks anyone to test on a site that isn't there.
 */
class TestingPlace
{
    public function __construct(private readonly PreviewFinder $previews) {}

    /**
     * @return array{title: string, url: ?string, note: ?string, branches: list<array{repository: string, branch: string, url: ?string}>}
     */
    public function for(Task $task): array
    {
        if ($task->status === Task::STATUS_MERGED) {
            return [
                'title' => 'Test the merged change',
                'url' => null,
                'note' => 'Test it on the site your team deploys '.($task->repository?->pullRequestBase() ?? 'the main branch').' to, once this change is live there.',
                'branches' => [],
            ];
        }

        $preview = $this->previews->for($task);
        $problem = $this->problem($preview);
        $legs = $task->legs();
        $branches = $legs->filter(fn (Task $leg) => $leg->branch !== null && $leg->repository !== null)
            // The preview runs the main repository, so with one up only the others still need running by hand.
            ->reject(fn (Task $leg) => $problem === null && ($leg->leg === null || $leg->leg->primary))
            ->map(fn (Task $leg) => ['repository' => $leg->repository->full_name, 'branch' => $leg->branch, 'url' => $leg->pull_request_url ?? $leg->repository->branchUrl($leg->branch)])
            ->values()->all();

        if ($problem !== null) {
            return ['title' => 'Test this change', 'url' => null, 'note' => $problem.' '.($branches === [] ? 'Test it wherever your team runs this change.' : 'Run the change from its branch instead, then record what you found.'), 'branches' => $branches];
        }

        return [
            'title' => 'Test it on the preview',
            'url' => $preview['environment']->url,
            'note' => trim(($preview['environment']->passwordProtected ? "The preview is password protected: the sign-in details are in {$preview['provider']}. " : '')
                .($branches === [] ? '' : "It runs {$task->repository->full_name}. The other repositories on this task have branches of their own.")) ?: null,
            'branches' => $branches,
        ];
    }

    /** Why the preview can't be tested on, or null when it can. */
    private function problem(array $preview): ?string
    {
        $provider = $preview['provider'];
        $environment = $preview['environment'];

        return match (true) {
            $preview['state'] === PreviewFinder::NOT_LINKED => 'This repository has no preview site linked.',
            $preview['state'] === PreviewFinder::NOT_CONNECTED => "{$provider} isn't connected any more, so Pilot can't find a preview.",
            $preview['state'] === PreviewFinder::UNAVAILABLE => "Pilot couldn't reach {$provider} just now, so it can't say whether the preview is up.",
            $environment === null => "{$provider} has no preview for this change yet.",
            $environment->status === HostingEnvironment::STATUS_BUILDING => "{$provider} is still deploying the preview. Its link appears here once it is ready.",
            $environment->status === HostingEnvironment::STATUS_PAUSED => "The preview is paused in {$provider}. Start it there, or test without it.",
            $preview['waiting_for'] !== null, $environment->status !== HostingEnvironment::STATUS_ACTIVE, blank($environment->url) => "{$provider} hasn't built a preview for this change.",
            $environment->lastDeploySucceeded === false => "The preview's last deploy failed, so it may not have this change.",
            default => null,
        };
    }
}
