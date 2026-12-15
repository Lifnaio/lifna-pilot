<?php

namespace App\Services\Jira;

use RuntimeException;

/** The team uses the Pilot app in Jira, but Pilot holds no current app token for the site. Never falls back to a person. */
class JiraAppUnavailable extends RuntimeException {}
