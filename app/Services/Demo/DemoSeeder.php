<?php

namespace App\Services\Demo;

use App\Enums\OrganisationRole;
use App\Http\Controllers\Demo\DemoGuideController;
use App\Models\AiCredential;
use App\Models\FigmaConnection;
use App\Models\GitHubInstallation;
use App\Models\GitLabConnection;
use App\Models\HostingConnection;
use App\Models\JiraConnection;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\OrganisationInvitation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\RepositoryVulnerability;
use App\Models\Task;
use App\Models\TaskPlan;
use App\Models\User;
use App\Models\Workflow;
use App\Services\Demo\Simulated\DemoGitHubApp;
use App\Services\Demo\Simulated\DemoJiraClient;
use App\Services\Demo\Simulated\DemoPlanImplementer;
use App\Services\InvitationService;
use App\Services\Jira\JiraTicketStatus;
use App\Services\OrganisationService;
use App\Services\ProjectRepositoryService;
use App\Services\ProjectService;
use App\Services\Repositories\RepositoryAccess;
use App\Services\Security\SecurityUpdates;
use App\Services\Tasks\GitHubIssueImporter;
use App\Services\Tasks\GitLabIssueImporter;
use App\Services\Tasks\JiraIssueImporter;
use App\Services\Tasks\PlanReviewers;
use App\Services\Tasks\PlanService;
use App\Services\Tasks\PullRequestFeedback;
use App\Services\Tasks\PullRequestSync;
use App\Services\Tasks\TaskArchive;
use App\Services\Tasks\TaskCollaborators;
use App\Services\Tasks\TaskRepositories;
use App\Services\Tasks\TaskService;
use App\Services\Tasks\TaskTesting;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use App\Services\Workflows\WorkflowTemplates;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Builds the demonstration data (decision A56): the test accounts, two teams, the simulated
 * integrations, and a task in every state the approved designs show.
 *
 * Every fixture has a stable key and is found by what identifies it (an email, a team's name and owner, a repository's
 * full name, a scenario's ticket or title) before anything is created, so running it again on a preview seeded by an
 * older version adds only what is missing and never touches what people changed while testing. Each scenario is built
 * in its own transaction and recorded in a ledger with the dataset version, so an interrupted run picks up where it
 * stopped.
 *
 * Tasks are made by the real services, with the simulations doing the agent's and the Git host's
 * part, so the data is what Pilot itself would have produced. The pretend clock spreads the work
 * over the past fortnight. Background work runs straight away rather than after a response.
 */
class DemoSeeder
{
    /** @var array<string, User> */
    private array $users = [];

    private Organisation $team;

    private Organisation $otherTeam;

    /** @var array<string, Project> by Git organisation */
    private array $projects = [];

    /** @var array<string, ProjectRepository> by full name */
    private array $repositories = [];

    /** @var array<string, Workflow> by template */
    private array $workflows = [];

    /** @var list<array<string, mixed>> */
    private array $scenarios = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> fixtures this run created, for the command's report */
    private array $added = [];

    /** Raised when fixtures are added or reshaped, so the report says which version a preview now holds. */
    public const VERSION = 6;

    /** Ledger in the demo store: fixture key => [id, version], plus the dataset version last applied. */
    public const LEDGER = 'fixtures';

    public const DATASET_VERSION = 'dataset-version';

    public function __construct(private readonly DemoStore $store) {}

    /**
     * Seeds an empty database, or brings one seeded by an earlier version up to date.
     *
     * @param  callable(string): void  $say  progress for the command's output
     * @return array{added: list<string>, warnings: list<string>, from: ?int, to: int}
     */
    public function run(string $password, callable $say): array
    {
        if (! DemoMode::active()) {
            throw new RuntimeException('Demo mode is not active.');
        }

        // Jobs Pilot would run after a response run here and now, so each step finishes before the next.
        Bus::withoutDispatchingAfterResponses();

        $from = User::query()->exists() ? (int) $this->store->get(self::DATASET_VERSION, 1) : null;
        $start = now()->subDays(13)->setTime(9, 0);

        // All or nothing for the accounts and settings, so a failed deployment can simply be deployed again.
        DB::transaction(fn () => DemoClock::travel($start, function () use ($password, $say) {
            $say('Test accounts and teams');
            $this->people($password);
            $this->teams();

            $say('Simulated GitHub, GitLab, Jira, Claude and hosting');
            $this->integrations();
            $this->workflows();
            $this->repositories();
            $this->jira();
        }));

        // Sent on the demonstration's first day, so it would have expired before anyone looked at it.
        OrganisationInvitation::query()->where('organisation_id', $this->team->id)->whereNull('accepted_at')
            ->where('email', DemoWorld::email(DemoWorld::INVITED['email']))->update(['expires_at' => now()->addDays(InvitationService::EXPIRES_IN_DAYS)]);

        $say('Tasks for every state in the approved designs');
        $this->scenarios($start);

        $this->scanNewRepositories();

        $this->store->put(DemoGuideController::SCENARIOS, $this->scenarios);
        $this->store->put(self::DATASET_VERSION, self::VERSION);
        $this->refreshAccess();
        $this->readTickets();

        return ['added' => $this->added, 'warnings' => $this->warnings, 'from' => $from, 'to' => self::VERSION];
    }

    /** The scheduler is off, so the client repositories Monitoring shows are scanned once here. A scan someone ran since is left alone. */
    private function scanNewRepositories(): void
    {
        foreach (['fernhill/saltmarsh-auctions', 'fernhill/harbour-lane-site'] as $name) {
            if (isset($this->repositories[$name]) && $this->repositories[$name]->fresh()->security_scanned_at === null) {
                app(SecurityUpdates::class)->scan($this->repositories[$name], $this->users['chris']);
            }
        }
    }

    /** Records a fixture in the ledger, so the next run knows it exists even if what identifies it was edited. */
    private function remember(string $key, int $id, bool $created): void
    {
        $this->store->update(self::LEDGER, fn ($ledger) => [...(array) $ledger, $key => ['id' => $id, 'version' => self::VERSION]], []);
        if ($created) {
            $this->added[] = $key;
        }
    }

    private function ledgerId(string $key): ?int
    {
        return $this->store->get(self::LEDGER, [])[$key]['id'] ?? null;
    }

    /** A team this person owns, by name: how a team seeded earlier is found again. */
    private function ownedTeam(User $owner, string $name): ?Organisation
    {
        return Organisation::query()->where('name', $name)
            ->whereHas('members', fn ($query) => $query->where('users.id', $owner->id)->where('organisation_user.role', OrganisationRole::Owner->value))
            ->oldest('id')->first();
    }

    private function ensureTeam(string $key, User $owner, string $name, bool $personal = false): array
    {
        $team = $this->ownedTeam($owner, $name);
        $created = ! $team;
        $team ??= app(OrganisationService::class)->create($owner, $name, personal: $personal);
        $this->remember("team:{$key}", $team->id, $created);

        return [$team, $created];
    }

    /**
     * The scheduler is off in a demo, so the sweep that reads each Jira ticket's status and assignee never runs.
     * Reading them once here keeps the task lists, header and details telling the same story from the first visit.
     */
    private function readTickets(): void
    {
        Task::query()->where('source', Task::SOURCE_JIRA)->whereNotNull('external_id')->with('project.organisation', 'creator')->get()
            ->each(function (Task $task) {
                try {
                    app(JiraTicketStatus::class)->refresh($task);
                } catch (\Throwable $e) {
                    $this->warnings[] = "Ticket {$task->external_id} could not be read: {$e->getMessage()}";
                }
            });
    }

    private function people(string $password): void
    {
        $hash = Hash::make($password);

        foreach (DemoWorld::people() as $key => $person) {
            // An account seeded earlier keeps its password and anything its tester changed.
            if ($existing = User::query()->where('email', DemoWorld::email($key))->first()) {
                $this->users[$key] = $existing;
                $this->remember("person:{$key}", $existing->id, false);
                $this->linkGitHub($existing, $person);

                continue;
            }

            $user = User::query()->forceCreate([
                'name' => $person['name'],
                'email' => DemoWorld::email($key),
                'password' => $hash,
            ]);
            $user->forceFill(array_filter([
                'email_verified_at' => now(),
                'github_user_id' => $person['github_id'],
                'github_username' => $person['github'],
                'github_linked_at' => $person['github_id'] ? now() : null,
                'super_admin_at' => ($person['super_admin'] ?? false) ? now() : null,
            ], fn ($value) => $value !== null))->save();

            $this->users[$key] = $user;
            $this->remember("person:{$key}", $user->id, true);
        }
    }

    /** An account seeded before it had a simulated GitHub account gets one, or it couldn't see the repositories it adds. */
    private function linkGitHub(User $user, array $person): void
    {
        if ($person['github_id'] === null || $user->hasLinkedGitHub() || (int) $this->store->get(self::DATASET_VERSION, 1) >= self::VERSION) {
            return;
        }

        $user->forceFill(['github_user_id' => $person['github_id'], 'github_username' => $person['github'], 'github_linked_at' => now()])->save();
        $this->added[] = "{$user->name}'s simulated GitHub account";
    }

    private function teams(): void
    {
        $organisations = app(OrganisationService::class);

        [$this->team, $created] = $this->ensureTeam('main', $this->users['chris'], DemoWorld::TEAM);
        $approvers = collect(DemoWorld::people())->filter(fn ($p) => ($p['approves'] ?? false) && in_array($p['role'], ['developer', 'reviewer'], true))->keys();
        foreach (DemoWorld::people() as $key => $person) {
            // Only people who aren't members yet: a role a tester changed, or someone they removed on purpose, stays as it is.
            if ($key !== 'chris' && $person['role'] !== null && ($created || ! $this->team->members()->whereKey($this->users[$key]->id)->exists())) {
                $organisations->addMember($this->team, $this->users['chris'], $this->users[$key], OrganisationRole::from($person['role']));
                if (! $created && $approvers->contains($key)) {
                    $this->team->members()->updateExistingPivot($this->users[$key]->id, ['approves_plans' => true]);
                }
            }
        }
        if ($created) {
            $organisations->setApprovers($this->team, $this->users['chris'], $approvers->map(fn ($key) => $this->users[$key]->id)->all());
            app(InvitationService::class)->invite($this->team, $this->users['chris'], DemoWorld::email(DemoWorld::INVITED['email']), OrganisationRole::from(DemoWorld::INVITED['role']));
        }

        [$this->otherTeam, $created] = $this->ensureTeam('other', $this->users['riley'], DemoWorld::OTHER_TEAM);
        if ($created) {
            $organisations->addMember($this->otherTeam, $this->users['riley'], $this->users['chris'], OrganisationRole::Developer);
        }

        // A new account sees the first-run overview of its own personal team.
        $this->ensureTeam('alex', $this->users['alex'], 'Alex Kim', personal: true);
        // A team owner who has just created a team: no repositories, AI provider or members yet.
        $this->ensureTeam('blake', $this->users['blake'], 'Northfield Agency');
        // Part way through setting up: GitHub connected (the simulated fernhill organisation), nothing else yet.
        [$partial, $created] = $this->ensureTeam('jamie', $this->users['jamie'], 'Fernhill Digital');
        if ($created) {
            GitHubInstallation::query()->create([
                'organisation_id' => $partial->id, 'installation_id' => DemoWorld::CLIENT_INSTALLATION, 'account_login' => 'fernhill',
                'account_type' => 'Organization', 'connected_by' => $this->users['jamie']->id,
            ]);
        }
    }

    private function integrations(): void
    {
        foreach ([$this->team, $this->otherTeam] as $team) {
            if (AiCredential::query()->where('organisation_id', $team->id)->exists()) {
                continue;
            }
            AiCredential::query()->create([
                'organisation_id' => $team->id, 'provider' => AiCredential::ANTHROPIC, 'api_key' => 'demo-simulated-key-not-real',
                'key_hint' => 'demo', 'verified_at' => now(), 'created_by' => $team->is($this->team) ? $this->users['chris']->id : $this->users['riley']->id,
            ]);
        }

        foreach (DemoWorld::installationsOf($this->users['chris']) as $id => $installation) {
            if (GitHubInstallation::query()->where('organisation_id', $this->team->id)->where('installation_id', $id)->exists()) {
                continue;
            }
            GitHubInstallation::query()->create([
                'organisation_id' => $this->team->id, 'installation_id' => $id, 'account_login' => $installation['login'],
                'account_type' => $installation['type'], 'connected_by' => $this->users['chris']->id,
            ]);
        }

        foreach (['riley' => $this->otherTeam, 'chris' => $this->otherTeam] as $person => $team) {
            if (GitLabConnection::query()->where('organisation_id', $team->id)->where('user_id', $this->users[$person]->id)->exists()) {
                continue;
            }
            GitLabConnection::query()->create([
                'organisation_id' => $team->id, 'user_id' => $this->users[$person]->id, 'host' => DemoWorld::GITLAB_HOST, 'token' => 'demo-simulated-token',
                'token_hint' => 'demo', 'gitlab_user_id' => 77_100_000 + $this->users[$person]->id, 'gitlab_username' => DemoWorld::people()[$person]['github'],
                'scopes' => ['api'], 'verified_at' => now(),
            ]);
        }

        FigmaConnection::query()->firstOrCreate(['user_id' => $this->users['chris']->id], [
            'figma_user_id' => 'demo', 'name' => DemoWorld::people()['chris']['name'], 'access_token' => 'demo-simulated-token',
            'refresh_token' => 'demo-simulated-token', 'expires_at' => now()->addYears(5),
        ]);

        HostingConnection::query()->where('organisation_id', $this->team->id)->where('provider', 'lifna')->exists() || HostingConnection::query()->create([
            'organisation_id' => $this->team->id, 'provider' => 'lifna', 'credential' => 'demo-simulated-token', 'credential_hint' => 'demo',
            'label' => 'Lifna Cloud (simulated)', 'verified_at' => now(), 'created_by' => $this->users['chris']->id,
        ]);
    }

    private function workflows(): void
    {
        $service = app(WorkflowService::class);
        $chris = $this->users['chris'];
        $this->workflows['default'] = $service->defaultFor($this->team);

        $made = [];
        foreach (WorkflowTemplates::all() as $key => $template) {
            if ($key !== 'standard' && $key !== WorkflowTemplates::CUSTOM) {
                $existing = Workflow::query()->where('organisation_id', $this->team->id)->where('template', $key)->oldest('id')->first();
                $this->workflows[$key] = $existing ?? $service->createFromTemplate($this->team, $chris, $template['name'], $key);
                $made[$key] = ! $existing;
                $this->remember("workflow:{$key}", $this->workflows[$key]->id, ! $existing);
            }
        }

        // A draft waiting to be published, so the builder shows draft and published versions side by side.
        $bugFixes = $this->workflows['bugs'] ?? null;
        if ($bugFixes && ($made['bugs'] ?? false)) {
            $settings = $bugFixes->latestVersion()->firstOrFail()->settings()->toArray();
            $service->saveDraft($bugFixes, $this->users['morgan'], WorkflowSettings::fromArray([...$settings, 'code_review' => [...($settings['code_review'] ?? []), 'check_fix_limit' => 2]]));
        }

        // Automatic check fixes off, so a failed check stays with a person and Fix with Pilot is there to press.
        $byHand = Workflow::query()->whereKey($this->ledgerId('workflow:checks-by-hand'))->where('organisation_id', $this->team->id)->first()
            ?? Workflow::query()->where('organisation_id', $this->team->id)->where('name', 'Checks by hand')->oldest('id')->first();
        if ($added = $byHand === null) {
            $byHand = $service->create($this->team, $chris, 'Checks by hand');
            $settings = $byHand->latestVersion()->firstOrFail()->settings()->toArray();
            $service->update($byHand, $chris, 'Checks by hand', WorkflowSettings::fromArray([...$settings, 'code_review' => [...($settings['code_review'] ?? []), 'fix_failed_checks' => false]]));
        }
        $this->workflows['checks-by-hand'] = $byHand->fresh();
        $this->remember('workflow:checks-by-hand', $byHand->id, $added);

        // A custom workflow where people answer reviews and resolve conflicts themselves, so those states wait on a person.
        $existing = Workflow::query()->whereKey($this->ledgerId('workflow:custom'))->where('organisation_id', $this->team->id)->first()
            ?? Workflow::query()->where('organisation_id', $this->team->id)->where('name', 'Client sites')->oldest('id')->first();
        if ($existing) {
            $this->workflows['custom'] = $existing;
            $this->remember('workflow:custom', $existing->id, false);
            $service->defaultFor($this->otherTeam);

            return;
        }
        $custom = $service->create($this->team, $chris, 'Client sites');
        $settings = $custom->latestVersion()->firstOrFail()->settings()->toArray();
        $service->update($custom, $chris, 'Client sites', WorkflowSettings::fromArray([...$settings,
            'code_review' => [...($settings['code_review'] ?? []), 'answer_reviews' => false, 'resolve_conflicts' => false]]));
        $this->workflows['custom'] = $custom->fresh();
        $this->remember('workflow:custom', $custom->id, true);

        $service->defaultFor($this->otherTeam);
    }

    private function repositories(): void
    {
        $projects = app(ProjectService::class);
        $add = app(ProjectRepositoryService::class);
        $installations = GitHubInstallation::query()->where('organisation_id', $this->team->id)->get()->keyBy('installation_id');

        foreach (array_filter(DemoWorld::repositories(), fn (array $info) => ! ($info['newcomers'] ?? false)) as $name => $info) {
            $owner = Str::before($name, '/');
            $team = $info['provider'] === 'gitlab' ? $this->otherTeam : $this->team;
            $actor = $team->is($this->team) ? $this->users['chris'] : $this->users['riley'];
            // Each team has one place for its repositories; keyed by Git organisation for the scenarios below.
            $this->projects[$owner] ??= $projects->workspaceFor($team, $actor);

            $existing = ProjectRepository::query()->where('full_name', $name)
                ->whereHas('project', fn ($query) => $query->where('organisation_id', $team->id))->oldest('id')->first();
            if ($existing) {
                // Settings a tester changed on a repository seeded earlier stay as they are.
                $this->repositories[$name] = $existing;
                $this->remember("repository:{$name}", $existing->id, false);

                continue;
            }

            $repository = $info['provider'] === 'gitlab'
                ? $add->addFromGitLab($this->projects[$owner], $actor, GitLabConnection::query()->where('organisation_id', $team->id)->where('user_id', $actor->id)->firstOrFail(), $info['id'])
                : $add->add($this->projects[$owner], $actor, $installations[$info['installation']], $info['id']);

            $repository->update(array_filter([
                'hosting_provider' => isset($info['hosting']) ? 'lifna' : null,
                'hosting_site_id' => $info['hosting']['site'] ?? null,
                'hosting_site_name' => $info['hosting']['name'] ?? null,
                'workflow_id' => isset($info['workflow']) ? ($this->workflows[$info['workflow']]->id ?? null) : null,
            ]));

            $this->repositories[$name] = $repository->fresh();
            $this->remember("repository:{$name}", $repository->id, true);
        }

        $this->refreshAccess();
    }

    private function refreshAccess(): void
    {
        app(RepositoryAccess::class)->refresh($this->team);
        app(RepositoryAccess::class)->refresh($this->otherTeam);
    }

    private function jira(): void
    {
        $this->team->jira_cloud_id || $this->team->forceFill([
            'jira_cloud_id' => DemoWorld::JIRA_CLOUD_ID,
            'jira_site_url' => DemoJiraClient::siteUrl(),
            'jira_site_name' => DemoWorld::JIRA_SITE_NAME,
        ])->save();

        foreach (['chris', 'morgan', 'sam'] as $person) {
            if (JiraConnection::query()->where('organisation_id', $this->team->id)->where('user_id', $this->users[$person]->id)->exists()) {
                continue;
            }
            JiraConnection::query()->create([
                'organisation_id' => $this->team->id, 'user_id' => $this->users[$person]->id,
                'access_token' => 'demo-simulated-token', 'refresh_token' => 'demo-simulated-token', 'expires_at' => now()->addYears(5),
            ]);
        }

        $moves = [JiraProjectLink::STAGE_PICKED_UP => DemoWorld::jiraStatusId('In Progress'), JiraProjectLink::STAGE_UAT => DemoWorld::jiraStatusId('UAT')];
        foreach (['PIL' => 'Lifnaio', 'CORE' => 'Lifnaio', 'FERN' => 'fernhill'] as $key => $owner) {
            if (JiraProjectLink::query()->where('project_id', $this->projects[$owner]->id)->where('jira_project_key', $key)->exists()) {
                continue;
            }
            JiraProjectLink::query()->create([
                'project_id' => $this->projects[$owner]->id, 'jira_project_key' => $key, 'purpose' => JiraProjectLink::PURPOSE_WORK,
                // fernhill's tickets go to its own repository: a per-repository override of the team default.
                'default_repository_id' => $owner === 'fernhill' ? collect($this->repositories)->first(fn ($repository, $name) => str_starts_with($name, 'fernhill/'))?->id : null,
                'status_moves' => $moves, 'comment_on_pull_request' => true, 'comment_test_steps' => true,
            ]);
        }
    }

    /**
     * Every scenario starts on its own day so the sidebar's order and the times in each
     * conversation read naturally. A scenario that fails is reported and the rest carry on.
     */
    private function scenarios(Carbon $start): void
    {
        $plan = [
            ['done', 0, 'Finished: PIL-398 merged', 'A finished task: plan, pull request, checks and merge, collapsed into summaries.', 'Chris'],
            ['investigation', 1, 'Investigation only: lifna-pilot #174', 'An investigation-only workflow: Pilot reports findings and nothing is built.', 'Chris'],
            ['westbrook', 2, 'Second team: Westbrook contact form', 'A GitLab task in another team. Chris can switch teams; Lifna members never see it.', 'Riley or Chris'],
            ['ledger', 3, 'Private repository: billing ledger', 'Only people who can read billing-ledger see this task at all.', 'Sam (Taylor and Priya never see it)'],
            ['cloud_api', 4, 'Restricted review: CORE-1290 Cloud API previews', 'Works across lifna-core and lifna-pilot. Sam invited Taylor, who can\'t read lifna-core and gets the restricted screen.', 'Taylor (restricted) or Chris'],
            ['ci', 5, 'Failed checks: PIL-412', 'Checks keep failing and Pilot paused after its automatic fixes. Nothing more is pushed until someone approves its next plan.', 'Chris'],
            ['side_panel', 6, 'Ready to merge: lifna-ui #38', 'Checks pass, Sam approved the pull request and Priya passed testing on the latest commit. Merge it on the simulated GitHub page.', 'Chris'],
            ['testing', 7, 'Waiting for a tester: FERN-71', 'Priya is testing the preview. Sign in as Priya to record a pass or a fail.', 'Priya'],
            ['plan_change', 8, 'Plan changed after approval: PIL-440', 'A change after approval adds a dependency and a table, so the new plan needs a fresh approval.', 'Chris'],
            ['review_request', 9, 'Asked to review a plan: lifna-energy #12', 'Sam asked Chris to review the plan before it is approved.', 'Chris'],
            ['security', 10, 'Security update: FERN-88 Drupal core', 'Started from a critical Dependabot alert by the security updates workflow.', 'Chris'],
            ['questions', 11, 'Pilot has questions: tidy the README', 'Pilot asks two questions before planning. Answer them to get a plan.', 'Chris'],
            // Afternoon additions, so every workflow template, the remaining task states and each failure state are in the data too.
            ['archived', 0, 'Archived: README badges', 'A finished investigation someone archived by hand. Find it under All tasks, Archived, and restore it.', 'Chris', 15],
            ['closed', 2, 'Closed without merging: lifna-ui focus rings', 'The pull request was closed without merging. The task stays open, so the work can carry on.', 'Chris', 15],
            ['build_failed', 3, 'Building failed: lifna-energy tariff import', 'The bug fixes workflow. Writing the change failed, and Pilot offers to try again.', 'Chris', 15],
            ['dependencies', 4, 'Testing after merge: Laravel dependency updates', 'The dependency maintenance workflow tests after merging, so the merged task stays open until someone records a pass.', 'Chris or Priya', 15],
            ['uat_failed', 5, 'Testing failed: lifna-ui table sorting', 'Priya failed the test with a note, and the task went back to Pilot to fix.', 'Chris', 15],
            ['retest', 6, 'Retest needed: lifna-ui empty states', 'Priya passed the test, then Pilot pushed another commit, so the pass no longer counts and testing is offered again.', 'Chris or Priya', 15],
            ['conflict', 7, 'Merge conflicts: lifna-pilot audit log filters', 'The custom Client sites workflow leaves conflicts to people. Resolve them on the simulated GitHub page, or ask Pilot to.', 'Chris', 15],
            ['changes', 8, 'Changes requested in code review: lifna-pilot export button', 'Sam asked for changes on the pull request. The Client sites workflow waits for a person rather than answering reviews automatically.', 'Chris', 15],
            ['journey', 12, 'The main journey: PIL-431 UAT results', 'Across lifna-pilot and lifna-ui, plan version 2 waiting for approval. Its Figma design has changed since. Update or keep the plan, then approve it and follow the whole journey live.', 'Chris'],
            ['monitoring_canonical', 6, 'Monitoring: a merged fix waiting to be checked', 'Product pages named the staging site. The fix is merged, and its finding waits for the next check to confirm it. Open the finding under Monitoring and press Check again.', 'Chris', 14],
            ['monitoring_search', 12, 'Monitoring: a finding with a task under way', 'New lots stopped reaching search. The task started from its finding has a plan waiting for approval, and each keeps its own status.', 'Chris', 15],
            ['checks_by_hand', 9, 'A failed check to fix: lifna-energy tariff rounding', 'The Checks by hand workflow has automatic fixes off, so the failing check waits for a person. Read its log, then press Fix with Pilot.', 'Chris', 15],
        ];

        foreach ($plan as $row) {
            [$key, $day, $title, $what, $persona] = $row;
            $at = $start->copy()->addDays($day)->setTime($row[5] ?? 9 + ($day % 3), 10 * ($day % 5));

            // Already here, from this ledger or found by its ticket or title: kept exactly as testers left it.
            if ($existing = $this->existingScenario($key)) {
                $this->remember("scenario:{$key}", $existing->id, false);
                $this->scenarios[] = ['key' => $key, 'title' => $title, 'what' => $what, 'persona' => $persona, 'task_id' => $existing->id];

                continue;
            }

            try {
                // One transaction each: a scenario that fails leaves nothing half built, and the others carry on.
                $task = DB::transaction(fn () => DemoClock::travel($at, function () use ($key) {
                    // Grants older than a day don't count (A49), and the pretend clock moves a day for each scenario.
                    $this->refreshAccess();

                    $task = $this->{'scenario'.Str::studly($key)}();
                    $this->remember("scenario:{$key}", $task->id, true);

                    return $task;
                }));
                $this->scenarios[] = ['key' => $key, 'title' => $title, 'what' => $what, 'persona' => $persona, 'task_id' => $task->id];
            } catch (\Throwable $e) {
                report($e);
                $this->warnings[] = "{$title}: {$e->getMessage()}";
            }
        }
    }

    /**
     * What identifies each scenario's task, so a preview seeded before the ledger existed is matched rather than
     * given a second copy: its Jira ticket, its GitHub or GitLab issue, its vulnerability, or the title the scenario
     * gave it.
     */
    private function existingScenario(string $key): ?Task
    {
        $tasks = Task::query()->whereIn('project_id', collect($this->projects)->pluck('id'));

        if (($id = $this->ledgerId("scenario:{$key}")) && ($task = (clone $tasks)->whereKey($id)->first())) {
            return $task;
        }

        $jira = ['done' => 'PIL-398', 'cloud_api' => 'CORE-1290', 'ci' => 'PIL-412', 'testing' => 'FERN-71', 'plan_change' => 'PIL-440', 'journey' => 'PIL-431'];
        $issues = ['side_panel' => [Task::SOURCE_GITHUB_ISSUE, 'Lifnaio/lifna-ui', 38], 'review_request' => [Task::SOURCE_GITHUB_ISSUE, 'Lifnaio/lifna-energy', 12], 'westbrook' => [Task::SOURCE_GITLAB_ISSUE, 'westbrook/brochure-site', 7]];
        $titles = [
            'investigation' => 'Why do overnight plans sometimes time out?', 'ledger' => 'Round VAT per line, not per invoice', 'questions' => 'Tidy the README install steps',
            'archived' => 'Which README badges still work?', 'closed' => 'Thicker focus rings on dark buttons', 'build_failed' => 'Tariff import skips the last row',
            'dependencies' => 'Monthly Laravel dependency updates', 'uat_failed' => 'Sort the members table by any column', 'retest' => 'Friendlier empty states in tables',
            'monitoring_canonical' => 'Use the live address in canonical links', 'monitoring_search' => 'Index new lots again',
            'checks_by_hand' => 'Round tariff rates to four decimal places', 'conflict' => 'Filter the audit log by person', 'changes' => 'Move the export button into the toolbar',
        ];

        return match (true) {
            isset($jira[$key]) => (clone $tasks)->where('source', Task::SOURCE_JIRA)->where('external_id', $jira[$key])->oldest('id')->first(),
            isset($issues[$key]) => isset($this->repositories[$issues[$key][1]])
                ? (clone $tasks)->where('source', $issues[$key][0])->where('external_id', $issues[$key][1].'#'.$issues[$key][2])->oldest('id')->first()
                : null,
            $key === 'security' => isset($this->repositories['fernhill/fernhill-drupal'])
                ? Task::query()->find(RepositoryVulnerability::query()->where('project_repository_id', $this->repositories['fernhill/fernhill-drupal']->id)->where('package', 'drupal/core')->value('task_id'))
                : null,
            isset($titles[$key]) => (clone $tasks)->where('title', $titles[$key])->oldest('id')->first(),
            default => null,
        };
    }

    private function scenarioDone(): Task
    {
        $task = $this->jiraTask('PIL-398', 'chris');
        $this->approveLatest($task, 'chris');
        DemoClock::later(30);
        $this->markReady($task->fresh());
        $run = app(TaskTesting::class)->request($task->fresh(), $this->users['chris'], $this->users['priya'], false);
        DemoClock::later(40);
        app(TaskTesting::class)->record($run->fresh(), $this->users['priya'], true, null);
        DemoClock::later(20);
        $this->merge($task, 'chris');
        $this->jiraClient()->moveTo('PIL-398', 'Done');

        return $task;
    }

    private function scenarioInvestigation(): Task
    {
        $repository = $this->repositories['Lifnaio/lifna-pilot'];

        return app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['chris'], 'Why do overnight plans sometimes time out?',
            "Overnight plans for large repositories sometimes stop with a timeout. Find out why, and what we could change. Don't change any code yet.",
            $repository, workflow: $this->workflows['investigation'] ?? null);
    }

    private function scenarioWestbrook(): Task
    {
        $repository = $this->repositories['westbrook/brochure-site'];
        $task = app(GitLabIssueImporter::class)->import($repository->project, $this->users['riley'], $repository, 7);
        $this->approveLatest($task, 'riley');

        return $task;
    }

    private function scenarioLedger(): Task
    {
        $task = app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['sam'], 'Round VAT per line, not per invoice',
            "Invoices round VAT on the total, but HMRC guidance for our customers says per line. Change the ledger to round each line and keep old invoices as they were.\n\nAcceptance criteria\n1. New invoices round per line.\n2. Issued invoices are unchanged.",
            $this->repositories['Lifnaio/billing-ledger']);
        $this->approveLatest($task, 'sam');

        return $task;
    }

    private function scenarioCloudApi(): Task
    {
        $task = $this->jiraTask('CORE-1290', 'sam', also: ['Lifnaio/lifna-pilot']);
        $this->approveLatest($task, 'sam');
        app(TaskCollaborators::class)->add($task->fresh(), $this->users['sam'], $this->users['taylor'], 'Could you look over the Pilot side of this?');

        return $task;
    }

    private function scenarioCi(): Task
    {
        $settings = app(WorkflowService::class)->currentVersionFor($this->repositories['Lifnaio/lifna-pilot'])->settings();
        $limit = $settings->checkFixLimit;
        $github = app(DemoGitHubApp::class);

        // The first push and every automatic fix fail the same check, so Pilot stops at the workflow's limit and asks.
        $github->failNextPush('Lifnaio/lifna-pilot', '*', ['Pest (MySQL 8)'], $limit + 1);

        $task = $this->jiraTask('PIL-412', 'chris', also: ['Lifnaio/lifna-ui']);
        $this->approveLatest($task, 'chris');
        $this->store->forget('gh:fail-next:Lifnaio/lifna-pilot:*');

        return $task;
    }

    private function scenarioChecksByHand(): Task
    {
        app(DemoGitHubApp::class)->failNextPush('Lifnaio/lifna-energy', '*', ['Pest (SQLite)'], 1);

        $task = app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['chris'], 'Round tariff rates to four decimal places',
            "Imported tariff rates keep every decimal the supplier sends, so two equal tariffs can compare as different. Round to four decimal places on import.\n\nAcceptance criteria\n1. Imported rates have four decimal places.\n2. Rates already stored are unchanged.",
            $this->repositories['Lifnaio/lifna-energy'], workflow: $this->workflows['checks-by-hand'] ?? null);
        $this->approveLatest($task, 'chris');
        $this->store->forget('gh:fail-next:Lifnaio/lifna-energy:*');

        return $task;
    }

    private function scenarioSidePanel(): Task
    {
        $repository = $this->repositories['Lifnaio/lifna-ui'];
        $task = app(GitHubIssueImporter::class)->import($repository->project, $this->users['chris'], $repository, 38);
        $this->approveLatest($task, 'chris');
        $task = $task->fresh();
        $this->markReady($task);
        DemoClock::later(25);
        // An approval with no comment, as most are: nothing for Pilot to answer.
        $this->review($task, 'sam', 'approve', '');
        // The workflow tests before merging, so it is ready only once Priya passes the latest commit.
        DemoClock::later(20);
        $run = app(TaskTesting::class)->request($task->fresh(), $this->users['chris'], $this->users['priya'], false);
        DemoClock::later(35);
        app(TaskTesting::class)->record($run->fresh(), $this->users['priya'], true, null);

        return $task;
    }

    private function scenarioTesting(): Task
    {
        $task = $this->jiraTask('FERN-71', 'chris');
        $this->approveLatest($task, 'chris');
        DemoClock::later(30);
        $task = $task->fresh();
        app(TaskTesting::class)->request($task, $this->users['chris'], $this->users['priya']);

        return $task;
    }

    private function scenarioPlanChange(): Task
    {
        $task = $this->jiraTask('PIL-440', 'chris');
        $this->approveLatest($task, 'chris');
        DemoClock::later(20);
        app(TaskService::class)->sendMessage($task->fresh(), $this->users['chris'],
            'Testers also want the export to include screenshots they attached. Please store results in their own table so we can add more fields later, and use a CSV library rather than writing the format by hand.');

        return $task;
    }

    private function scenarioReviewRequest(): Task
    {
        $repository = $this->repositories['Lifnaio/lifna-energy'];
        $task = app(GitHubIssueImporter::class)->import($repository->project, $this->users['sam'], $repository, 12);
        $plan = $task->fresh()->plans()->reorder('id', 'desc')->first();
        if ($plan) {
            app(PlanReviewers::class)->ask($plan, $this->users['sam'], $this->users['chris']);
        }

        return $task;
    }

    private function scenarioSecurity(): Task
    {
        $repository = $this->repositories['fernhill/fernhill-drupal'];
        app(SecurityUpdates::class)->scan($repository, $this->users['chris']);
        app(SecurityUpdates::class)->scan($this->repositories['Lifnaio/lifna-pilot'], $this->users['chris']);

        $vulnerability = RepositoryVulnerability::query()->where('project_repository_id', $repository->id)->where('package', 'drupal/core')->firstOrFail();
        if ($vulnerability->task_id) {
            return Task::query()->findOrFail($vulnerability->task_id);
        }

        return app(SecurityUpdates::class)->start($vulnerability, $this->users['chris']);
    }

    private function scenarioQuestions(): Task
    {
        return app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['chris'], 'Tidy the README install steps',
            'Tidy the README install steps.', $this->repositories['Lifnaio/lifna-pilot']);
    }

    private function scenarioJourney(): Task
    {
        $task = $this->jiraTask('PIL-431', 'chris', also: ['Lifnaio/lifna-ui']);
        $plan = $task->fresh()->plans()->reorder('id', 'desc')->first();
        DemoClock::later(15);
        app(PlanService::class)->requestChanges($plan, $this->users['chris'], 'Store the tested commit with each result, and keep the tester picker to people who can open every repository.');

        return $task;
    }

    private function scenarioArchived(): Task
    {
        $task = app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['chris'], 'Which README badges still work?',
            'Check which badges in the README still point at working services, and list the ones to remove. No code changes.',
            $this->repositories['Lifnaio/lifna-pilot'], workflow: $this->workflows['investigation'] ?? null);
        $this->approveLatest($task, 'chris');
        DemoClock::later(30);
        app(TaskArchive::class)->archive($task->fresh(), $this->users['chris']);

        return $task;
    }

    private function scenarioClosed(): Task
    {
        $task = app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['chris'], 'Thicker focus rings on dark buttons',
            "Focus rings on dark buttons are hard to see. Make them thicker in dark mode only.\n\nAcceptance criteria\n1. Dark buttons show a 3px focus ring.\n2. Light mode is unchanged.", $this->repositories['Lifnaio/lifna-ui']);
        $this->approveLatest($task, 'chris');
        DemoClock::later(45);
        $leg = $task->fresh();
        $at = now()->toIso8601String();
        app(DemoGitHubApp::class)->changePullRequest($leg->repository->full_name, $leg->pull_request_number, fn (array $pr) => [...$pr, 'state' => 'closed', 'merged' => false, 'closed_at' => $at]);
        app(PullRequestSync::class)->closed((int) $leg->repository->github_repository_id, (int) $leg->pull_request_number, false, $at, DemoWorld::people()['sam']['github']);

        return $task;
    }

    private function scenarioBuildFailed(): Task
    {
        $task = app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['chris'], 'Tariff import skips the last row',
            "The tariff CSV import drops the final row when the file has no trailing newline. Fix it and add a test.\n\nAcceptance criteria\n1. Every row is imported, with or without a trailing newline.",
            $this->repositories['Lifnaio/lifna-energy'], workflow: $this->workflows['bugs'] ?? null);
        // The simulated implementer fails its next build, as a real one does when the workspace or the model gives out.
        $this->store->put(DemoPlanImplementer::FAIL_NEXT, true);
        $this->approveLatest($task, 'chris');
        $this->store->forget(DemoPlanImplementer::FAIL_NEXT);

        return $task;
    }

    private function scenarioDependencies(): Task
    {
        $task = app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['chris'], 'Monthly Laravel dependency updates',
            "Update Composer and npm dependencies within their current major versions, and run the full test suite.\n\nAcceptance criteria\n1. No major version changes.\n2. composer audit is clean.",
            $this->repositories['Lifnaio/lifna-pilot'], workflow: $this->workflows['dependencies'] ?? null);
        $this->approveLatest($task, 'chris');
        DemoClock::later(60);
        $this->merge($task, 'chris');

        return $task;
    }

    private function scenarioUatFailed(): Task
    {
        $task = $this->testedTask('Sort the members table by any column', "Let people sort the members table by name, role or last active. Keep the current order as the default.\n\nAcceptance criteria\n1. Each column header sorts.\n2. The sort is announced to screen readers.");
        DemoClock::later(50);
        $run = $task->fresh()->testRuns()->firstOrFail();
        app(TaskTesting::class)->record($run, $this->users['priya'], false, 'Sorting by last active puts people who never signed in at the top. They should go to the bottom.');

        return $task;
    }

    private function scenarioRetest(): Task
    {
        $task = $this->testedTask('Friendlier empty states in tables', "Tables with no rows show a bare \"No results\". Use the shared empty state with a short reason and, where there is one, the next action.\n\nAcceptance criteria\n1. Every table uses the shared empty state.");
        DemoClock::later(40);
        app(TaskTesting::class)->record($task->fresh()->testRuns()->firstOrFail(), $this->users['priya'], true, null);
        DemoClock::later(30);
        // A follow-up commit after the pass: the preview Priya tested is gone, so Pilot asks for a retest.
        app(TaskService::class)->sendMessage($task->fresh(), $this->users['chris'], 'Use "Nothing here yet" as the heading on the members table, then push it.', fixAndPush: true);
        // Testing is offered once the new commit's checks have finished.
        DemoClock::later(20);
        $this->markReady($task->fresh());

        return $task;
    }

    private function scenarioConflict(): Task
    {
        $task = $this->clientSitesTask('Filter the audit log by person', "Let admins filter the audit log by the person who acted, alongside the existing date and action filters.\n\nAcceptance criteria\n1. The person filter lists team members.\n2. Filters combine.");
        DemoClock::later(90);
        // Someone merged a change to the same files on main, so GitHub reports conflicts the next time Pilot looks.
        app(DemoGitHubApp::class)->changePullRequest($task->repository->full_name, $task->pull_request_number, fn (array $pr) => [...$pr, 'conflicted' => true]);
        app(PullRequestSync::class)->refresh($task->fresh());

        return $task;
    }

    private function scenarioChanges(): Task
    {
        $task = $this->clientSitesTask('Move the export button into the toolbar', "The export button sits below the table where people miss it. Move it into the table toolbar beside the filters.\n\nAcceptance criteria\n1. Export is in the toolbar.\n2. It keeps its keyboard shortcut.");
        DemoClock::later(60);
        $this->review($task->fresh(), 'sam', 'request_changes', 'Please keep a text label on the button. An icon on its own is too easy to miss.');

        return $task;
    }

    private function scenarioMonitoringCanonical(): Task
    {
        $task = app(TaskService::class)->create($this->projects['fernhill'], $this->users['chris'], 'Use the live address in canonical links',
            "Monitoring found 212 product pages whose canonical address is the staging site. Use the address of the site being viewed.\n\nAcceptance criteria\n1. Product pages name the live address on Production.\n2. Staging pages aren't changed.",
            $this->repositories['fernhill/fernhill-drupal'], workflow: $this->workflows['default']);
        $this->approveLatest($task, 'chris');
        DemoClock::later(40);
        $this->markReady($task->fresh());
        $this->merge($task, 'chris');

        return $task;
    }

    private function scenarioMonitoringSearch(): Task
    {
        return app(TaskService::class)->create($this->projects['fernhill'], $this->users['chris'], 'Index new lots again',
            "Monitoring found 386 lots waiting to be indexed since last night. Solr answers: unknown field \"ss_reserve_status\".\n\nAcceptance criteria\n1. Nothing is left waiting to be indexed.\n2. A search for \"longcase clock\" finds lot 2207.",
            $this->repositories['fernhill/saltmarsh-auctions'], workflow: $this->workflows['default']);
    }

    private function clientSitesTask(string $title, string $description): Task
    {
        $task = app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['chris'], $title, $description,
            $this->repositories['Lifnaio/lifna-pilot'], workflow: $this->workflows['custom'] ?? null);
        $this->approveLatest($task, 'chris');
        DemoClock::later(30);
        $this->markReady($task->fresh());

        return $task->fresh();
    }

    /** A lifna-ui task under the UAT-before-merge workflow, built and handed to Priya to test. */
    private function testedTask(string $title, string $description): Task
    {
        $task = app(TaskService::class)->create($this->projects['Lifnaio'], $this->users['chris'], $title, $description,
            $this->repositories['Lifnaio/lifna-ui'], workflow: $this->workflows['uat-before'] ?? null);
        $this->approveLatest($task, 'chris');
        DemoClock::later(30);
        $this->markReady($task->fresh());
        app(TaskTesting::class)->request($task->fresh(), $this->users['chris'], $this->users['priya'], false);

        return $task;
    }

    // Steps shared by the scenarios.

    /** @param  list<string>  $also */
    private function jiraTask(string $key, string $person, array $also = []): Task
    {
        $ticket = DemoWorld::jiraTickets()[$key];
        $primary = $this->repositories[$ticket['repositories'][0]];
        $connection = JiraConnection::query()->where('organisation_id', $this->team->id)->where('user_id', $this->users[$person]->id)->firstOrFail();

        $task = app(JiraIssueImporter::class)->import($primary->project, $this->users[$person], $connection, $primary, $key);
        if (! $task) {
            throw new RuntimeException("Could not import {$key}.");
        }

        $repositories = app(TaskRepositories::class);
        foreach ($also as $name) {
            $repositories->add($task->fresh(), $this->repositories[$name], $this->users[$person]);
        }

        $this->jiraClient()->assign($key, $person);

        return $task->fresh();
    }

    private function approveLatest(Task $task, string $person): void
    {
        $plan = $task->fresh()->plans()->reorder('id', 'desc')->first();
        if (! $plan || $plan->status !== TaskPlan::STATUS_PROPOSED) {
            throw new RuntimeException("{$task->title} has no plan to approve.");
        }

        DemoClock::later(12);
        app(PlanService::class)->approve($plan, $this->users[$person]);
    }

    private function merge(Task $task, string $person): void
    {
        $github = app(DemoGitHubApp::class);
        foreach ($task->fresh()->legs() as $leg) {
            if (! $leg->pull_request_number || $leg->repository->isGitLab()) {
                continue;
            }
            $name = $leg->repository->full_name;
            $at = now()->toIso8601String();
            $login = DemoWorld::people()[$person]['github'];
            $github->changePullRequest($name, $leg->pull_request_number, fn (array $pr) => [...$pr, 'state' => 'closed', 'merged' => true, 'merged_at' => $at, 'merged_by' => $login, 'draft' => false]);
            app(PullRequestSync::class)->closed((int) $leg->repository->github_repository_id, (int) $leg->pull_request_number, true, $at, $login);
        }
    }

    private function markReady(Task $task): void
    {
        foreach ($task->legs() as $leg) {
            if ($leg->pull_request_number && ! $leg->repository->isGitLab()) {
                app(DemoGitHubApp::class)->changePullRequest($leg->repository->full_name, $leg->pull_request_number, fn (array $pr) => [...$pr, 'draft' => false]);
                app(PullRequestSync::class)->draftChanged((int) $leg->repository->github_repository_id, (int) $leg->pull_request_number, false);
            }
        }
    }

    private function review(Task $task, string $person, string $state, string $body): void
    {
        $name = $task->repository->full_name;
        $login = DemoWorld::people()[$person]['github'];
        $review = ['id' => $this->store->next('gh:review-id', 5_000_001), 'state' => $state === 'approve' ? 'APPROVED' : 'CHANGES_REQUESTED', 'body' => $body, 'login' => $login, 'comments' => [], 'submitted_at' => now()->toIso8601String()];
        app(DemoGitHubApp::class)->changePullRequest($name, $task->pull_request_number, fn (array $pr) => [...$pr, 'reviews' => [...($pr['reviews'] ?? []), $review]]);
        app(PullRequestFeedback::class)->review([
            'action' => 'submitted',
            'review' => ['id' => $review['id'], 'state' => strtolower($review['state']), 'body' => $body, 'user' => ['login' => $login, 'type' => 'User'], 'author_association' => 'MEMBER', 'submitted_at' => $review['submitted_at']],
            'repository' => ['id' => (int) $task->repository->github_repository_id],
            'pull_request' => ['number' => $task->pull_request_number, 'head' => ['ref' => $task->branch]],
        ]);
    }

    private function jiraClient(): DemoJiraClient
    {
        return app(DemoJiraClient::class);
    }
}
