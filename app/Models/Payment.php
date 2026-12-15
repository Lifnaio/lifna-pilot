<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A paid Stripe invoice, recorded from the webhook. Stripe stays the source of truth. */
#[Fillable(['organisation_id', 'stripe_invoice_id', 'stripe_subscription_id', 'amount', 'tax', 'currency', 'paid_at', 'period_end'])]
class Payment extends Model
{
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'tax' => 'integer',
            'paid_at' => 'datetime',
            'period_end' => 'datetime',
        ];
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class)->withTrashed();
    }
}
