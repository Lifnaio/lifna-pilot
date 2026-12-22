<?php

namespace App\Services\Demo\Simulated;

use App\Services\AI\AnthropicKeyVerifier;

/**
 * Checks a key in a demonstration environment without calling Anthropic; the key is never used (decision A56).
 * One shaped like a real key is refused, so nobody leaves theirs here, and the refusal can be tried.
 */
class DemoAnthropicKeyVerifier extends AnthropicKeyVerifier
{
    public function __construct() {}

    public function isValid(#[\SensitiveParameter] string $apiKey): bool
    {
        return trim($apiKey) !== '' && ! str_starts_with(trim($apiKey), 'sk-ant-api');
    }
}
