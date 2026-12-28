<?php

use App\Http\Controllers\AcceptInvitationController;
use App\Http\Controllers\AccountController;
use App\Http\Controllers\AccountGitHubController;
use App\Http\Controllers\AccountGitLabController;
use App\Http\Controllers\Admin\FeatureRequestController;
use App\Http\Controllers\Admin\PersonController;
use App\Http\Controllers\Admin\PlanController;
use App\Http\Controllers\Admin\PlatformController;
use App\Http\Controllers\AiSettingsController;
use App\Http\Controllers\ApprovalSettingsController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardTicketController;
use App\Http\Controllers\FigmaConnectionController;
use App\Http\Controllers\FindingController;
use App\Http\Controllers\GitHubConnectionController;
use App\Http\Controllers\GitHubIssueController;
use App\Http\Controllers\GitHubSignInController;
use App\Http\Controllers\GitHubWebhookController;
use App\Http\Controllers\GitLabIssueController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\HostingSettingsController;
use App\Http\Controllers\IgnoredCheckController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\JiraAppController;
use App\Http\Controllers\JiraCommentController;
use App\Http\Controllers\JiraConnectionController;
use App\Http\Controllers\JiraIssueController;
use App\Http\Controllers\JiraTicketCommentController;
use App\Http\Controllers\JourneyController;
use App\Http\Controllers\LifnaConnectionController;
use App\Http\Controllers\LogSettingsController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\MonitoringController;
use App\Http\Controllers\MonitoringSettingsController;
use App\Http\Controllers\NeedsYouController;
use App\Http\Controllers\NotificationSettingsController;
use App\Http\Controllers\OnboardingWorkflowController;
use App\Http\Controllers\OrganisationSwitchController;
use App\Http\Controllers\PricingController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectGitLabController;
use App\Http\Controllers\ProjectJiraController;
use App\Http\Controllers\ProjectRepositoryController;
use App\Http\Controllers\PullRequestConflictController;
use App\Http\Controllers\PushDeviceController;
use App\Http\Controllers\RepositoryAccessController;
use App\Http\Controllers\RepositoryHealthController;
use App\Http\Controllers\RepositoryHostingController;
use App\Http\Controllers\RepositoryIndexController;
use App\Http\Controllers\RepositoryLogsController;
use App\Http\Controllers\RepositoryNotesController;
use App\Http\Controllers\RepositorySecurityController;
use App\Http\Controllers\RepositorySettingsController;
use App\Http\Controllers\ServiceWorkerController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SiteWatchController;
use App\Http\Controllers\SpendReportController;
use App\Http\Controllers\SupportRequestController;
use App\Http\Controllers\TaskArchiveController;
use App\Http\Controllers\TaskCheckController;
use App\Http\Controllers\TaskCheckLogController;
use App\Http\Controllers\TaskCollaboratorController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TaskDeployController;
use App\Http\Controllers\TaskDesignController;
use App\Http\Controllers\TaskIndexController;
use App\Http\Controllers\TaskJiraController;
use App\Http\Controllers\TaskLiveSiteController;
use App\Http\Controllers\TaskMessageController;
use App\Http\Controllers\TaskPickUpController;
use App\Http\Controllers\TaskPlanController;
use App\Http\Controllers\TaskRepositoryController;
use App\Http\Controllers\TaskReviewController;
use App\Http\Controllers\TaskStartController;
use App\Http\Controllers\TaskTestingController;
use App\Http\Controllers\TaskTicketController;
use App\Http\Controllers\TeamController;
use App\Http\Controllers\TermsController;
use App\Http\Controllers\TesterSettingsController;
use App\Http\Controllers\TestingController;
use App\Http\Controllers\TicketController;
use App\Http\Controllers\TicketSuggestionController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\TwoFactorRequirementController;
use App\Http\Controllers\WaitingMessageController;
use App\Http\Controllers\WhatsNewController;
use App\Http\Controllers\WorkflowController;
use App\Http\Middleware\EnsureMonitoringEnabled;
use App\Http\Middleware\EnsureSuperAdmin;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Laravel\Cashier\Http\Controllers\WebhookController as StripeWebhookController;
use Laravel\Cashier\Http\Middleware\VerifyWebhookSignature;
use Laravel\Fortify\Features;

Route::get('/', HomeController::class)->name('home');
Route::get('/pricing', PricingController::class)->name('pricing');
Route::view('/privacy', 'privacy')->name('privacy');
Route::view('/terms', 'terms')->name('terms');

// The worker behind push notifications. Public and the same for everyone, so it needs no session.
Route::get('/service-worker.js', ServiceWorkerController::class)->withoutMiddleware('web')->name('service-worker');

