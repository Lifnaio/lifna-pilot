<?php

namespace App\Services\AI;

use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Why an AI call failed, in words an owner or admin can act on. Only known shapes are described:
 * other exceptions can carry internal paths, SQL or request details, so those stay in the log.
 */
class AnthropicFailure
{
    public static function describe(Throwable $e): ?string
    {
        if ($e instanceof APIConnectionException) {
            return 'Pilot could not reach Anthropic.';
        }

        if ($e instanceof APIStatusException) {
            return Str::limit(trim(implode(' ', array_filter([
                "Anthropic returned {$e->status}".($e->getType() ? " ({$e->getType()})" : '').':',
                rtrim($e->getAPIMessage() ?? 'no reason given', '.').'.',
                $e->getRequestID() ? "Request ID {$e->getRequestID()}." : null,
            ]))), 1000);
        }

        if ($e instanceof QueryException && $missing = self::missingSchema($e)) {
            return "Pilot's database is missing {$missing}. The server operator needs to run the database migrations (php artisan migrate).";
        }

        return null;
    }

    /** The table or column a query needed that isn't there, as in a release whose migrations haven't run. */
    private static function missingSchema(QueryException $e): ?string
    {
        $message = $e->getPrevious()?->getMessage() ?? $e->getMessage();

        // MySQL: "Table 'db.task_helper_runs' doesn't exist", "Unknown column 'x' in 'field list'". SQLite: "no such table: x".
        return match (true) {
            (bool) preg_match("/Table '(?:[\\w-]+\\.)?([\\w-]+)' doesn't exist/", $message, $m),
            (bool) preg_match('/no such table: (?:main\.)?([\w-]+)/', $message, $m) => "the {$m[1]} table",
            (bool) preg_match("/Unknown column '([\\w.-]+)'/", $message, $m),
            (bool) preg_match('/no such column: ([\w.-]+)/', $message, $m) => "the {$m[1]} column",
            default => null,
        };
    }
}
