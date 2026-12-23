<?php

namespace App\Models;

use App\Services\Notifications\PushSettings;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A browser, or an installed copy of Pilot, that someone turned push notifications on in. */
#[Fillable(['user_id', 'name', 'endpoint', 'endpoint_hash', 'public_key', 'auth_token', 'vapid_key', 'stopped_at', 'stopped_because', 'last_used_at'])]
#[Hidden(['endpoint', 'endpoint_hash', 'public_key', 'auth_token'])]
class PushDevice extends Model
{
    /** Its owner signed out there. Signing in again as the same person carries on. */
    public const SIGNED_OUT = 'signed_out';

    /** The push service says the subscription is gone. The browser makes a new one the next time Pilot is opened in it. */
    public const EXPIRED = 'expired';

    protected function casts(): array
    {
        return ['endpoint' => 'encrypted', 'public_key' => 'encrypted', 'auth_token' => 'encrypted', 'stopped_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    /** @param  Builder<PushDevice>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('stopped_at')->where('vapid_key', app(PushSettings::class)->keyId());
    }

    /**
     * Only for the subscription in hand: the browser may have registered a new one, or been signed out of, since this
     * was loaded, and that is what stands.
     */
    public function stop(string $because): void
    {
        static::query()->whereKey($this->id)->where('user_id', $this->user_id)->where('endpoint_hash', $this->endpoint_hash)->whereNull('stopped_at')
            ->update(['stopped_at' => now(), 'stopped_because' => $because]);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<PushDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(PushDelivery::class);
    }
}
