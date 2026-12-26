<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's Figma sign-in, used in every team they are in, so Pilot opens only designs that they can open. */
#[Fillable(['user_id', 'figma_user_id', 'name', 'access_token', 'refresh_token', 'expires_at', 'paused_until'])]
#[Hidden(['access_token', 'refresh_token'])]
class FigmaConnection extends Model
{
    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'refresh_token' => 'encrypted',
            'expires_at' => 'datetime',
            'paused_until' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isPaused(): bool
    {
        return $this->paused_until?->isFuture() ?? false;
    }
}
