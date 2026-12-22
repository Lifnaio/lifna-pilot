<?php

namespace App\Services\Demo\Simulated;

use RuntimeException;

/** A demonstration environment was asked for something only a real integration can do. */
class SimulatedIntegrationRefused extends RuntimeException {}
