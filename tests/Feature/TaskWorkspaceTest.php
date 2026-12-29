<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\TaskPlan;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Tasks\PlanSections;
use App\Services\Tasks\TaskLifecycle;
use App\Services\Tasks\TaskRepositories;
use App\Services\Tasks\TaskWorkspace;
use App\Services\Workflows\WorkflowService;
use App\Services\Workflows\WorkflowSettings;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/** @return array{User, Organisation, Project, ProjectRepository} */
function workspaceTeam(OrganisationRole $role = OrganisationRole::Developer, string $name = 'acme/shop'): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => $name]);

    return [$user, $organisation, $project, $repository];
}

/** Queues the agent's replies and returns the requests sent to Claude. */
function workspaceClaude(string ...$replies): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler(array_map(fn (string $text) => new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 120, 'output_tokens' => 80, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ])), $replies)));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function workspaceTask(Project $project, ProjectRepository $repository, ?User $creator, string $title, string $status = Task::STATUS_IMPLEMENTING): Task
{
    return Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'created_by' => $creator?->id, 'title' => $title, 'status' => $status]);
}

test('the sidebar opens on my tasks and remembers the list I choose', function () {
    [$sam, $organisation, $project, $repository] = workspaceTeam();
    $alex = User::factory()->create();
    $organisation->members()->attach($alex->id, ['role' => OrganisationRole::Developer]);
    $open = workspaceTask($project, $repository, $sam, 'Mine to build');
    $next = workspaceTask($project, $repository, $sam, 'My other one');
    workspaceTask($project, $repository, $alex, 'Alex is building');
    workspaceTask($project, $repository, $sam, 'Shipped last week', Task::STATUS_MERGED);
    $shared = workspaceTask($project, $repository, $alex, 'Shared with me');
    $shared->collaborators()->attach($sam->id, ['added_by' => $alex->id]);

    $tasks = fn (string $html) => substr($html, strpos($html, 'data-sidebar-tasks'), strpos($html, 'data-sidebar-secondary') - strpos($html, 'data-sidebar-tasks'));

    $mine = $tasks($this->actingAs($sam)->get(route('projects.tasks.show', [$project, $open]))->assertOk()->getContent());
    expect($mine)->toContain('Mine to build')->toContain('Shared with me')
        ->not->toContain('Alex is building')->not->toContain('Shipped last week');

    $all = $tasks($this->get(route('projects.tasks.show', [$project, $open, 'scope' => TaskWorkspace::ALL]))->getContent());
    expect($all)->toContain('Mine to build')->toContain('Alex is building')->not->toContain('Shipped last week');

    // The choice sticks without the query string, so moving between tasks doesn't reset it.
    expect($tasks($this->get(route('projects.tasks.show', [$project, $next]))->getContent()))->toContain('Alex is building');

    $done = $tasks($this->get(route('projects.tasks.show', [$project, $open, 'scope' => TaskWorkspace::COMPLETED]))->getContent());
    expect($done)->toContain('Shipped last week')->not->toContain('Mine to build');

    // Anything else in the query string is ignored and the last real choice stays.
    expect($tasks($this->get(route('projects.tasks.show', [$project, $open, 'scope' => 'everything']))->getContent()))->toContain('Shipped last week');
});

test('the sidebar\'s list picker and repository button are the shared control, and each list is a link that keeps you on the page', function () {
    [$sam, , $project, $shop] = workspaceTeam();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/docs']);
    $task = workspaceTask($project, $shop, $sam, 'Fix VAT rounding');

    $html = $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task, 'scope' => 'feedback']))->assertOk()->getContent();

    foreach (['task-scope-button', 'task-repository-button'] as $id) {
        expect($html)->toMatch('/<button[^>]*data-lifna-field-trigger[^>]*id="'.$id.'"/');
    }
    foreach (TaskWorkspace::SCOPES as $key => $label) {
        expect($html)->toContain('href="'.route('projects.tasks.show', [$project, $task, 'scope' => $key]).'"');
    }
    expect($html)->toContain('<span class="sr-only">, choose which tasks to show</span>');
});

