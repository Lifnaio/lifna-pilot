<?php

namespace App\Models;

use Database\Factories\FeatureRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A feature someone asked for. Only they and super admins can read it; a super admin decides what goes on GitHub. */
#[Fillable(['user_id', 'title', 'body', 'status', 'issue_number', 'reply', 'decided_at'])]
class FeatureRequest extends Model
{
    /** @use HasFactory<FeatureRequestFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const ADDED = 'added';

    public const DECLINED = 'declined';

    protected $attributes = ['status' => self::PENDING];

    protected function casts(): array
    {
        return ['issue_number' => 'integer', 'decided_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
