<?php

namespace App\Services\Repositories;

use App\Models\ProjectRepository;

/** Read access to a linked repository on the forge that hosts it. */
interface GitProvider
{
    public function name(): string;

    /** @return array{paths: list<string>, truncated: bool} */
    public function tree(ProjectRepository $repository, string $ref): array;

    public function readme(ProjectRepository $repository): ?string;

    public function fileContent(ProjectRepository $repository, string $path, string $ref): ?string;

    /**
     * Null when the path doesn't exist or is a file. Size is null where the forge doesn't report it.
     *
     * @return list<array{name: string, type: string, size: ?int}>|null
     */
    public function directory(ProjectRepository $repository, string $path, string $ref): ?array;

    /** @return array{total: int, items: list<array{path: string, fragments: list<string>}>} */
    public function searchCode(ProjectRepository $repository, string $query): array;

    /** The commit a branch points at, or null when the branch doesn't exist. */
    public function branchHead(ProjectRepository $repository, string $branch): ?string;

    /** Whether the host protects a branch, so that Pilot must leave it to people. */
    public function isProtected(ProjectRepository $repository, string $branch): bool;

    /**
     * Any pull request or merge request in the repository, or null when there is none with this number.
     *
     * @return array{number: int, title: string, body: string, author: string, state: string, draft: bool, head_ref: string, head_sha: string, base_ref: string, fork: bool, url: string}|null
     */
    public function pullRequest(ProjectRepository $repository, int $number): ?array;

    /**
     * What a pull request changes. The patch is null where the forge leaves it out, as for binary and very large files.
     *
     * @return list<array{path: string, previous: ?string, status: string, additions: int, deletions: int, patch: ?string}>
     */
    public function pullRequestFiles(ProjectRepository $repository, int $number): array;
}