test('the sidebar narrows to one repository, remembers it, and never offers another team\'s', function () {
    [$sam, $organisation, $project, $shop] = workspaceTeam();
    $docs = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/docs']);
    [, , $otherProject, $secret] = workspaceTeam(OrganisationRole::Owner, 'rival/secret');
    workspaceTask($project, $shop, $sam, 'Fix VAT rounding');
    $open = workspaceTask($project, $docs, $sam, 'Read the old guide');
    $next = workspaceTask($project, $docs, $sam, 'Print the guide');
    workspaceTask($project, $docs, $sam, 'Write the guide', Task::STATUS_PLAN_READY);

    $tasks = fn (string $html) => substr($html, strpos($html, 'data-sidebar-tasks'), strpos($html, 'data-sidebar-secondary') - strpos($html, 'data-sidebar-tasks'));

    $page = $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $open]))->assertOk()
        ->assertSee('data-task-repository', false)->assertSee('acme/docs')->assertDontSee('rival/secret');
    expect($tasks($page->getContent()))->toContain('Fix VAT rounding')->toContain('Write the guide');

    $page->assertDontSee('data-repository-filtered', false)->assertSee('aria-label="Repository: every repository"', false);

    $narrowed = $this->get(route('projects.tasks.show', [$project, $open, 'repo' => $docs->id]))
        ->assertSee('data-repository-filtered', false)->assertSee('aria-label="Repository: acme/docs"', false);
    expect($tasks($narrowed->getContent()))->toContain('Write the guide')->not->toContain('Fix VAT rounding');
    // It stays chosen between tasks, and the bell still counts everything that needs me.
    expect($tasks($this->get(route('projects.tasks.show', [$project, $next]))->getContent()))->not->toContain('Fix VAT rounding');

    // Another team's repository narrows nothing; "Every repository" clears the choice.
    expect($tasks($this->get(route('projects.tasks.show', [$project, $open, 'repo' => $secret->id]))->getContent()))->toContain('Fix VAT rounding');
    $this->get(route('projects.tasks.show', [$project, $open, 'repo' => $docs->id]));
    expect($tasks($this->get(route('projects.tasks.show', [$project, $open, 'repo' => '']))->getContent()))->toContain('Fix VAT rounding')->toContain('Write the guide');
});

test('the sidebar leads with the pages, and lists tasks only beside a task', function () {
    [$sam, , $project, $repository] = workspaceTeam(OrganisationRole::Owner);
    $task = workspaceTask($project, $repository, $sam, 'Plan to look at', Task::STATUS_PLAN_READY);
    $sidebar = function (string $url) {
        $html = $this->get($url)->assertOk()->getContent();

        return substr($html, strpos($html, 'data-sidebar-tools'), strpos($html, 'id="account-menu') - strpos($html, 'data-sidebar-tools'));
    };

    $this->actingAs($sam);
    $page = $sidebar(route('projects.tasks.show', [$project, $task]));
    expect(strip_tags($page))->toMatch('/New task.*Overview.*Needs you.*All tasks.*Tickets.*Repositories.*Radar.*Active tasks.*Plan to look at.*Settings/s')
        ->not->toContain('Workflows')->not->toContain('Super admin');
    // The rail drops the count, so the same link carries the mark.
    expect($page)->toContain('data-rail-alert="true"')->toContain('data-sidebar-tasks data-sidebar-hide')
        ->toContain(e(route('projects.tickets', $project)));

    foreach ([route('dashboard'), route('tasks.index', ['scope' => 'all']), route('repositories.index'), route('radar'), route('projects.tickets', $project), route('tasks.new')] as $url) {
        expect($sidebar($url))->toContain('data-sidebar-pages')->toContain('data-rail-alert="true"')->not->toContain('data-sidebar-tasks');
    }

    // Each of the two task links marks itself as the current page, never both.
    $current = fn (string $html) => preg_match_all('/<a[^>]*aria-current="page"[^>]*>.*?<\/a>/s', substr($html, 0, strpos($html, 'data-sidebar-secondary')), $links) ? trim(preg_replace('/\s+/', ' ', strip_tags(implode('|', $links[0])))) : '';
    expect($current($sidebar(route('tasks.index', ['scope' => 'all']))))->toBe('All tasks')
        ->and($current($sidebar(route('tasks.index', ['scope' => 'feedback']))))->toStartWith('Needs you');
});

