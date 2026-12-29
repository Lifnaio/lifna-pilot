<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function nextTeam(OrganisationRole $role = OrganisationRole::Developer, string $cloud = 'cloud-1'): array
{
    $user = User::factory()->create(['name' => 'Sam', 'github_username' => 'sam-dev']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => $cloud, 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => $role]);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-live', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);

    return [$user, $organisation];
}

function nextProject(Organisation $organisation, string $name, string $repository, string $jiraKey): Project
{
    $project = Project::factory()->for($organisation)->create(['name' => $name]);
    ProjectRepository::factory()->for($project)->create(['full_name' => $repository]);
    $project->jiraLinks()->create(['jira_project_key' => $jiraKey]);

    return $project;
}

function nextJiraIssue(string $key, string $summary, string $updated): array
{
    return ['key' => $key, 'fields' => [
        'summary' => $summary,
        'status' => ['name' => 'To Do', 'statusCategory' => ['key' => 'new']],
        'issuetype' => ['name' => 'Task'], 'project' => ['key' => explode('-', $key)[0]],
        'assignee' => ['displayName' => 'Sam'], 'priority' => ['name' => 'High'], 'labels' => [], 'updated' => $updated,
    ]];
}

function nextTask(Project $project, User $user, string $title, string $status, array $extra = []): Task
{
    return $project->tasks()->create([
        'project_repository_id' => $project->repositories()->first()->id,
        'created_by' => $user->id, 'title' => $title, 'description' => $title, 'status' => $status, ...$extra,
    ]);
}

beforeEach(function () {
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [
        'app_id' => '12345', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x',
        'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com', 'web_url' => 'https://github.com',
    ]);
    config()->set('services.atlassian', [
        'client_id' => 'atl-client', 'client_secret' => 'atl-secret',
        'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com',
    ]);

    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs_test'], 201),
        'api.github.com/repos/acme/shop/issues*' => Http::response([[
            'number' => 7, 'title' => 'Gift wrap option', 'body' => '', 'html_url' => 'https://github.com/acme/shop/issues/7',
            'user' => ['login' => 'octocat'], 'labels' => [], 'assignees' => [['login' => 'sam-dev']], 'comments' => 0, 'updated_at' => '2026-12-13T09:00:00Z',
        ]]),
        'api.github.com/repos/*' => Http::response([]),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => function (Request $request) {
            return Http::response(['issues' => str_contains($request['jql'], '"SHOP"')
                ? [nextJiraIssue('SHOP-12', 'Fix VAT rounding', '2026-12-13T10:00:00.000+0000'), nextJiraIssue('SHOP-14', 'Already picked up', '2026-12-14T10:00:00.000+0000')]
                : [nextJiraIssue('BLOG-3', 'Add an RSS feed', '2026-12-15T10:00:00.000+0000')], 'isLast' => true]);
        },
    ]);
});

test('Needs you leads the Overview, with my own tasks first and tasks with someone else in Jira left out', function () {
    [$sam, $organisation] = nextTeam(OrganisationRole::Owner);
    $alex = User::factory()->create(['name' => 'Alex']);
    $organisation->members()->attach($alex->id, ['role' => OrganisationRole::Developer]);
    $project = nextProject($organisation, 'Shop', 'acme/shop', 'SHOP');

    $teammates = nextTask($project, $alex, 'Alex plan', Task::STATUS_PLAN_READY);
    $mine = nextTask($project, $sam, 'Sam questions', Task::STATUS_PLANNING);
    $mine->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Which colour?']);
    $teammates->touch();
    nextTask($project, $sam, 'Sam in UAT', Task::STATUS_PR_OPEN, [
        'pull_request_number' => 9, 'pull_request_reviews' => ['alex' => ['state' => Task::REVIEW_APPROVED]],
        'ticket_assignee' => 'Tess Tester', 'ticket_in_uat' => true,
    ]);

    $html = $this->actingAs($sam)->get(route('dashboard'))->assertOk()
        ->assertSeeInOrder(['data-summary', 'data-needs-you-total', 'Sam questions', 'Reply from Pilot to read', 'Alex plan', 'started by Alex', 'Tickets to pick up', 'data-working-total', 'data-with-others-total', 'Sam in UAT', 'In UAT with Tess Tester', 'Recent activity', 'Team merges this month'], false)
        ->assertSee(route('projects.tickets', $project))
        ->getContent();

    expect($html)->toMatch('/data-needs-you-total[^>]*>\s*2\s*</');

    preg_match('/\sdata-needs-you[\s>=].*?(?=data-working)/s', $html, $needsYou);
    expect($needsYou[0])->not->toContain('Sam in UAT')->not->toContain('started by Sam');
});

test('Pick up next on the Overview gathers my tickets from every project, newest first, once each', function () {
    [$sam, $organisation] = nextTeam();
    $shop = nextProject($organisation, 'Shop', 'acme/shop', 'SHOP');
    $blog = nextProject($organisation, 'Blog', 'acme/blog', 'BLOG');
    // A second project linking the same Jira project shouldn't list its tickets twice.
    $shop->touch();
    nextProject($organisation, 'Shop admin', 'acme/shop-admin', 'SHOP')->forceFill(['updated_at' => now()->subDay()])->save();
    Task::factory()->for($shop)->create(['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-14', 'project_repository_id' => $shop->repositories()->first()->id, 'created_by' => $sam->id]);

    $this->actingAs($sam)->get(route('dashboard'))->assertOk()
        ->assertSee('data-lazy-fragment="'.route('dashboard.tickets').'"', false)
        ->assertSee('data-jira-preview-dialog', false);

    $html = $this->get(route('dashboard.tickets'))->assertOk()
        ->assertDontSee('<html', false)
        ->assertSeeInOrder(['Add an RSS feed', 'Fix VAT rounding', 'Gift wrap option'])
        ->assertDontSee('Already picked up')
        ->assertSee('href="'.e(route('tasks.new', ['source' => 'jira', 'q' => 'BLOG-3'])).'"', false)
        ->getContent();

    expect(substr_count($html, 'data-ticket="SHOP-12"'))->toBe(1);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/search/jql') && str_starts_with($r['jql'], 'assignee = currentUser()'));
});

