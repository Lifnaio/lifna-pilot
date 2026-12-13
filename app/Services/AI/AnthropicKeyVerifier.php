<?php

namespace App\Services\AI;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use GuzzleHttp\Client as GuzzleClient;
use Psr\Http\Client\ClientInterface;

/**
 * Checks a key by listing models: it costs no tokens and fails fast on a bad key.
 * The key is only ever sent to Anthropic, never logged.
 */
class AnthropicKeyVerifier
{
    public function __construct(private readonly ?ClientInterface $http = null) {}

    /** @throws APIException when Anthropic can't be reached or errors */
    public function isValid(#[\SensitiveParameter] string $apiKey): bool
    {
        // Pinned so an ANTHROPIC_BASE_URL in the server environment can't redirect customer keys elsewhere.
        $client = new Client(apiKey: $apiKey, baseUrl: 'https://api.anthropic.com', requestOptions: [
            'transporter' => $this->http ?? new GuzzleClient(['timeout' => 10.0]),
            'maxRetries' => 1,
        ]);

        try {
            $client->models->list()->getItems();

            return true;
        } catch (AuthenticationException|PermissionDeniedException) {
            return false;
        }
    }
}
