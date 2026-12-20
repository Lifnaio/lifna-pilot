<?php

namespace App\Services\Tasks;

/**
 * Someone stopped Pilot while it was writing. The stop has already said so in the chat, so the
 * implementer leaves the message and the task as the stop left them.
 */
class ImplementationStopped extends PlanImplementationFailed {}
