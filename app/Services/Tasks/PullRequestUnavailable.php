<?php

namespace App\Services\Tasks;

use App\Models\Task;
use RuntimeException;

/** GitHub or GitLab couldn't say where a task's pull request stands, so nothing may be recorded about it. */
class PullRequestUnavailable extends RuntimeException
{
    public function __construct(Task $leg)
    {
        parent::__construct('Pilot couldn\'t read '.self::nameOf($leg).' to check its latest commit, so nothing was recorded. Try again in a moment.');
    }

    public static function nameOf(Task $leg): string
    {
        $gitlab = $leg->repository?->isGitLab() ?? false;

        return ($gitlab ? 'merge request !' : 'pull request #').$leg->pull_request_number.($leg->repository ? " in {$leg->repository->full_name}" : '');
    }
}