test('the sidebar offers Tickets only to people who can start a task, once there is a repository', function () {
    [$owner, $organisation, $project, $repository] = workspaceTeam(OrganisationRole::Owner);
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $link = 'href="'.route('projects.tickets', $project).'"';

    $this->actingAs($viewer)->get(route('radar'))->assertOk()->assertDontSee($link, false);
    $this->actingAs($owner)->get(route('radar'))->assertOk()->assertSee($link, false);

    $repository->delete();
    $this->get(route('radar'))->assertOk()->assertDontSee($link, false);
});

test('awaiting my feedback lists only what needs me, and the bell counts it whichever list is showing', function () {
    [$sam, $organisation, $project, $repository] = workspaceTeam(OrganisationRole::Owner);
    $alex = User::factory()->create();
    $organisation->members()->attach($alex->id, ['role' => OrganisationRole::Developer]);
    workspaceTask($project, $repository, $alex, 'Plan from Alex', Task::STATUS_PLAN_READY);
    workspaceTask($project, $repository, $sam, 'Still building');

    $items = app(TaskWorkspace::class)->items($sam, $organisation, TaskWorkspace::FEEDBACK);
    expect($items->pluck('task.title')->all())->toBe(['Plan from Alex']);

    // My tasks doesn't list a teammate's task, but the plan still waits on me as an approver.
    $this->actingAs($sam)->get(route('dashboard', ['scope' => TaskWorkspace::COMPLETED]))
        ->assertSee('aria-label="1 task needs you"', false)
        ->assertSee('data-needs-you-count="1"', false);
});

test('the task lists never show another team\'s tasks or repositories', function () {
    [$sam, , $project, $repository] = workspaceTeam();
    [$other, $otherOrganisation, $otherProject, $otherRepository] = workspaceTeam(OrganisationRole::Owner, 'rival/secret');
    workspaceTask($project, $repository, $sam, 'Our work');
    workspaceTask($otherProject, $otherRepository, $other, 'Their secret work');

    foreach ([TaskWorkspace::MINE, TaskWorkspace::ALL, TaskWorkspace::FEEDBACK, TaskWorkspace::COMPLETED] as $scope) {
        $this->actingAs($sam)->get(route('tasks.index', ['scope' => $scope]))->assertOk()
            ->assertDontSee('Their secret work')->assertDontSee('rival/secret');
    }

    // Asking for another team's repository by id narrows nothing and reveals nothing.
    $this->get(route('tasks.index', ['scope' => 'all', 'repository' => $otherRepository->id]))->assertOk()
        ->assertSee('Our work')->assertDontSee('rival/secret');
    $this->get(route('repositories.index'))->assertOk()->assertSee('shop')->assertDontSee('secret');

    // Even asked for the other team outright, the list is read through what this person may see.
    expect(app(TaskWorkspace::class)->items($sam, $otherOrganisation, TaskWorkspace::ALL))->toHaveCount(0)
        ->and(Task::query()->accessibleTo($sam)->pluck('title')->all())->toBe(['Our work']);
});

test('the sidebar lists tasks without a search of its own, and All tasks still searches every task', function () {
    [$sam, $organisation, $project, $shop] = workspaceTeam();
    $alex = User::factory()->create();
    $organisation->members()->attach($alex->id, ['role' => OrganisationRole::Developer]);
    $open = workspaceTask($project, $shop, $sam, 'Fix VAT rounding');
    workspaceTask($project, $shop, $alex, 'Alex shipped VAT', Task::STATUS_MERGED);

    $html = $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $open]))->assertOk()->getContent();
    preg_match('/data-sidebar-tasks.*?data-sidebar-secondary/s', $html, $sidebar);
    expect($sidebar[0])->toContain('Fix VAT rounding')->not->toContain('type="search"');

    $this->get(route('tasks.index', ['scope' => 'all', 'q' => 'vat']))->assertOk()->assertSee('Alex shipped VAT');
});

