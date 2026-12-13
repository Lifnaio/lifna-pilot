<?php

namespace App\Services\Tasks;

use RuntimeException;

/** A failure whose message is safe and useful to show in the task chat. */
class PlanImplementationFailed extends RuntimeException {}
