<?php

namespace App\Services\AI;

use Anthropic\Core\Exceptions\APIException;
use App\Enums\PlanDetail;
use App\Models\AiCredential;
use App\Models\Organisation;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Validation\ValidationException;

class AiCredentialService
{
    public function __construct(
        private readonly AnthropicKeyVerifier $verifier,
        private readonly AuditLogger $audit,
    ) {}

    public function saveAnthropicKey(Organisation $organisation, User $actor, #[\SensitiveParameter] string $apiKey): AiCredential
    {
        try {
            $valid = $this->verifier->isValid($apiKey);
        } catch (APIException) {
            throw ValidationException::withMessages(['api_key' => 'Anthropic could not be reached to check the key. Please try again.']);
        }

        if (! $valid) {
            throw ValidationException::withMessages(['api_key' => 'Anthropic rejected that key. Check it was copied in full and is active.']);
        }

        $credential = $organisation->aiCredentials()->updateOrCreate(
            ['provider' => AiCredential::ANTHROPIC],
            [
                'api_key' => $apiKey,
                'key_hint' => substr($apiKey, -4),
                'verified_at' => now(),
                'created_by' => $actor->id,
            ],
        );

        // Only the last four characters are recorded, so the audit trail can tell keys apart without holding one.
        $this->audit->record($organisation, $actor, 'ai.credential.saved', $credential, [
            'provider' => AiCredential::ANTHROPIC,
            'key_hint' => $credential->key_hint,
        ]);

        return $credential;
    }

    public function setChatModel(AiCredential $credential, User $actor, string $model): void
    {
        $from = $credential->chatModel();
        $credential->update(['chat_model' => $model]);

        $this->audit->record($credential->organisation, $actor, 'ai.chat_model.changed', $credential, ['from' => $from, 'to' => $model]);
    }

    public function setPlanDetail(Organisation $organisation, User $actor, PlanDetail $detail): void
    {
        $from = $organisation->planDetail();
        $organisation->update(['plan_detail' => $detail->value]);

        $this->audit->record($organisation, $actor, 'ai.plan_detail.changed', $organisation, ['from' => $from->value, 'to' => $detail->value]);
    }

    public function setTaskTokenLimit(Organisation $organisation, User $actor, ?int $limit): void
    {
        $from = $organisation->task_token_limit;
        $organisation->update(['task_token_limit' => $limit]);

        $this->audit->record($organisation, $actor, 'ai.task_token_limit.changed', $organisation, ['from' => $from, 'to' => $limit]);
    }

    public function remove(AiCredential $credential, User $actor): void
    {
        $credential->delete();

        $this->audit->record($credential->organisation, $actor, 'ai.credential.removed', $credential, [
            'provider' => $credential->provider,
            'key_hint' => $credential->key_hint,
        ]);
    }
}
