<?php

namespace App\Services\Figma;

/** Figma says the file doesn't exist or this account can't open it; it doesn't always say which. */
class FigmaNoAccess extends FigmaException
{
    public function __construct()
    {
        parent::__construct('Your Figma account can\'t open this. Ask the file\'s owner to share it with you.');
    }
}
