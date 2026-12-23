<?php

namespace App\Services\Jira;

use RuntimeException;

/** Jira didn't say whether it took the comment. */
class JiraUnconfirmed extends RuntimeException {}