// GitHub signs every delivery, so this needs neither a session nor a CSRF token.
Route::post('/github/webhook', GitHubWebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:120,1')
    ->name('github.webhook');

// Stripe signs every delivery. Without a secret anyone could sign one, so there is no webhook at all until it is set,
// and the check is added here as well as by Cashier, which skips it when no secret is set.
if (config('pilot.billing.enabled') && filled(config('cashier.webhook.secret'))) {
    Route::post('/stripe/webhook', [StripeWebhookController::class, 'handleWebhook'])
        ->withoutMiddleware([PreventRequestForgery::class])
        ->middleware([VerifyWebhookSignature::class, 'throttle:120,1'])
        ->name('stripe.webhook');
}

// Forge signs every call to the Pilot app's remote, so this too needs neither a session nor a CSRF token.
Route::post('/integrations/jira/forge', [JiraAppController::class, 'receive'])
    ->withoutMiddleware([PreventRequestForgery::class])
    ->middleware('throttle:120,1')
    ->name('jira.forge');

// Invitation links work signed in or out, so a new person can join even when public sign-up is off.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/invitations/{token}', [AcceptInvitationController::class, 'show'])->name('invitations.show');
    Route::post('/invitations/{token}/accept', [AcceptInvitationController::class, 'accept'])->middleware('auth')->name('invitations.accept');
    Route::post('/invitations/{token}/register', [AcceptInvitationController::class, 'register'])->middleware('guest')->name('invitations.register');
});

// With sign-ups off, /register explains that instead of a bare 404, so a link from an old email or the marketing site still lands somewhere.
if (! Features::enabled(Features::registration())) {
    Route::view('/register', 'auth.registration-closed')->middleware('guest')->name('register.closed');
}

Route::middleware(['guest', 'throttle:10,1'])->group(function () {
    Route::post('/login/github', [GitHubSignInController::class, 'start'])->name('login.github');
    Route::get('/login/github/callback', [GitHubSignInController::class, 'callback'])->name('login.github.callback');
});

