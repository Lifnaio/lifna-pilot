<?php

namespace App\Services\Demo;

use Illuminate\Support\Carbon;

/**
 * Paces the simulated background work. When someone acts in a demonstration environment, Pilot
 * really waits between steps so the conversation, checklist and checks can be watched as they
 * change. While the seeder builds the demo data the same steps move a pretend clock instead, so the
 * data gets realistic times without the seed taking minutes.
 */
class DemoClock
{
    private static bool $travelling = false;

    /** Runs $work with the pretend clock starting at $start. */
    public static function travel(Carbon $start, callable $work): mixed
    {
        $before = Carbon::getTestNow();
        self::$travelling = true;
        Carbon::setTestNow($start);

        try {
            return $work();
        } finally {
            self::$travelling = false;
            Carbon::setTestNow($before);
        }
    }

    public static function isTravelling(): bool
    {
        return self::$travelling;
    }

    /** Waits a number of simulated steps (see pilot.demo.step_seconds). */
    public static function step(float $steps = 1): void
    {
        self::wait($steps * (float) config('pilot.demo.step_seconds'));
    }

    public static function wait(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }

        if (self::$travelling) {
            Carbon::setTestNow(now()->addMilliseconds((int) round($seconds * 1000)));

            return;
        }

        usleep((int) round($seconds * 1_000_000));
    }

    /** Moves the pretend clock on, as if people had come back later. Does nothing outside the seeder. */
    public static function later(int $minutes): void
    {
        if (self::$travelling) {
            Carbon::setTestNow(now()->addMinutes($minutes));
        }
    }
}
