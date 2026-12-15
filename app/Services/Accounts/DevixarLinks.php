<?php

namespace App\Services\Accounts;

use App\Models\ProjectRepository;
use App\Models\User;

/**
 * Links that open a repository in Devixar, the desktop editor, from the folder a person keeps their
 * checkouts in. The folder is theirs alone and only ever goes into a link in their own browser.
 */
class DevixarLinks
{
    /**
     * Devixar opens only local absolute paths, and refuses network paths because Windows would hand
     * the server the person's credentials; the same shapes are refused here so a saved folder works.
     */
    public function isValidFolder(string $folder): bool
    {
        if (str_starts_with($folder, '//') || str_starts_with($folder, '\\\\') || preg_match('/[\x00-\x1f]/', $folder)) {
            return false;
        }

        if (! str_starts_with($folder, '/') && preg_match('/^[A-Za-z]:[\\\\\/]/', $folder) !== 1) {
            return false;
        }

        return ! in_array('..', preg_split('/[\\\\\/]/', $folder), true);
    }

    /** Where the repository's checkout should be: the folder, then the repository's own name. */
    public function path(User $user, ProjectRepository $repository): ?string
    {
        $folder = $user->devixar_folder;

        if (! $folder || ! $this->isValidFolder($folder)) {
            return null;
        }

        $name = basename(str_replace('\\', '/', $repository->full_name));
        $separator = str_contains($folder, '\\') && ! str_contains($folder, '/') ? '\\' : '/';

        return rtrim($folder, '\\/').$separator.$name;
    }

    public function url(User $user, ProjectRepository $repository): ?string
    {
        $path = $this->path($user, $repository);

        return $path === null ? null : 'devixar://open?file='.rawurlencode($path);
    }
}
