<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The last thing one device was told about one task. `key` is TaskAttention's, so a new reason is news again. `claim` names the attempt in hand. */
#[Fillable(['push_device_id', 'task_id', 'key', 'claim', 'attempts', 'retry_at', 'sent_at'])]
class PushDelivery extends Model
{
    protected function casts(): array
    {
        return ['retry_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    /** @return BelongsTo<PushDevice, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(PushDevice::class, 'push_device_id');
    }
}
