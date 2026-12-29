<?php

namespace App\Services\Tasks;

use App\Models\Task;
use App\Services\AI\AnthropicFailure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Why a build stopped on something Pilot didn't expect, for owners and admins. An exception of any other kind can
 * carry internal paths or request details, so only its type is given and where the operator finds the rest.
 */
class BuildFailure
{
    public static function describe(Throwable $e, Task $task): string
    {
        return AnthropicFailure::describe($e) ?? match (true) {
            $e instanceof RequestException => self::refused($e),
            $e instanceof ConnectionException => 'Pilot could not reach a service the build needs, such as GitHub or GitLab, or waited too long for its answer.',
            $e instanceof UnreadableAnswer => "Claude's answer was not in the form Pilot needs (stop reason: {$e->stopReason}), so nothing was pushed in this step.",
            default => 'Something went wrong inside Pilot ('.class_basename($e)."). The server log has the details, under \"Plan implementation failed\" for task {$task->id}.",
        };
    }

    private static function refused(RequestException $e): string
    {
        $host = $e->response->effectiveUri()?->getHost() ?: 'The server';
        $message = $e->response->json('message');

        return "{$host} returned {$e->response->status()}: ".(is_string($message) && $message !== '' ? Str::limit(rtrim($message, '.'), 500) : 'no reason given').'.';
    }
}
