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
}
