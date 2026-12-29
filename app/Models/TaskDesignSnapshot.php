<?php

namespace App\Models;

use App\Services\Tasks\ChatImages;
use App\Services\Tasks\DesignPictures;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A Figma frame as it was at one moment: its picture, on the private chat images disk, and its measurements. */
#[Fillable(['task_design_id', 'fingerprint', 'path', 'mime_type', 'width', 'height', 'size', 'spec', 'edited_by', 'edited_at'])]
class TaskDesignSnapshot extends Model
{
    protected static function booted(): void
    {
        static::deleted(fn (TaskDesignSnapshot $snapshot) => ChatImages::disk()?->delete($snapshot->path));
    }

    protected function casts(): array
    {
        return ['edited_at' => 'datetime', 'width' => 'integer', 'height' => 'integer'];
    }

    /** @return BelongsTo<TaskDesign, $this> */
    public function design(): BelongsTo
    {
        return $this->belongsTo(TaskDesign::class, 'task_design_id');
    }

    public function contents(): ?string
    {
        return app(DesignPictures::class)->read($this);
    }
}
