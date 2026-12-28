<?php

namespace App\Services\GitHub;

use RuntimeException;

/** A repository has more open Dependabot alerts than Pilot reads in one scan. */
class TooManyAlerts extends RuntimeException {}