test('all tasks can be searched by title or ticket and narrowed to one repository', function () {
    [$sam, , $project, $shop] = workspaceTeam();
    $docs = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/docs']);
    workspaceTask($project, $shop, $sam, 'Fix VAT rounding')->update(['external_id' => 'SHOP-12']);
    workspaceTask($project, $docs, $sam, 'Write the guide');

    $this->actingAs($sam)->get(route('tasks.index', ['scope' => 'all', 'q' => 'vat']))->assertOk()
        ->assertSee('Fix VAT rounding')->assertDontSee('data-task-row>Write the guide', false);
    $this->get(route('tasks.index', ['scope' => 'all', 'q' => 'SHOP-12']))->assertSee('Fix VAT rounding');
    expect(app(TaskWorkspace::class)->items($sam, $project->organisation, TaskWorkspace::ALL, null, $docs->id)->pluck('task.title')->all())->toBe(['Write the guide'])
        ->and(app(TaskWorkspace::class)->items($sam, $project->organisation, TaskWorkspace::ALL, '100%')->all())->toBe([]);
});

test('all tasks shows the four lists as tabs with counts, and a table of where each task is and who is next', function () {
    [$sam, $organisation, $project, $shop] = workspaceTeam();
    $alex = User::factory()->create(['name' => 'Alex Rowe']);
    $organisation->members()->attach($alex->id, ['role' => OrganisationRole::Developer]);
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api']);
    $both = workspaceTask($project, $shop, $sam, 'Show VAT everywhere');
    $both->repositories()->attach($api->id, ['primary' => false]);
    $reviewing = workspaceTask($project, $shop, $alex, 'Alex is reviewing', Task::STATUS_PR_OPEN);
    $reviewing->update(['pull_request_number' => 41]);
    workspaceTask($project, $shop, $sam, 'Shipped', Task::STATUS_MERGED);

    $this->actingAs($sam)->get(route('tasks.index', ['scope' => 'all']))->assertOk()
        ->assertSee('data-task-tab="all"', false)
        ->assertSee(', 2 tasks', false)
        ->assertSeeInOrder(['Task', 'Status', 'Waiting on', 'Repositories', 'Updated'])
        ->assertSeeInOrder(['Show VAT everywhere', 'Writing the change', 'Pilot', 'shop, api'], false)
        ->assertSeeInOrder(['Alex is reviewing', 'In review, #41', 'Reviewers'], false)
        ->assertSee('Showing 2 tasks.');

    expect(app(TaskWorkspace::class)->counts($sam, $organisation))
        ->toBe([TaskWorkspace::MINE => 1, TaskWorkspace::FEEDBACK => 0, TaskWorkspace::ALL => 2, TaskWorkspace::COMPLETED => 1, TaskWorkspace::ARCHIVED => 0]);

    // The state filter narrows to one of the four groups; anything else is ignored.
    $this->get(route('tasks.index', ['scope' => 'all', 'state' => 'in_review']))
        ->assertSee('data-task-row="'.$reviewing->id.'"', false)->assertDontSee('data-task-row="'.$both->id.'"', false);
    $this->get(route('tasks.index', ['scope' => 'all', 'state' => 'nonsense']))
        ->assertSee('data-task-row="'.$reviewing->id.'"', false)->assertSee('data-task-row="'.$both->id.'"', false);
    $this->get(route('tasks.index', ['scope' => 'all', 'state' => 'done']))
        ->assertSee('No tasks match');
});

