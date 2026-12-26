<?php

namespace App\Services\Figma;

use Carbon\CarbonInterface;

/** The account has used up the reads Figma allows it for now. */
class FigmaPaused extends FigmaException
{
    public function __construct(public readonly CarbonInterface $until)
    {
        parent::__construct('Figma has paused reads for your account. Pilot can open designs with it again '.self::when($until).'.');
    }

    /** Viewer accounts can be told to wait for days, so a time alone isn't enough. */
    public static function when(CarbonInterface $until): string
    {
        return $until->isAfter(now()->addDay()) ? 'on '.$until->format('j F') : $until->diffForHumans();
    }
}
