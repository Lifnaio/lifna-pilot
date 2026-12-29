<?php

namespace App\Services\Tasks;

use App\Models\TaskDesignSnapshot;

/** Reads the picture kept with one saved copy of a design. */
class DesignPictures
{
    /** Null when the file is gone. Never another copy's picture: a plan shows what it was written from, or nothing. */
    public function read(TaskDesignSnapshot $snapshot): ?string
    {
        return ChatImages::disk()?->get($snapshot->path);
    }
}