test('all tasks says who holds each task from the reader\'s side, so a plan only an approver can approve is with someone else', function () {
    [$owner, $organisation, $project, $shop] = workspaceTeam(OrganisationRole::Owner);
    $owner->update(['name' => 'Olive Owner']);
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $plan = workspaceTask($project, $shop, $owner, 'Plan the export', Task::STATUS_PLAN_READY);
    $row = 'data-task-row="'.$plan->id.'"';
    $list = fn (User $user, string $state) => $this->actingAs($user)->get(route('tasks.index', ['scope' => 'all', 'state' => $state]))->assertOk();

    $list($owner, 'needs_you')->assertSeeInOrder([$row, 'Needs you', 'Plan to review', 'data-label="Waiting on"', 'You'], false)
        ->assertDontSee('data-task-owner', false)->assertSee('data-clear-filters', false);
    $list($owner, 'in_review')->assertDontSee($row, false);

    $list($viewer, 'needs_you')->assertDontSee($row, false);
    $list($viewer, 'in_review')->assertSeeInOrder([$row, 'started by Olive Owner', 'With someone else', 'Plan to review', 'An approver'], false);

    $this->get(route('projects.tasks.show', [$project, $plan]))->assertOk()
        ->assertSee('data-task-status-line="plan"', false)->assertSee('<span class="font-medium text-fg">With someone else</span> · plan to review', false);
});

test('finished and archived tasks stay findable: Completed keeps merged history, Archived lists the rest, search looks everywhere', function () {
    [$sam, $organisation, $project, $shop] = workspaceTeam();
    $merged = workspaceTask($project, $shop, $sam, 'Shipped VAT export', Task::STATUS_MERGED);
    // Merging archives a task by itself, so Completed must not hide archived ones.
    $merged->update(['archived_at' => now()]);
    $parked = workspaceTask($project, $shop, $sam, 'Parked basket idea', Task::STATUS_PLAN_READY);
    $parked->update(['archived_at' => now()]);
    workspaceTask($project, $shop, $sam, 'Open checkout work');

    $this->actingAs($sam)->get(route('tasks.index', ['scope' => 'completed']))->assertOk()
        ->assertSee('Shipped VAT export')->assertDontSee('Parked basket idea')->assertDontSee('Open checkout work');
    $this->get(route('tasks.index', ['scope' => 'archived']))->assertOk()
        ->assertSee('Shipped VAT export')->assertSee('Parked basket idea')->assertDontSee('Open checkout work')
        // Nothing waits on anyone in an archived task, so it doesn't claim a plan needs review.
        ->assertSeeInOrder(['Parked basket idea', 'Archived'])->assertDontSee('Plan to review');
    $this->get(route('tasks.index', ['scope' => 'all']))->assertDontSee('Parked basket idea');
    $this->get(route('tasks.index', ['scope' => 'all', 'q' => 'basket']))->assertSee('Parked basket idea')->assertSee('data-archived-task', false);

    // The page's tabs are its own: whichever is open, the sidebar keeps the list chosen there.
    $this->get(route('repositories.index', ['scope' => 'mine']));
    foreach (['all', 'feedback', 'archived'] as $tab) {
        $this->get(route('tasks.index', ['scope' => $tab]));
    }
    expect(session('task_scope'))->toBe('mine')
        ->and(app(TaskWorkspace::class)->counts($sam, $organisation))->toMatchArray([TaskWorkspace::COMPLETED => 1, TaskWorkspace::ARCHIVED => 2]);
});

test('a task starts from a repository, not a project, and can name other repositories it changes', function () {
    [$sam, , $project, $shop] = workspaceTeam();
    $api = ProjectRepository::factory()->for(Project::factory()->for($project->organisation)->create())->create(['full_name' => 'acme/api']);
    workspaceClaude('Which pages?');

    $this->actingAs($sam)->get(route('tasks.create'))->assertOk()
        ->assertSee('acme/shop')->assertSee('acme/api')->assertDontSee('rival/');

    $this->post(route('tasks.store'), ['description' => 'Show VAT in the basket and the API.', 'repository_id' => $shop->id, 'also' => [$api->id]])
        ->assertRedirect();

    $task = Task::sole();
    expect($task->project_id)->toBe($project->id)
        ->and($task->repositories->pluck('full_name')->all())->toBe(['acme/shop', 'acme/api'])
        ->and($task->repositories->first()->pivot->primary)->toBeTrue()
        ->and($task->spansRepositories())->toBeTrue()
        ->and(AuditEvent::query()->where('action', 'task.repository_added')->count())->toBe(1);

    // On a phone the details close back to the conversation.
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('acme/api')->assertSee('data-details-back', false);
});