Route::middleware('auth')->group(function () {
    Route::get('/terms/accept', [TermsController::class, 'show'])->name('terms.accept');
    Route::post('/terms/accept', [TermsController::class, 'store'])->middleware('throttle:20,1')->name('terms.accept.store');

    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::post('/onboarding/workflow', OnboardingWorkflowController::class)->name('onboarding.workflow');
    Route::get('/dashboard/tickets', DashboardTicketController::class)->name('dashboard.tickets');
    Route::post('/organisations/{organisation}/switch', OrganisationSwitchController::class)->name('organisations.switch');
    Route::get('/teams/create', [TeamController::class, 'create'])->name('teams.create');
    Route::post('/teams', [TeamController::class, 'store'])->name('teams.store');

    // Votes and requests belong to the person, not a team. A confirmed email keeps one person from voting many times.
    Route::get('/whats-new', [WhatsNewController::class, 'index'])->name('whats-new');
    Route::middleware('verified')->group(function () {
        Route::post('/whats-new/features/{issue}/vote', [WhatsNewController::class, 'vote'])->whereNumber('issue')->middleware('throttle:60,1')->name('whats-new.vote');
        Route::delete('/whats-new/features/{issue}/vote', [WhatsNewController::class, 'withdrawVote'])->whereNumber('issue')->middleware('throttle:60,1')->name('whats-new.vote.destroy');
        Route::get('/whats-new/request', [WhatsNewController::class, 'create'])->name('whats-new.request');
        Route::post('/whats-new/request', [WhatsNewController::class, 'store'])->middleware('throttle:10,60')->name('whats-new.request.store');
    });

    // Name, email and password are saved by Fortify's own routes; see FortifyServiceProvider.
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::get('/settings/account', [AccountController::class, 'show'])->name('settings.account');
    Route::get('/settings/security', [AccountController::class, 'security'])->name('settings.security');
    Route::get('/settings/notifications', [NotificationSettingsController::class, 'show'])->name('settings.notifications');
    Route::get('/settings/integrations', [SettingsController::class, 'integrations'])->name('settings.integrations');
    Route::put('/settings/notifications', [NotificationSettingsController::class, 'update'])->name('settings.notifications.update');
    Route::put('/settings/notifications/devices', [NotificationSettingsController::class, 'updateDevices'])->name('settings.notifications.devices');
    Route::put('/settings/notifications/teams', [NotificationSettingsController::class, 'updateTeams'])->name('settings.notifications.teams');

    // The installed app and its settings page talk to these (docs/notifications.md). Each acts on the browser that asks.
    Route::get('/notifications/needs-you/{organisation}', NeedsYouController::class)->whereNumber('organisation')->name('needs-you');
    Route::get('/notifications/state', [PushDeviceController::class, 'state'])->name('push.state');
    Route::post('/notifications/device', [PushDeviceController::class, 'store'])->middleware('throttle:20,1')->name('push.device');
    Route::delete('/notifications/device', [PushDeviceController::class, 'destroyCurrent'])->name('push.device.destroy-current');
    Route::delete('/notifications/devices/{device}', [PushDeviceController::class, 'destroy'])->whereNumber('device')->name('push.device.destroy');
    Route::post('/notifications/test', [PushDeviceController::class, 'test'])->middleware('throttle:6,1')->name('push.test');
    Route::post('/settings/account/github', [AccountGitHubController::class, 'start'])->middleware('verified')->name('settings.account.github');
    Route::get('/settings/account/github/callback', [AccountGitHubController::class, 'callback'])->middleware('verified')->name('settings.account.github.callback');
    Route::delete('/settings/account/github', [AccountGitHubController::class, 'destroy'])->name('settings.account.github.destroy');
    Route::put('/settings/account/gitlab', [AccountGitLabController::class, 'store'])->middleware(['verified', 'throttle:10,1'])->name('settings.account.gitlab');
    Route::delete('/settings/account/gitlab', [AccountGitLabController::class, 'destroy'])->name('settings.account.gitlab.destroy');

    // Laid out as Lifna Cloud does it. Starting setup asks for the password, so a stolen session can't tie the
    // account to someone else's phone; the throttle slows guessing the code or the current password.
    Route::get('/settings/two-factor', [TwoFactorController::class, 'setup'])->middleware('password.confirm')->name('settings.two-factor.setup');
    Route::middleware('throttle:6,1')->group(function () {
        Route::post('/settings/two-factor', [TwoFactorController::class, 'confirm'])->name('settings.two-factor.confirm');
        Route::post('/settings/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])->name('settings.two-factor.recovery-codes.regenerate');
        Route::delete('/settings/two-factor', [TwoFactorController::class, 'destroy'])->name('settings.two-factor.destroy');
    });
    Route::get('/settings/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('settings.two-factor.recovery-codes');
    Route::get('/settings/two-factor/continue', [TwoFactorController::class, 'continue'])->name('settings.two-factor.continue');

    Route::get('/settings/members', [MemberController::class, 'index'])->name('members.index');
    Route::patch('/settings/members/{member}', [MemberController::class, 'update'])->name('members.update');
    Route::delete('/settings/members/{member}', [MemberController::class, 'destroy'])->name('members.destroy');
    Route::put('/settings/approvals', ApprovalSettingsController::class)->name('settings.approvals');
    Route::put('/settings/testers', TesterSettingsController::class)->name('settings.testers');
    Route::put('/settings/two-factor-requirement', TwoFactorRequirementController::class)->name('settings.two-factor-requirement');
    Route::post('/settings/invitations', [InvitationController::class, 'store'])->name('member-invitations.store');
    Route::post('/settings/invitations/{invitation}/resend', [InvitationController::class, 'resend'])->name('member-invitations.resend');
    Route::delete('/settings/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('member-invitations.destroy');

    // Tasks and repositories are the two things people work from; neither sits under a project in the interface.
    Route::get('/tasks', TaskIndexController::class)->name('tasks.index');
    // New task opens here: pick up a ticket, or go on to /tasks/create to describe the work.
    Route::get('/tasks/new', [TaskPickUpController::class, 'show'])->middleware('throttle:60,1')->name('tasks.new');
    Route::get('/tasks/new/tickets', [TaskPickUpController::class, 'tickets'])->middleware('throttle:60,1')->name('tasks.new.tickets');
    Route::post('/tasks/new', [TaskPickUpController::class, 'store'])->name('tasks.new.store');
    Route::get('/tasks/create', [TaskStartController::class, 'create'])->name('tasks.create');
    Route::post('/tasks', [TaskStartController::class, 'store'])->name('tasks.store');
    Route::get('/repositories', RepositoryIndexController::class)->name('repositories.index');
    Route::put('/repositories/access', [RepositoryAccessController::class, 'update'])->name('repositories.access');
    // "restricted", not "task": the task is hidden from the person asking, so it can't be route-bound.
    Route::post('/tasks/{restricted}/request-access', [RepositoryAccessController::class, 'request'])->whereNumber('restricted')->middleware('throttle:10,1')->name('tasks.request-access');
    Route::get('/repositories/add', [TaskStartController::class, 'addRepository'])->name('repositories.add');

    Route::resource('projects', ProjectController::class)->only(['index', 'show']);
    Route::get('/settings/repository-defaults', [ProjectController::class, 'defaults'])->name('settings.defaults');
    Route::get('/projects/{project}/settings', [ProjectController::class, 'settings'])->name('projects.settings');
    Route::put('/projects/{project}/jira', [ProjectJiraController::class, 'update'])->name('projects.jira');
    Route::resource('projects.tasks', TaskController::class)->only(['create', 'store', 'show'])->scoped();
    Route::get('/projects/{project}/issues', [GitHubIssueController::class, 'index'])->name('projects.issues.index');
    Route::post('/projects/{project}/issues', [GitHubIssueController::class, 'store'])->name('projects.issues.store');
    Route::post('/projects/{project}/gitlab-issues', [GitLabIssueController::class, 'store'])->name('projects.gitlab-issues.store');
    Route::put('/projects/{project}/repositories/{repository}/tickets', [RepositorySettingsController::class, 'updateTickets'])->scopeBindings()->name('projects.repositories.tickets');
    Route::get('/projects/{project}/tickets', [TicketController::class, 'index'])->name('projects.tickets');
    Route::put('/projects/{project}/tickets/github-username', [TicketController::class, 'updateGitHubUsername'])->name('projects.tickets.github-username');
    Route::get('/projects/{project}/tasks/{task}/messages', [TaskController::class, 'messages'])->scopeBindings()->name('projects.tasks.messages');
    Route::post('/projects/{project}/tasks/{task}/messages', [TaskMessageController::class, 'store'])->scopeBindings()->name('projects.tasks.messages.store');
    Route::get('/projects/{project}/tasks/{task}/images/{image}', [TaskMessageController::class, 'image'])->scopeBindings()->name('projects.tasks.images.show');
    Route::delete('/projects/{project}/tasks/{task}/images/{image}', [TaskMessageController::class, 'destroyImage'])->scopeBindings()->name('projects.tasks.images.destroy');
    Route::get('/projects/{project}/tasks/{task}/files/{file}', [TaskMessageController::class, 'file'])->scopeBindings()->name('projects.tasks.files.show');
    Route::post('/projects/{project}/tasks/{task}/designs', [TaskDesignController::class, 'store'])->scopeBindings()->middleware('throttle:30,1')->name('projects.tasks.designs.store');
    Route::post('/projects/{project}/tasks/{task}/designs/preview', [TaskDesignController::class, 'preview'])->scopeBindings()->middleware('throttle:30,1')->name('projects.tasks.designs.preview');
    Route::post('/projects/{project}/tasks/{task}/designs/open', [TaskDesignController::class, 'open'])->scopeBindings()->middleware('throttle:10,1')->name('projects.tasks.designs.open');
    Route::post('/projects/{project}/tasks/{task}/designs/check', [TaskDesignController::class, 'check'])->scopeBindings()->middleware('throttle:60,1')->name('projects.tasks.designs.check');
    Route::delete('/projects/{project}/tasks/{task}/designs/{design}', [TaskDesignController::class, 'destroy'])->scopeBindings()->name('projects.tasks.designs.destroy');
    Route::get('/projects/{project}/tasks/{task}/designs/{design}/{snapshot}', [TaskDesignController::class, 'image'])->scopeBindings()->name('projects.tasks.designs.image');
    Route::post('/projects/{project}/tasks/{task}/plans/{plan}/design/update', [TaskDesignController::class, 'updatePlan'])->scopeBindings()->name('projects.tasks.plans.design.update');
    Route::post('/projects/{project}/tasks/{task}/plans/{plan}/design/keep', [TaskDesignController::class, 'keepPlan'])->scopeBindings()->name('projects.tasks.plans.design.keep');
    Route::post('/projects/{project}/tasks/{task}/messages/{message}/answers', [TaskMessageController::class, 'answer'])->scopeBindings()->name('projects.tasks.messages.answer');
    Route::post('/projects/{project}/tasks/{task}/jira-comments/{message}/plan', [JiraTicketCommentController::class, 'plan'])->scopeBindings()->whereNumber('message')->name('projects.tasks.jira-comments.plan');
    Route::post('/projects/{project}/tasks/{task}/jira-comments/{message}/read', [JiraTicketCommentController::class, 'read'])->scopeBindings()->whereNumber('message')->name('projects.tasks.jira-comments.read');
    Route::post('/projects/{project}/tasks/{task}/jira-comments/{message}/follow-up', [JiraTicketCommentController::class, 'followUp'])->scopeBindings()->whereNumber('message')->name('projects.tasks.jira-comments.follow-up');
    Route::post('/projects/{project}/tasks/{task}/waiting', [WaitingMessageController::class, 'send'])->scopeBindings()->name('projects.tasks.waiting.send');
    Route::post('/projects/{project}/tasks/{task}/waiting/{waitingMessage}/edit', [WaitingMessageController::class, 'edit'])->scopeBindings()->whereNumber('waitingMessage')->name('projects.tasks.waiting.edit');
    Route::delete('/projects/{project}/tasks/{task}/waiting/{waitingMessage}', [WaitingMessageController::class, 'destroy'])->scopeBindings()->whereNumber('waitingMessage')->name('projects.tasks.waiting.destroy');
    Route::post('/projects/{project}/tasks/{task}/repositories', [TaskRepositoryController::class, 'store'])->scopeBindings()->name('projects.tasks.repositories.store');
    Route::post('/projects/{project}/tasks/{task}/repositories/order', [TaskRepositoryController::class, 'move'])->scopeBindings()->name('projects.tasks.repositories.move');
    Route::delete('/projects/{project}/tasks/{task}/repositories/{repository}', [TaskRepositoryController::class, 'destroy'])->scopeBindings()->name('projects.tasks.repositories.destroy');
    Route::post('/projects/{project}/tasks/{task}/plans/{plan}/approve', [TaskPlanController::class, 'approve'])->scopeBindings()->name('projects.tasks.plans.approve');
    Route::post('/projects/{project}/tasks/{task}/plans/{plan}/reviewer', [TaskPlanController::class, 'reviewer'])->scopeBindings()->name('projects.tasks.plans.reviewer');
    Route::post('/projects/{project}/tasks/{task}/plans/{plan}/changes', [TaskPlanController::class, 'requestChanges'])->scopeBindings()->name('projects.tasks.plans.changes');
    Route::post('/projects/{project}/tasks/{task}/plans/{plan}/reject', [TaskPlanController::class, 'reject'])->scopeBindings()->name('projects.tasks.plans.reject');
    Route::post('/projects/{project}/tasks/{task}/plans/{plan}/rest', [TaskPlanController::class, 'rest'])->scopeBindings()->middleware('throttle:20,1')->name('projects.tasks.plans.rest');
    Route::post('/projects/{project}/tasks/{task}/plans/{plan}/as-built', [TaskPlanController::class, 'asBuilt'])->scopeBindings()->name('projects.tasks.plans.as-built');
    Route::post('/projects/{project}/tasks/{task}/plans/{plan}/finish', [TaskPlanController::class, 'finish'])->scopeBindings()->name('projects.tasks.plans.finish');
    Route::post('/projects/{project}/tasks/{task}/jira-comments/{jiraComment}', [JiraCommentController::class, 'post'])->scopeBindings()->name('projects.tasks.jira-comments.post');
    Route::get('/projects/{project}/tasks/{task}/deploys', [TaskDeployController::class, 'show'])->scopeBindings()->name('projects.tasks.deploys');
    Route::get('/projects/{project}/tasks/{task}/checks/{repository}/logs', [TaskCheckLogController::class, 'show'])->scopeBindings()->whereNumber('repository')->name('projects.tasks.check-logs');
    Route::post('/projects/{project}/tasks/{task}/checks', [TaskCheckController::class, 'store'])->scopeBindings()->middleware('throttle:12,1')->name('projects.tasks.checks');
    Route::post('/projects/{project}/tasks/{task}/checks/{repository}/ignore', [IgnoredCheckController::class, 'store'])->scopeBindings()->whereNumber('repository')->name('projects.tasks.checks.ignore');
    Route::delete('/projects/{project}/tasks/{task}/checks/{repository}/ignore', [IgnoredCheckController::class, 'destroy'])->scopeBindings()->whereNumber('repository')->name('projects.tasks.checks.stop-ignoring');
    Route::post('/projects/{project}/tasks/{task}/checks/{repository}/follow-up', [IgnoredCheckController::class, 'followUp'])->scopeBindings()->whereNumber('repository')->name('projects.tasks.checks.follow-up');
    Route::post('/projects/{project}/tasks/{task}/reply-now', [TaskMessageController::class, 'replyNow'])->scopeBindings()->name('projects.tasks.reply-now');
    Route::post('/projects/{project}/tasks/{task}/ticket-files', [JiraIssueController::class, 'refreshFiles'])->scopeBindings()->name('projects.tasks.ticket-files');
    Route::get('/projects/{project}/tasks/{task}/ticket-files/{attachment}', [JiraIssueController::class, 'attachment'])->scopeBindings()->middleware('throttle:60,1')->name('projects.tasks.ticket-files.show');
    Route::post('/projects/{project}/tasks/{task}/resolve-conflicts', [PullRequestConflictController::class, 'store'])->scopeBindings()->name('projects.tasks.resolve-conflicts');
    Route::post('/projects/{project}/tasks/{task}/collaborators', [TaskCollaboratorController::class, 'store'])->scopeBindings()->name('projects.tasks.collaborators.store');
    Route::delete('/projects/{project}/tasks/{task}/collaborators/{collaborator}', [TaskCollaboratorController::class, 'destroy'])->scopeBindings()->name('projects.tasks.collaborators.destroy');
    Route::put('/projects/{project}/tasks/{task}/live-site', [TaskLiveSiteController::class, 'update'])->scopeBindings()->name('projects.tasks.live-site');
    Route::post('/projects/{project}/tasks/{task}/jira', [TaskJiraController::class, 'store'])->scopeBindings()->name('projects.tasks.jira');
    Route::post('/projects/{project}/tasks/{task}/jira/uat', [TaskJiraController::class, 'uat'])->scopeBindings()->name('projects.tasks.jira.uat');
    Route::post('/projects/{project}/tasks/{task}/jira/assign', [TaskJiraController::class, 'assign'])->scopeBindings()->middleware('throttle:20,1')->name('projects.tasks.jira.assign');
    Route::get('/projects/{project}/tasks/{task}/ticket-suggestions/{ticketSuggestion}', [TicketSuggestionController::class, 'edit'])->scopeBindings()->name('projects.tasks.ticket-suggestions.edit');
    Route::post('/projects/{project}/tasks/{task}/ticket-suggestions/{ticketSuggestion}/accept', [TicketSuggestionController::class, 'accept'])->scopeBindings()->name('projects.tasks.ticket-suggestions.accept');
    Route::post('/projects/{project}/tasks/{task}/ticket-suggestions/{ticketSuggestion}/decline', [TicketSuggestionController::class, 'decline'])->scopeBindings()->name('projects.tasks.ticket-suggestions.decline');
    Route::post('/projects/{project}/tasks/{task}/ticket/draft', [TaskTicketController::class, 'draft'])->scopeBindings()->middleware('throttle:10,1')->name('projects.tasks.ticket.draft');
    Route::post('/projects/{project}/tasks/{task}/ticket', [TaskTicketController::class, 'store'])->scopeBindings()->middleware('throttle:10,1')->name('projects.tasks.ticket');
    Route::post('/projects/{project}/tasks/{task}/archive', [TaskArchiveController::class, 'store'])->scopeBindings()->name('projects.tasks.archive');
    Route::delete('/projects/{project}/tasks/{task}/archive', [TaskArchiveController::class, 'destroy'])->scopeBindings()->name('projects.tasks.restore');
    Route::post('/projects/{project}/tasks/{task}/retry', [TaskMessageController::class, 'retry'])->scopeBindings()->name('projects.tasks.retry');
    Route::post('/projects/{project}/tasks/{task}/review', [TaskReviewController::class, 'store'])->scopeBindings()->middleware('throttle:20,1')->name('projects.tasks.review');
    Route::post('/projects/{project}/tasks/{task}/review/jira', [TaskReviewController::class, 'retry'])->scopeBindings()->middleware('throttle:20,1')->name('projects.tasks.review.jira');
    Route::post('/projects/{project}/tasks/{task}/testing', [TaskTestingController::class, 'store'])->scopeBindings()->name('projects.tasks.testing.store');
    Route::post('/projects/{project}/tasks/{task}/testing/{run}', [TaskTestingController::class, 'record'])->name('projects.tasks.testing.record');
    Route::post('/projects/{project}/tasks/{task}/stop', [TaskMessageController::class, 'stop'])->scopeBindings()->name('projects.tasks.stop');
    Route::post('/projects/{project}/repositories/{repository}/security/scan', [RepositorySecurityController::class, 'scan'])->middleware('throttle:12,1')->scopeBindings()->name('projects.repositories.security.scan');
    Route::post('/projects/{project}/repositories/{repository}/security/{vulnerability}/task', [RepositorySecurityController::class, 'start'])->scopeBindings()->name('projects.repositories.security.task');
    Route::post('/projects/{project}/repositories/{repository}/security/{vulnerability}/ticket', [RepositorySecurityController::class, 'ticket'])->scopeBindings()->name('projects.repositories.security.ticket');
    Route::post('/projects/{project}/repositories/{repository}/scan', [RepositoryHealthController::class, 'scan'])->scopeBindings()->name('projects.repositories.scan');
    Route::post('/projects/{project}/repositories/{repository}/suggestions/{check}', [RepositoryHealthController::class, 'createTask'])->scopeBindings()->name('projects.repositories.suggestions.task');
    Route::get('/projects/{project}/repositories/{repository}/notes', [RepositoryNotesController::class, 'show'])->scopeBindings()->name('projects.repositories.notes');
    Route::put('/projects/{project}/repositories/{repository}/notes', [RepositoryNotesController::class, 'update'])->scopeBindings()->name('projects.repositories.notes.update');
    Route::delete('/projects/{project}/repositories/{repository}/notes', [RepositoryNotesController::class, 'destroy'])->scopeBindings()->name('projects.repositories.notes.clear');
    Route::post('/projects/{project}/repositories/{repository}/notes/build', [RepositoryNotesController::class, 'build'])->middleware('throttle:6,1')->scopeBindings()->name('projects.repositories.notes.build');
    Route::post('/projects/{project}/repositories/{repository}/notes/{note}/restore', [RepositoryNotesController::class, 'restore'])->scopeBindings()->name('projects.repositories.notes.restore');
    Route::get('/projects/{project}/repositories/{repository}/settings', [RepositorySettingsController::class, 'edit'])->scopeBindings()->name('projects.repositories.settings');
    Route::put('/projects/{project}/repositories/{repository}/settings', [RepositorySettingsController::class, 'update'])->scopeBindings()->name('projects.repositories.settings.update');
    Route::put('/projects/{project}/repositories/{repository}/hosting', [RepositoryHostingController::class, 'update'])->scopeBindings()->name('projects.repositories.hosting');
    Route::put('/projects/{project}/repositories/{repository}/watch', [SiteWatchController::class, 'update'])->scopeBindings()->name('projects.repositories.watch');
    Route::post('/projects/{project}/repositories/{repository}/watch/check', [SiteWatchController::class, 'check'])->scopeBindings()->name('projects.repositories.watch.check');
    Route::post('/projects/{project}/findings/{finding}/task', [SiteWatchController::class, 'startTask'])->name('projects.findings.task');
    Route::post('/projects/{project}/findings/{finding}/dismiss', [SiteWatchController::class, 'dismiss'])->name('projects.findings.dismiss');
    Route::put('/projects/{project}/repositories/{repository}/logs', [RepositoryLogsController::class, 'update'])->scopeBindings()->name('projects.repositories.logs');
    Route::put('/projects/{project}/gitlab/token', [ProjectGitLabController::class, 'connect'])->middleware(['verified', 'throttle:10,1'])->name('projects.gitlab.connect');
    Route::delete('/projects/{project}/gitlab/token', [ProjectGitLabController::class, 'disconnect'])->name('projects.gitlab.disconnect');
    Route::resource('projects.repositories', ProjectRepositoryController::class)->only(['index', 'create', 'store', 'destroy'])->scoped();

    Route::get('/help', [HelpController::class, 'index'])->name('help.index');
    Route::get('/help/{guide}', [HelpController::class, 'show'])->where('guide', '[a-z-]+')->name('help.show');
    Route::get('/support', [SupportRequestController::class, 'create'])->name('support.create');
    Route::post('/support', [SupportRequestController::class, 'store'])->middleware('throttle:5,10')->name('support.store');

    Route::get('/settings/billing', [BillingController::class, 'show'])->name('settings.billing');
    Route::post('/settings/billing/checkout', [BillingController::class, 'checkout'])->name('settings.billing.checkout');
    Route::post('/settings/billing/trial', [BillingController::class, 'trial'])->name('settings.billing.trial');
    Route::post('/settings/billing/starter', [BillingController::class, 'starter'])->name('settings.billing.starter');
    Route::post('/settings/billing/portal', [BillingController::class, 'portal'])->name('settings.billing.portal');

    Route::get('/reports/spend', [SpendReportController::class, 'show'])->name('reports.spend');
    Route::put('/reports/spend/budget', [SpendReportController::class, 'updateBudget'])->name('reports.spend.budget');

    Route::get('/settings/ai', [AiSettingsController::class, 'show'])->name('settings.ai');
    Route::put('/settings/ai', [AiSettingsController::class, 'update'])->middleware('verified')->name('settings.ai.update');
    Route::put('/settings/ai/model', [AiSettingsController::class, 'updateModel'])->name('settings.ai.model');
    Route::put('/settings/ai/plan-detail', [AiSettingsController::class, 'updatePlanDetail'])->name('settings.ai.plan-detail');
    Route::put('/settings/ai/task-token-limit', [AiSettingsController::class, 'updateTaskTokenLimit'])->name('settings.ai.task-token-limit');
    Route::delete('/settings/ai', [AiSettingsController::class, 'destroy'])->name('settings.ai.destroy');

    Route::get('/settings/workflows', [WorkflowController::class, 'index'])->name('settings.workflows');
    Route::post('/settings/workflows', [WorkflowController::class, 'store'])->name('settings.workflows.store');
    Route::get('/settings/workflows/{workflow}', [WorkflowController::class, 'show'])->name('settings.workflows.show');
    Route::delete('/settings/workflows/{workflow}/draft', [WorkflowController::class, 'discardDraft'])->name('settings.workflows.draft.destroy');
    Route::put('/settings/workflows/{workflow}', [WorkflowController::class, 'update'])->name('settings.workflows.update');
    Route::post('/settings/workflows/{workflow}/default', [WorkflowController::class, 'makeDefault'])->name('settings.workflows.default');
    Route::delete('/settings/workflows/{workflow}', [WorkflowController::class, 'destroy'])->name('settings.workflows.destroy');

    // Monitoring and Testing (docs/monitoring.md): off until PILOT_MONITORING is set, except in a demonstration.
    Route::middleware(EnsureMonitoringEnabled::class)->group(function () {
        Route::get('/monitoring', [MonitoringController::class, 'overview'])->name('monitoring.overview');
        Route::get('/monitoring/findings', [FindingController::class, 'index'])->name('monitoring.findings');
        Route::get('/monitoring/findings/{finding}', [FindingController::class, 'show'])->name('monitoring.findings.show');
        Route::post('/monitoring/findings/{finding}/{action}', [FindingController::class, 'act'])->middleware('throttle:60,1')->name('monitoring.findings.act');
        Route::get('/monitoring/{category}', [MonitoringController::class, 'section'])->name('monitoring.section');
        Route::get('/monitoring/{category}/{capability}', [MonitoringController::class, 'capability'])->name('monitoring.capability');
        Route::get('/settings/monitoring', [MonitoringSettingsController::class, 'show'])->name('settings.monitoring');
        Route::put('/settings/monitoring/{capability}', [MonitoringSettingsController::class, 'update'])->name('settings.monitoring.update');

        Route::get('/testing', [TestingController::class, 'overview'])->name('testing.overview');
        Route::get('/testing/suites', [TestingController::class, 'suites'])->name('testing.suites');
        Route::put('/testing/suites/{suite}', [TestingController::class, 'updateSuite'])->name('testing.suites.update');
        Route::get('/testing/runs', [TestingController::class, 'runs'])->name('testing.runs');
        Route::get('/testing/runs/{run}', [TestingController::class, 'run'])->name('testing.runs.show');
        Route::get('/testing/regressions', [TestingController::class, 'regressionsIndex'])->name('testing.regressions');
        Route::get('/testing/regressions/{finding}', [FindingController::class, 'show'])->name('testing.regressions.show');
        Route::get('/testing/journeys', [JourneyController::class, 'index'])->name('testing.journeys');
        Route::get('/testing/journeys/create', [JourneyController::class, 'create'])->name('testing.journeys.create');
        Route::post('/testing/journeys', [JourneyController::class, 'store'])->name('testing.journeys.store');
        Route::get('/testing/journeys/{journey}', [JourneyController::class, 'show'])->name('testing.journeys.show');
        Route::get('/testing/journeys/{journey}/edit', [JourneyController::class, 'edit'])->name('testing.journeys.edit');
        Route::put('/testing/journeys/{journey}', [JourneyController::class, 'update'])->name('testing.journeys.update');
        Route::post('/testing/journeys/{journey}/approve', [JourneyController::class, 'approve'])->name('testing.journeys.approve');
        Route::post('/testing/journeys/{journey}/run', [JourneyController::class, 'run'])->middleware('throttle:20,1')->name('testing.journeys.run');
        Route::post('/testing/journeys/{journey}/repository', [JourneyController::class, 'repository'])->middleware('throttle:20,1')->name('testing.journeys.repository');
    });

    Route::get('/settings/hosting', [HostingSettingsController::class, 'show'])->name('settings.hosting');
    Route::post('/settings/hosting/lifna/connect', [LifnaConnectionController::class, 'start'])->middleware(['verified', 'throttle:10,1'])->name('settings.hosting.lifna.connect');
    Route::get('/settings/hosting/lifna/callback', [LifnaConnectionController::class, 'callback'])->middleware('verified')->name('settings.hosting.lifna.callback');
    Route::put('/settings/hosting/{provider}', [HostingSettingsController::class, 'update'])->middleware('verified')->name('settings.hosting.update');
    Route::delete('/settings/hosting/{provider}', [HostingSettingsController::class, 'destroy'])->name('settings.hosting.destroy');
    Route::get('/settings/logs', [LogSettingsController::class, 'show'])->name('settings.logs');
    Route::put('/settings/logs/{provider}', [LogSettingsController::class, 'update'])->middleware('verified')->name('settings.logs.update');
    Route::delete('/settings/logs/{provider}', [LogSettingsController::class, 'destroy'])->name('settings.logs.destroy');

    Route::get('/settings/jira', [JiraConnectionController::class, 'show'])->name('settings.jira');
    Route::post('/settings/jira/site', [JiraConnectionController::class, 'chooseSite'])->name('settings.jira.site');
    Route::delete('/settings/jira/site', [JiraConnectionController::class, 'disconnectSite'])->name('settings.jira.site.destroy');
    Route::delete('/settings/jira/link', [JiraConnectionController::class, 'unlink'])->name('settings.jira.unlink');
    Route::delete('/settings/jira/accounts/{match}', [JiraConnectionController::class, 'removeMatch'])->name('settings.jira.accounts.destroy');
    Route::post('/settings/jira/app', [JiraAppController::class, 'enable'])->middleware('verified')->name('settings.jira.app');
    Route::delete('/settings/jira/app', [JiraAppController::class, 'disable'])->name('settings.jira.app.destroy');
    Route::post('/integrations/jira/connect', [JiraConnectionController::class, 'connect'])->middleware('verified')->name('jira.connect');
    Route::get('/integrations/jira/callback', [JiraConnectionController::class, 'callback'])->middleware('verified')->name('jira.callback');
    Route::get('/settings/figma', [FigmaConnectionController::class, 'show'])->name('settings.figma');
    Route::delete('/settings/figma', [FigmaConnectionController::class, 'disconnect'])->name('settings.figma.destroy');
    Route::post('/integrations/figma/connect', [FigmaConnectionController::class, 'connect'])->middleware('verified')->name('figma.connect');
    Route::get('/integrations/figma/callback', [FigmaConnectionController::class, 'callback'])->middleware('verified')->name('figma.callback');
    Route::get('/projects/{project}/jira', [JiraIssueController::class, 'index'])->name('projects.jira.index');
    Route::post('/projects/{project}/jira', [JiraIssueController::class, 'store'])->name('projects.jira.store');
    Route::get('/projects/{project}/jira/{key}/preview', [JiraIssueController::class, 'preview'])->where('key', '[A-Z][A-Z0-9_]{0,49}-[1-9][0-9]{0,9}')->name('projects.jira.preview');

    // Connecting outside accounts or keys needs a confirmed email address (A42); disconnecting never does.
    Route::middleware('verified')->group(function () {
        Route::post('/github/connect', [GitHubConnectionController::class, 'start'])->name('github.connect');
        Route::get('/github/setup', [GitHubConnectionController::class, 'setup'])->name('github.setup');
        Route::get('/github/callback', [GitHubConnectionController::class, 'callback'])->name('github.callback');
    });

    // The super admin check runs before password confirmation so other people get a 404, not a password prompt.
    Route::middleware([EnsureSuperAdmin::class, 'password.confirm'])->prefix('admin')->name('admin.')->group(function () {
        Route::get('/usage', [PlatformController::class, 'usage'])->name('usage');
        Route::get('/billing', [PlatformController::class, 'billing'])->name('billing');
        Route::get('/', [PlatformController::class, 'overview'])->name('overview');
        Route::get('/teams', [PlatformController::class, 'teams'])->name('teams');
        Route::get('/teams/{organisation}', [PlatformController::class, 'team'])->withTrashed()->name('teams.show');
        Route::post('/teams/{organisation}/free-plan', [PlanController::class, 'grantFreePlan'])->name('teams.free-plan');
        Route::delete('/teams/{organisation}/free-plan', [PlanController::class, 'endFreePlan'])->name('teams.free-plan.destroy');
        Route::post('/teams/{organisation}/discount', [PlanController::class, 'grantDiscount'])->name('teams.discount');
        Route::delete('/teams/{organisation}/discount', [PlanController::class, 'removeDiscount'])->name('teams.discount.destroy');
        Route::get('/feature-requests', [FeatureRequestController::class, 'index'])->name('feature-requests');
        Route::post('/feature-requests/{featureRequest}/publish', [FeatureRequestController::class, 'publish'])->name('feature-requests.publish');
        Route::post('/feature-requests/{featureRequest}/link', [FeatureRequestController::class, 'link'])->name('feature-requests.link');
        Route::post('/feature-requests/{featureRequest}/decline', [FeatureRequestController::class, 'decline'])->name('feature-requests.decline');
        Route::get('/users', [PlatformController::class, 'users'])->name('users');
        Route::get('/users/{user}', [PersonController::class, 'show'])->name('users.show');
        Route::post('/users/{user}/password-reset', [PersonController::class, 'sendPasswordReset'])->name('users.password-reset');
        Route::delete('/users/{user}/github', [PersonController::class, 'unlinkGitHub'])->name('users.github.destroy');
        Route::delete('/users/{user}/two-factor', [PersonController::class, 'resetTwoFactor'])->name('users.two-factor.destroy');
        Route::post('/users/{user}/block', [PersonController::class, 'block'])->name('users.block');
        Route::delete('/users/{user}/block', [PersonController::class, 'unblock'])->name('users.unblock');
        Route::post('/users/{user}/data-export', [PersonController::class, 'sendDataExport'])->name('users.data-export');
        Route::delete('/users/{user}', [PersonController::class, 'erase'])->name('users.erase');
    });
});

// The simulated Git host, Jira site, preview sites and outbox of a demonstration environment (decision A56). They answer 404 unless demo mode is on.
require __DIR__.'/demo.php';

// An unknown address still runs the web middleware this way, so the 404 page knows who is signed in and keeps the app
// around it. Any method, and no token check: nothing is behind it, and a stray webhook should hear 404 rather than 405 or 419.
Route::any('{unknown}', fn () => abort(404))->where('unknown', '.*')->withoutMiddleware([PreventRequestForgery::class])->fallback();
