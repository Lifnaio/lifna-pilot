<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** @return array{User, Organisation, Project, ProjectRepository} */
function searchTeam(OrganisationRole $role = OrganisationRole::Developer, string $repository = 'acme/shop'): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();

    return [$user, $organisation, $project, ProjectRepository::factory()->for($project)->create(['full_name' => $repository])];
}

function searchTask(Project $project, ProjectRepository $repository, string $title, array $values = []): Task
{
    return Task::factory()->for($project)->create(['title' => $title, 'project_repository_id' => $repository->id, ...$values]);
}

/** One open ticket in Jira, assigned to the person asking. */
function searchJira(User $user, Organisation $organisation, Project $project): void
{
    config()->set('services.atlassian', ['client_id' => 'atl', 'client_secret' => 's', 'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com']);
    $organisation->forceFill(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme'])->save();
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at', 'refresh_token' => 'rt', 'expires_at' => now()->addHour()]);
    $project->jiraLinks()->create(['jira_project_key' => 'SHOP']);
    $project->repositories()->update(['show_issues' => false]);
    Http::preventStrayRequests();
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/search/jql' => Http::response(['isLast' => true, 'issues' => [['key' => 'SHOP-12', 'fields' => [
        'summary' => 'Fix VAT rounding', 'status' => ['name' => 'To Do', 'statusCategory' => ['key' => 'new']], 'issuetype' => ['name' => 'Bug'],
        'project' => ['key' => 'SHOP'], 'assignee' => ['displayName' => 'Sam'], 'reporter' => ['displayName' => 'Priya'], 'priority' => ['name' => 'High'],
        'labels' => [], 'updated' => '2026-12-20T10:00:00.000+0000', 'description' => null, 'attachment' => [],
    ]]]])]);
}

test('every task is found, finished and archived ones too, by any of its words or who has it', function () {
    [$user, $organisation, $project, $repository] = searchTeam();
    $robin = User::factory()->create(['name' => 'Robin Shaw']);
    searchTask($project, $repository, 'Basket add on adjustment');
    searchTask($project, $repository, 'Old basket wording', ['archived_at' => now()]);
    searchTask($project, $repository, 'Contact form', ['tester_id' => $robin->id]);

    $this->actingAs($user)->get(route('search', ['q' => 'adjustment BASKET']))->assertOk()->assertSee('Basket add on adjustment')->assertDontSee('Old basket wording')->assertDontSee('Contact form');
    $this->get(route('search', ['q' => 'basket']))->assertSee('Old basket wording')->assertSee('archived');
    $this->get(route('search', ['q' => 'robin']))->assertSee('Contact form')->assertDontSee('Basket');
    // The All tasks page follows the same rule, so its link to every match never shows fewer.
    $this->get(route('tasks.index', ['scope' => 'all', 'q' => 'adjustment basket']))->assertSee('Basket add on adjustment');
});

test('the ticket or title someone typed comes before newer matches, however many there are', function (string $text) {
    [$user, , $project, $repository] = searchTeam();
    searchTask($project, $repository, 'Rounding on invoices', ['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12', 'updated_at' => now()->subYear()]);
    foreach (range(1, 12) as $i) {
        searchTask($project, $repository, "Later work {$i} for SHOP-12 and rounding on invoices");
    }

    $page = $this->actingAs($user)->get(route('search', ['q' => $text]))->assertOk()->getContent();

    expect(strpos($page, '>Rounding on invoices<'))->toBeInt()->toBeLessThan(strpos($page, 'Later work'))
        ->and(substr_count($page, 'Later work'))->toBe(7)
        ->and($page)->toContain('search-tasks-more');
})->with(['shop-12', '12', 'rounding on invoices', 'https://acme.atlassian.net/browse/SHOP-12']);

