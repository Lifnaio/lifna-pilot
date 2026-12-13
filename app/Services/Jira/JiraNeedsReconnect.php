<?php

namespace App\Services\Jira;

use RuntimeException;

/** The person's Atlassian sign-in was revoked or expired for good, so they must connect again. */
class JiraNeedsReconnect extends RuntimeException {}