test('the new task form picks repositories as chips and shows what each repository\'s workflow asks for', function () {
    [$sam, $organisation, $project, $shop] = workspaceTeam();
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api']);
    $strict = app(WorkflowService::class)->create($organisation, $sam, 'Two approvals');
    app(WorkflowService::class)->update($strict, $sam, 'Two approvals', WorkflowSettings::fromArray(['plan' => ['approvals' => 2]]));
    $api->update(['workflow_id' => $strict->id]);

    $response = $this->actingAs($sam)->get(route('tasks.create', ['repository' => $shop->id]))->assertOk()
        ->assertSee('data-repository-chip="'.$shop->id.'"', false)
        ->assertSee('<input type="hidden" name="repository_id" value="'.$shop->id.'">', false)
        ->assertSee('No ticket needed. You can link or create one later.')
        ->assertSee(route('tasks.new', ['repository' => $shop->id]), false);

    preg_match('/<script type="application\/json" data-workflow-policies>(.*?)<\/script>/s', $response->getContent(), $json);
    $policies = json_decode($json[1], true);
    expect($policies['repositories'][$api->id])->toMatchArray(['name' => 'acme/api', 'workflow' => 'Two approvals', 'approvals' => 2])
        ->and($policies['repositories'][$shop->id]['approvals'])->toBe(1)
        ->and($policies['workflows'][$strict->id])->toMatchArray(['name' => 'Two approvals', 'approvals' => 2]);

    // After a refused start, the chips come back in the order they were chosen.
    $this->from(route('tasks.create'))->post(route('tasks.store'), ['description' => '', 'repository_id' => $api->id, 'also' => [$shop->id]])->assertRedirect();
    $this->get(route('tasks.create'))->assertSeeInOrder(['data-repository-chip="'.$api->id.'"', 'data-repository-chip="'.$shop->id.'"'], false);
});

test('a task cannot start on, or reach into, another team\'s repository', function () {
    [$sam, , $project, $shop] = workspaceTeam();
    [, , , $theirs] = workspaceTeam(OrganisationRole::Owner, 'rival/secret');
    workspaceClaude('Which pages?');

    $this->actingAs($sam)->post(route('tasks.store'), ['description' => 'Read their code', 'repository_id' => $theirs->id])->assertSessionHasErrors(['repository_id' => TaskRepositories::UNAVAILABLE]);

    // One it can't use stops the task, rather than starting it on the rest, and what was typed is kept.
    $this->from(route('tasks.create'))->post(route('tasks.store'), ['description' => 'Read their code', 'repository_id' => $shop->id, 'also' => [$theirs->id]])
        ->assertRedirect(route('tasks.create'))->assertSessionHasErrors('repository_id');
    expect(Task::count())->toBe(0);
    $this->get(route('tasks.create'))->assertSee('Read their code')->assertSee('data-repository-chip="'.$shop->id.'"', false)->assertDontSee('rival/secret');

    $task = workspaceTask($project, $shop, $sam, 'Own code');

    // The service refuses it too, whoever calls it.
    expect(fn () => app(TaskRepositories::class)->add($task, $theirs, $sam))->toThrow(InvalidArgumentException::class, 'its own team');
    expect($task->repositories()->count())->toBe(1);
});

test('viewers cannot start tasks, and a task is capped at five repositories', function () {
    [$sam, $organisation, $project, $shop] = workspaceTeam();
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($viewer)->get(route('tasks.create'))->assertForbidden();
    $this->post(route('tasks.store'), ['description' => 'Hello', 'repository_id' => $shop->id])->assertForbidden();

    $task = workspaceTask($project, $shop, $sam, 'Wide change');
    foreach (range(1, TaskRepositories::LIMIT - 1) as $n) {
        app(TaskRepositories::class)->add($task, ProjectRepository::factory()->for($project)->create(), $sam);
    }

    expect(fn () => app(TaskRepositories::class)->add($task, ProjectRepository::factory()->for($project)->create(), $sam))
        ->toThrow(InvalidArgumentException::class, 'up to 5 repositories');
});

