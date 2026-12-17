<?php

namespace App\Services\Repositories;

use RuntimeException;

/** Composer couldn't produce a lock; the message is written for the team. */
class ComposerLockFailed extends RuntimeException {}
