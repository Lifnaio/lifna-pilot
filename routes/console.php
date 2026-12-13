<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// "Plan overnight" replies come back from the Message Batches API; opening a task also checks.
Schedule::command('pilot:poll-overnight')->everyFiveMinutes()->withoutOverlapping();

// Jira tickets labelled for Pilot become tasks in projects that opt in.
Schedule::command('pilot:pickup-jira')->everyFiveMinutes()->withoutOverlapping();