test('every task keeps a row for its main repository, old tasks included', function () {
    [$sam, , $project, $shop] = workspaceTeam();
    $task = workspaceTask($project, $shop, $sam, 'One repository');

    expect($task->repositories()->sole()->is($shop))->toBeTrue()
        ->and($task->spansRepositories())->toBeFalse()
        ->and(Task::query()->onRepository($shop->id)->count())->toBe(1);
});

test('adding a repository files it for a new team without asking for a project first', function () {
    $owner = User::factory()->create();
    $organisation = Organisation::factory()->create(['name' => 'Northwind']);
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($owner)->get(route('repositories.index'))->assertOk()->assertSee('No repositories yet');
    $this->get(route('repositories.add'))->assertRedirect(route('projects.repositories.create', Project::sole()));
    expect(Project::sole()->name)->toBe('Northwind');

    // A second visit reuses the group rather than making another.
    $this->get(route('repositories.add'));
    expect(Project::count())->toBe(1);

    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $this->actingAs($developer)->get(route('repositories.add'))->assertForbidden();
});

test('repositories are grouped by their Git organisation and can be filtered by it', function () {
    [$sam, , $project] = workspaceTeam();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'lifnaio/lifna-ui']);

    $this->actingAs($sam)->get(route('repositories.index'))->assertOk()
        ->assertSeeInOrder(['data-owner-filter', 'data-repository-owner="acme"', 'data-repository-owner="lifnaio"'], false);
    $this->get(route('repositories.index', ['owner' => 'lifnaio']))
        ->assertSee('data-repository-owner="lifnaio"', false)->assertDontSee('data-repository-owner="acme"', false);
});

test('a plan splits into a summary and sections that fold', function () {
    $plan = app(PlanSections::class)->split("Show VAT in the basket.\n\n## Files\n\n- `Basket.php`\n\n```md\n## not a heading\n```\n\n## Risks\n\nRounding.");

    expect($plan['summary'])->toBe('Show VAT in the basket.')
        ->and(array_column($plan['sections'], 'title'))->toBe(['Files', 'Risks'])
        ->and($plan['sections'][0]['body'])->toContain('## not a heading');

    $titled = app(PlanSections::class)->split("## Summary\n\nShort.\n\n## Steps\n\n1. Do it");
    expect($titled['summary'])->toBe('Short.')->and(array_column($titled['sections'], 'title'))->toBe(['Steps']);

    expect(app(PlanSections::class)->split('Just one paragraph.'))->toBe(['summary' => 'Just one paragraph.', 'sections' => []]);
});

test('Pilot\'s four states follow the task, whatever the ticket says', function (string $status, string $state) {
    [$sam, , $project, $shop] = workspaceTeam();
    $task = workspaceTask($project, $shop, $sam, 'Any', $status);
    $task->update(['ticket_status' => 'Blocked', 'pull_request_number' => $status === Task::STATUS_PR_OPEN ? 7 : null]);

    $lifecycle = app(TaskLifecycle::class);
    expect($lifecycle->stateOf($task))->toBe($state)
        ->and(collect($lifecycle->stages($task))->firstWhere('state', 'current')['key'] ?? null)->toBe($state === TaskLifecycle::DONE ? null : $state);
})->with([
    'planning' => [Task::STATUS_PLANNING, TaskLifecycle::PLAN],
    'plan ready' => [Task::STATUS_PLAN_READY, TaskLifecycle::PLAN],
    'implementing' => [Task::STATUS_IMPLEMENTING, TaskLifecycle::IMPLEMENT],
    'pull request open' => [Task::STATUS_PR_OPEN, TaskLifecycle::FEEDBACK],
    'merged' => [Task::STATUS_MERGED, TaskLifecycle::DONE],
]);

