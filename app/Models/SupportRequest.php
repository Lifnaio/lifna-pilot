<?php

namespace App\Models;

use Database\Factories\SupportRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A message someone sent from the Contact support form. */
#[Fillable(['organisation_id', 'user_id', 'topic', 'subject', 'body', 'page_url', 'emailed_at'])]
class SupportRequest extends Model
{
    /** @use HasFactory<SupportRequestFactory> */
    use HasFactory;

    public const TOPICS = [
        'question' => 'A question about using Pilot',
        'problem' => 'Something isn\'t working',
        'integration' => 'GitHub, Jira or hosting connections',
        'billing' => 'AI spend or billing',
        'account' => 'My account or team',
        'feedback' => 'An idea or feedback',
    ];

    protected function casts(): array
    {
        return ['emailed_at' => 'datetime'];
    }

    public function topicLabel(): string
    {
        return self::TOPICS[$this->topic] ?? 'Other';
    }

    /** @return BelongsTo<Organisation, $this> */
    public function organisation(): BelongsTo
    {
        return $this->belongsTo(Organisation::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
