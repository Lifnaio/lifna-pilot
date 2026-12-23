<?php

namespace App\Services\Figma;

/** The person's Figma sign-in was revoked or ended for good, so they must connect again. */
class FigmaNeedsReconnect extends FigmaException
{
    public function __construct(string $message = 'Your Figma sign-in has ended. Connect Figma again.')
    {
        parent::__construct($message);
    }
}
