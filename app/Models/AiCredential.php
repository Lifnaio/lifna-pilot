<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['organisation_id', 'provider', 'api_key', 'key_hint', 'chat_model', 'verified_at', 'created_by'])]
#[Hidden(['api_key'])]
class AiCredential extends Model
{
    public const ANTHROPIC = 'anthropic';

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'verified_at' => 'datetime',
        ];
    }

    public function chatModel(): string
    {
        $models = config('pilot.ai.chat_models');

        return array_key_exists((string) $this->chat_model, $models) ? $this->chat_model : array_key_first($models);
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }
}
