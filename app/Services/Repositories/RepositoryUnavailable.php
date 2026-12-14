<?php

namespace App\Services\Repositories;

use RuntimeException;

/** The repository can't be read right now for a reason the team can fix, given in the message. */
class RepositoryUnavailable extends RuntimeException {}