test('people who can start tasks choose a task\'s model from the composer; the agent then uses it', function () {
    [$sam, $organisation, $project, $shop] = workspaceTeam();
    $task = workspaceTask($project, $shop, $sam, 'Docs', Task::STATUS_PLANNING);
    $sent = workspaceClaude('On it.', 'Again.');

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertSee('data-chat-model', false)
        ->assertSeeInOrder(['Model for this task', 'Auto', 'Team default, currently Claude Opus 5.6', 'Claude Opus 5.6', 'Better results', 'Claude Sonnet 5.6', 'About half the cost of Opus', 'Claude Fable 5.2', 'Most capable, about twice the cost of Opus', 'Claude Opus 5.5', 'Your team\'s AI policy decides which models appear here.']);
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Use the cheaper one', 'chat_model' => 'claude-sonnet-5-6'])->assertRedirect();

    expect($task->refresh()->chat_model)->toBe('claude-sonnet-5-6')
        ->and(json_decode((string) $sent[0]['request']->getBody(), true)['model'])->toBe('claude-sonnet-5-6')
        ->and(AuditEvent::query()->where('action', 'task.model_changed')->sole()->metadata)->toMatchArray(['from' => null, 'to' => 'claude-sonnet-5-6']);

    // Back to the team's model, and nothing is recorded when the choice doesn't change.
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'And back', 'chat_model' => ''])->assertRedirect();
    expect($task->refresh()->chat_model)->toBeNull()
        ->and(json_decode((string) $sent[1]['request']->getBody(), true)['model'])->toBe(array_key_first(config('pilot.ai.chat_models')))
        ->and(AuditEvent::query()->where('action', 'task.model_changed')->count())->toBe(2);

    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Hi', 'chat_model' => 'gpt-9'])->assertSessionHasErrors('chat_model');
});

test('a reviewer added to a task can message it but cannot change its model', function () {
    [$sam, $organisation, $project, $shop] = workspaceTeam();
    $task = workspaceTask($project, $shop, $sam, 'Docs', Task::STATUS_PLANNING);
    $reviewer = User::factory()->create();
    $organisation->members()->attach($reviewer->id, ['role' => OrganisationRole::Reviewer]);
    $task->collaborators()->attach($reviewer->id, ['added_by' => $sam->id]);
    workspaceClaude('Noted.');

    $this->actingAs($reviewer)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('data-chat-model', false);
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Looks right', 'chat_model' => 'claude-sonnet-5-6'])->assertRedirect();

    expect($task->refresh()->chat_model)->toBeNull()
        ->and(AuditEvent::query()->where('action', 'task.model_changed')->exists())->toBeFalse();
});

test('once a plan is approved, the agent is told to open a materially different plan with what changed and why', function () {
    [$sam, , $project, $shop] = workspaceTeam();
    $task = workspaceTask($project, $shop, $sam, 'Docs', Task::STATUS_PLANNING);
    $sent = workspaceClaude('On it.', 'Again.');

    $this->actingAs($sam)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Start'])->assertRedirect();
    expect((string) $sent[0]['request']->getBody())->not->toContain('What changed and why');

    $task->plans()->create(['version' => 1, 'body' => 'Add the docs.', 'status' => TaskPlan::STATUS_APPROVED, 'decided_by' => $sam->id, 'decided_at' => now()]);
    $this->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Also drop the old table'])->assertRedirect();

    expect((string) $sent[1]['request']->getBody())->toContain('What changed and why')->toContain('destructive or high-risk operation');
});

test('the conversation keeps its hidden text to itself, so a link into it can\'t scroll the message box away', function () {
    [$sam, , $project, $shop] = workspaceTeam();
    $task = workspaceTask($project, $shop, $sam, 'Basket idea');

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSeeHtmlInOrder(['class="relative min-h-0 flex-1 overflow-y-auto', 'data-task-thread']);
});

test('a reply that finishes is marked as a new message, and the button that leads to it starts hidden', function () {
    [$sam, , $project, $shop] = workspaceTeam();
    $task = workspaceTask($project, $shop, $sam, 'Basket idea');
    $reply = $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING, 'body' => '']);

    $this->actingAs($sam)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSeeHtml('data-message="'.$reply->id.'" data-message-pending')
        ->assertSeeHtmlInOrder(['role="status" data-new-message-status', 'data-new-message hidden', 'New message']);

    $reply->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Done']);

    $this->get(route('projects.tasks.messages', [$project, $task]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()
        ->assertSeeHtml('data-message="'.$reply->id.'"')
        ->assertDontSeeHtml('data-message-pending')
        ->assertDontSeeHtml('data-new-message');
});
