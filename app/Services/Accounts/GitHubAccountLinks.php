<?php

namespace App\Services\Accounts;

use App\Models\User;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Support\Facades\DB;

/**
 * Links a Pilot user to the GitHub account they proved they own through OAuth.
 * Linking identifies the person only: it never signs anyone in, and what they see is still GitHub's answer about them.
 */
class GitHubAccountLinks
{
    public function __construct(private readonly AccountAudit $audit, private readonly RepositoryAccess $access) {}

    /** @throws GitHubAccountTaken when another Pilot user already linked that GitHub account */
    public function link(User $user, int $githubUserId, string $login): void
    {
        DB::transaction(function () use ($user, $githubUserId, $login) {
            $taken = User::where('github_user_id', $githubUserId)->whereKeyNot($user->id)->lockForUpdate()->exists();

            if ($taken) {
                throw new GitHubAccountTaken;
            }

            $previous = $user->github_user_id;

            $user->forceFill([
                'github_user_id' => $githubUserId,
                'github_username' => $login,
                'github_linked_at' => now(),
            ])->save();

            if ($previous !== $githubUserId) {
                $this->audit->record($user, 'account.github_linked', ['github_login' => $login, 'github_user_id' => $githubUserId]);
            }
        });

        // Outside the transaction: this asks GitHub, once per repository.
        $this->access->identifiedOnGitHub($user);
    }

    public function unlink(User $user): void
    {
        if (! $user->hasLinkedGitHub()) {
            return;
        }

        $login = $user->github_username;

        $user->forceFill([
            'github_user_id' => null,
            'github_username' => null,
            'github_linked_at' => null,
        ])->save();

        $this->audit->record($user, 'account.github_unlinked', ['github_login' => $login]);
    }
}
