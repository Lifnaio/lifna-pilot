<?php

use App\Services\Demo\DemoMode;
use App\Services\Feedback\PilotRepository;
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

// GitHub sends no event when a base branch moves, so Pilot's open pull requests are checked for conflicts.
Schedule::command('pilot:check-pull-requests')->everyTenMinutes()->withoutOverlapping();

// Comments on Jira tickets whose pull request is open or recently merged are polled: a Jira webhook would need another Atlassian scope.
Schedule::command('pilot:check-jira-comments')->everyTenMinutes()->withoutOverlapping();

// Each night, Jira tickets in To Do are planned ahead at the batch price, in projects that opt in.
Schedule::command('pilot:plan-ahead')->dailyAt(config('pilot.jira.plan_ahead.at'))->timezone(config('pilot.jira.plan_ahead.timezone'))->withoutOverlapping();

// Emails whoever picked a task up once it has been waiting on them for a few minutes.
Schedule::command('pilot:email-needs-you')->everyFiveMinutes()->withoutOverlapping();

// Tells people's devices about tasks that started needing them, where that was missed or failed at the time.
Schedule::command('pilot:push-needs-you')->everyFiveMinutes()->withoutOverlapping();

// Repositories with site watching on have their live site's numbers checked against simple rules.
Schedule::command('pilot:watch-sites')->everyFifteenMinutes()->withoutOverlapping();

// Tasks whose ticket was finished outside Pilot are tidied away, and Jira tickets' status and assignee are refreshed for the sidebar. Polled, like Jira comments, so no new webhook events or Atlassian scopes are needed.
Schedule::command('pilot:archive-finished-tickets')->everyTenMinutes()->withoutOverlapping();

// Teams that follow GitHub's permissions: who can read each repository is asked again, so access removed on GitHub disappears from Pilot's lists. Opening a task asks GitHub directly.
Schedule::command('pilot:refresh-repository-access')->everyFifteenMinutes()->withoutOverlapping();

// Repositories whose workflow turned on the daily security scan (off unless a team opts in) have their Dependabot alerts read, and a few remediation tasks started.
Schedule::command('pilot:scan-vulnerabilities')->dailyAt('03:30')->withoutOverlapping();

// The release number in the account menu comes from what was last read, so it is kept up to date in the background.
Schedule::call(function (PilotRepository $repository) {
    if ($repository->isConfigured()) {
        $repository->releases();
    }
})->name('refresh-pilot-releases')->everyTenMinutes()->withoutOverlapping();

// A demonstration environment runs nothing on a timer, so a preview scaled to zero stays asleep until someone opens it (decision A56). Its simulated work happens when a person acts.
if (DemoMode::active()) {
    foreach (Schedule::events() as $event) {
        $event->skip(fn () => true);
    }
}
