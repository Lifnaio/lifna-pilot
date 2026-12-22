<?php

namespace App\Services\Tasks;

/**
 * The agent found nothing to write. For a task with one repository that is a failure; in one
 * repository of several it means the plan needs no change there.
 */
class NothingToChange extends PlanImplementationFailed {}