test('another team\'s tasks and repositories, and ones on a repository the person cannot open, are never found', function () {
    [$user, $organisation, $project, $repository] = searchTeam();
    $private = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/payroll']);
    [, , $otherProject, $otherRepository] = searchTeam(repository: 'other/payroll-site');
    searchTask($project, $repository, 'Payroll page');
    searchTask($project, $private, 'Payroll secret');
    searchTask($otherProject, $otherRepository, 'Payroll elsewhere');
    $organisation->forceFill(['repository_access' => 'provider'])->save();
    DB::table('repository_access')->insert(['project_repository_id' => $repository->id, 'user_id' => $user->id, 'permission' => 'write', 'allowed' => true, 'checked_at' => now()]);

    $this->actingAs($user)->get(route('search', ['q' => 'payroll']))->assertOk()
        ->assertSee('Payroll page')->assertDontSee('Payroll secret')->assertDontSee('Payroll elsewhere')->assertDontSee('acme/payroll')->assertDontSee('other/payroll-site');
});

test('repositories and settings are found, and only settings this person can use', function () {
    [$user, $organisation] = searchTeam(OrganisationRole::Viewer);
    $owner = User::factory()->create();
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($user)->get(route('search', ['q' => 'shop']))->assertSee('acme/shop');
    $this->get(route('search', ['q' => 'password']))->assertSee('Sign-in and security')->assertDontSee('Members');
    $this->get(route('search', ['q' => 'claude']))->assertDontSee('AI providers');
    $this->actingAs($owner)->get(route('search', ['q' => 'claude']))->assertSee('AI providers');
});

test('tickets are found to pick up, unless one is already a task', function () {
    [$user, $organisation, $project, $repository] = searchTeam();
    searchJira($user, $organisation, $project);

    $this->actingAs($user)->get(route('search.tickets', ['q' => 'vat rounding']))->assertOk()->assertSee('Fix VAT rounding')->assertSee('SHOP-12')
        ->assertSee(e(route('tasks.new', ['source' => 'jira', 'q' => 'SHOP-12'])), false);

    searchTask($project, $repository, 'Fix VAT rounding', ['source' => Task::SOURCE_JIRA, 'external_id' => 'SHOP-12']);
    $this->get(route('search.tickets', ['q' => 'vat rounding']))->assertDontSee('SHOP-12');
    $this->get(route('search', ['q' => 'vat rounding']))->assertSee('SHOP-12');
});

test('short text, and people who cannot start tasks, ask no ticket service anything', function () {
    [$user, $organisation, $project] = searchTeam();
    searchJira($user, $organisation, $project);
    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);

    $this->actingAs($user)->get(route('search.tickets', ['q' => 'va']))->assertOk()->assertDontSee('SHOP-12');
    $this->actingAs($viewer)->get(route('search.tickets', ['q' => 'vat rounding']))->assertOk()->assertDontSee('SHOP-12');
    Http::assertNothingSent();
});

test('odd input finds nothing and breaks nothing', function (mixed $text) {
    [$user, , $project, $repository] = searchTeam();
    searchTask($project, $repository, 'Basket');

    $this->actingAs($user)->get(route('search', ['q' => $text]))->assertOk()->assertDontSee('Basket');
    $this->get(route('search.tickets', ['q' => $text]))->assertOk();
})->with(['', [['a', 'b']], '100% <script>alert(1)</script>', 'https://example.com/nothing']);

test('search needs someone signed in, in a team', function () {
    $this->get(route('search', ['q' => 'a']))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('search', ['q' => 'a']))->assertNotFound();
});

test('before anything is typed it offers what needs this person and what they opened last', function () {
    [$user, $organisation, $project, $repository] = searchTeam();
    $first = searchTask($project, $repository, 'First opened');
    $second = searchTask($project, $repository, 'Second opened');
    $untouched = searchTask($project, $repository, 'Never opened');
    $offered = function (string $url): string {
        preg_match('~<div\s+data-global-search=.*?</dialog>~s', $this->get($url)->assertOk()->getContent(), $match);

        return $match[0];
    };

    $this->actingAs($user);
    $this->get(route('projects.tasks.show', [$project, $first]))->assertOk();
    $palette = $offered(route('projects.tasks.show', [$project, $second]));
    expect($palette)->toContain('First opened')->not->toContain('Second opened')->not->toContain('Never opened');

    $palette = $offered(route('dashboard'));
    expect(strpos($palette, 'Second opened'))->toBeLessThan(strpos($palette, 'First opened'))
        ->and($palette)->toContain('Recently viewed');

    // Access that has since gone takes the task out of the list.
    $organisation->forceFill(['repository_access' => 'provider'])->save();
    expect($offered(route('dashboard')))->not->toContain('First opened');
});
