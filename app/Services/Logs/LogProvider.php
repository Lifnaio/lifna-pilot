<?php

namespace App\Services\Logs;

use App\Models\LogConnection;

/**
 * A log search service a team can connect, read-only. Register implementations in config/pilot.php
 * under logs.providers; Logz.io is the first, and hosting platforms' own logs can follow.
 */
interface LogProvider
{
    public function key(): string;

    public function name(): string;

    /** @return array<string, string> region codes the service runs in, with their names */
    public function regions(): array;

    /**
     * @throws LogCredentialRejected
     * @throws LogsUnavailable
     */
    public function verify(string $region, #[\SensitiveParameter] string $credential): void;

    /**
     * The newest entries matching both filters (written by an owner or admin) and the optional free
     * text, which can only ever narrow the filters. Messages come back as stored: redact before use.
     *
     * @return list<LogEntry>
     *
     * @throws LogCredentialRejected
     * @throws LogQueryRejected
     * @throws LogsUnavailable
     */
    public function search(LogConnection $connection, string $scope, ?string $errors, ?string $text, int $hours, int $limit): array;
}
