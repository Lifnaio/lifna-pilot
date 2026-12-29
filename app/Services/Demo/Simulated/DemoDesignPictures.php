<?php

namespace App\Services\Demo\Simulated;

use App\Models\TaskDesignSnapshot;
use App\Services\Tasks\DesignPictures;

/**
 * A preview's disk is wiped by each deployment, and the command that seeds it runs on another machine, so without a
 * bucket the seeded pictures never reach the site. The simulated frames ship with Pilot, so read those instead.
 */
class DemoDesignPictures extends DesignPictures
{
    public function __construct(private readonly DemoFigmaClient $figma) {}

    public function read(TaskDesignSnapshot $snapshot): ?string
    {
        return parent::read($snapshot) ?? $this->figma->pictureOf($snapshot);
    }
}
