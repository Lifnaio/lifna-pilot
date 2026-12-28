<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** One person's vote for a feature issue in Pilot's own GitHub repository. It belongs to the person, not to a team. */
#[Fillable(['repository', 'issue_number', 'user_id'])]
class FeatureVote extends Model
{
    protected function casts(): array
    {
        return ['issue_number' => 'integer', 'user_id' => 'integer'];
    }
}
