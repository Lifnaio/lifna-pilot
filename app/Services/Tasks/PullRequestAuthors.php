<?php

namespace App\Services\Tasks;

use App\Models\ProjectRepository;
use App\Services\GitHub\GitHubApp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Decides whose pull request reviews and comments reach the agent: only people who can change
 * the repository, never bots (Pilot's own comments included).
 */
class PullRequestAuthors
{
    private const TRUSTED_ASSOCIATIONS = ['OWNER', 'MEMBER', 'COLLABORATOR'];

    private const WRITE_PERMISSIONS = ['admin', 'maintain', 'write'];

    public function __construct(private readonly GitHubApp $github) {}

    /**
     * GitHub reports members whose organisation membership is private as CONTRIBUTOR or NONE, so
     * anyone not already shown as an owner, member or collaborator is checked against their actual
     * access (cached for a few minutes).
     *
     * @param  array<string, mixed>  $author  a review or comment
     */
    public function trusted(array $author, ProjectRepository $repository): bool
    {
        $login = (string) data_get($author, 'user.login', '');

        if (data_get($author, 'user.type') === 'Bot' || $login === '') {
            return false;
        }

        if (in_array($author['author_association'] ?? null, self::TRUSTED_ASSOCIATIONS, true)) {
            return true;
        }

        $permission = Cache::remember('pilot:gh-permission:'.$repository->id.':'.strtolower($login), now()->addMinutes(10), function () use ($repository, $login) {
            try {
                return $this->github->collaboratorPermission((int) $repository->installation->installation_id, $repository->full_name, $login) ?? 'none';
            } catch (Throwable $e) {
                Log::info('Could not read repository access', ['repository_id' => $repository->id, 'error' => $e->getMessage()]);

                return 'none';
            }
        });

        return in_array($permission, self::WRITE_PERMISSIONS, true);
    }
}