test('only people who can start tasks get tickets to pick up on the Overview', function () {
    [$sam, $organisation] = nextTeam();
    nextProject($organisation, 'Shop', 'acme/shop', 'SHOP');
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($viewer)->get(route('dashboard'))->assertOk()->assertDontSee('Tickets to pick up')->assertDontSee('data-all-tickets', false);
    $this->actingAs($viewer)->get(route('dashboard.tickets'))->assertOk()->assertDontSee('Fix VAT rounding');

    Http::assertNothingSent();
});

test('Pick up next on the Overview never searches another team\'s projects', function () {
    [$sam, $organisation] = nextTeam();
    nextProject($organisation, 'Shop', 'acme/shop', 'SHOP');
    [$other, $otherOrganisation] = nextTeam(cloud: 'cloud-2');
    nextProject($otherOrganisation, 'Secret', 'rival/secret', 'SECRET');

    $this->actingAs($sam)->get(route('dashboard.tickets'))->assertOk()
        ->assertSee('Fix VAT rounding')
        ->assertDontSee('Secret');

    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'cloud-2') || str_contains($r->url(), 'rival/secret') || str_contains((string) ($r['jql'] ?? ''), 'SECRET'));
});

test('Overview counts every task in a section, not just the few shown, and links to the rest', function () {
    [$sam, $organisation] = nextTeam(OrganisationRole::Owner);
    $project = nextProject($organisation, 'Shop', 'acme/shop', 'SHOP');
    $alex = User::factory()->create(['name' => 'Alex']);
    $organisation->members()->attach($alex->id, ['role' => OrganisationRole::Developer]);
    foreach (range(1, 10) as $n) {
        nextTask($project, $sam, "Plan to review {$n}", Task::STATUS_PLAN_READY);
        nextTask($project, $alex, "Alex building {$n}", Task::STATUS_IMPLEMENTING);
    }

    $html = $this->actingAs($sam)->get(route('dashboard'))->assertOk()
        ->assertSee('See all 10')
        ->assertSee('across the team')
        // The summary carries the same totals and jumps to each list.
        ->assertSee('data-stat="needs-you">10<', false)->assertSee('data-stat="working">10<', false)
        ->assertSee('href="#needs-you"', false)->assertSee('id="needs-you"', false)
        ->assertSee('href="#working"', false)->assertSee('id="working"', false)
        ->assertSee('href="#with-others"', false)->assertSee('id="with-others"', false)
        ->getContent();
    preg_match('/data-summary.*?<\/ul>/s', $html, $summary);
    preg_match('/id="needs-you".*?<\/section>/s', $html, $needsYou);

    expect($html)->toMatch('/data-needs-you-total[^>]*>\s*10\s*</')
        ->toMatch('/data-working-total[^>]*>\s*10\s*</')
        ->and(substr_count($summary[0], '<li'))->toBe(4)
        ->and(substr_count($needsYou[0], '>Plan to review '))->toBe(5)
        ->and(substr_count($html, 'Alex building'))->toBe(3);
});

test('See all beside the tasks with someone else opens those tasks and no others', function () {
    [$sam, $organisation] = nextTeam();
    $project = nextProject($organisation, 'Shop', 'acme/shop', 'SHOP');
    $alex = User::factory()->create(['name' => 'Alex']);
    $organisation->members()->attach($alex->id, ['role' => OrganisationRole::Owner]);
    foreach (range(1, 9) as $n) {
        // Sam doesn't approve plans here, so a plan waits on someone who does.
        nextTask($project, $alex, "Plan for an approver {$n}", Task::STATUS_PLAN_READY);
    }
    nextTask($project, $alex, 'Alex building', Task::STATUS_IMPLEMENTING);
    $list = route('tasks.index', ['scope' => 'all', 'state' => 'in_review']);

    $this->actingAs($sam)->get(route('dashboard'))->assertOk()->assertSee('See all 9')->assertSee(e($list), false);

    preg_match('/data-task-list="all".*?<\/table>/s', $this->get($list)->assertOk()->getContent(), $m);
    expect(substr_count($m[0], 'data-task-row='))->toBe(9)
        ->and($m[0])->toContain('Plan for an approver 9')->not->toContain('Alex building');

    // For the person who can approve them, the same plans need them and are not with someone else.
    $this->actingAs($alex)->get($list)->assertOk()->assertDontSee('data-task-row=', false);
});

test('a missing GitHub username is asked for on its own, without also saying nothing is assigned', function () {
    [$sam, $organisation] = nextTeam();
    $project = Project::factory()->for($organisation)->create();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/docs']);
    $sam->forceFill(['github_username' => null])->save();

    $this->actingAs($sam)->get(route('dashboard.tickets'))->assertOk()
        ->assertSee('Add your GitHub username to see issues assigned to you.')
        ->assertSee(route('projects.tickets', $project), false)
        ->assertDontSee('Nothing assigned to you is waiting to be picked up.');
});
