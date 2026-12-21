<?php

namespace App\Services\Demo\Simulated;

use App\Services\AI\AnthropicKeyVerifier;

/** Accepts any key in a demonstration environment without calling Anthropic; the key is never used (decision A56). */
class DemoAnthropicKeyVerifier extends AnthropicKeyVerifier
{
    public function __construct() {}

    public function isValid(#[\SensitiveParameter] string $apiKey): bool
    {
        return trim($apiKey) !== '';
    }
}
