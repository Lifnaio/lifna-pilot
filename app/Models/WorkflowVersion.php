<?php

namespace App\Models;

use App\Services\Workflows\WorkflowSettings;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['workflow_id', 'organisation_id', 'version', 'settings', 'created_by'])]
class WorkflowVersion extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['settings' => 'array', 'version' => 'integer'];
    }

    public function settings(): WorkflowSettings
    {
        return WorkflowSettings::fromArray($this->settings ?? []);
    }

    /** @return BelongsTo<Workflow, $this> */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
