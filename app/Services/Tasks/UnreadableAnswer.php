<?php

namespace App\Services\Tasks;

use RuntimeException;

/** Claude's reply ended without the structured answer a build needs. */
class UnreadableAnswer extends RuntimeException
{
    public function __construct(public readonly string $stopReason)
    {
        parent::__construct("Structured output was not valid JSON (stop reason: {$stopReason}).");
    }
}
