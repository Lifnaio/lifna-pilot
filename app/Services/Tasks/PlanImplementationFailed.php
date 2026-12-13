<?php

namespace App\Services\Tasks;

use RuntimeException;

/**
 * A failure whose message is safe and useful to show in the task chat. The agent's own
 * explanation, when it gave one, is shown beneath it.
 */
class PlanImplementationFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $explanation = null)
    {
        parent::__construct($message);
    }
}
