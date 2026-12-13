<?php

namespace App\Services\Hosting;

final readonly class HostingSite
{
    public function __construct(public string $id, public string $name) {}
}
