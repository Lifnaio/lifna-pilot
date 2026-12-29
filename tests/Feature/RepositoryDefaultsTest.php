<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('services.atlassian', [
        'client_id' => 'atl-client', 'client_secret' => 'atl-secret',
        'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com',
    ]);
    Http::fake(['*' => Http::response([], 500)]);
});

function defaultsTeam(): array
{
    $user = User::factory()->create();
    $team = Organisation::factory()->create(['name' => 'Acme', 'jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'acme.atlassian.net']);
    $team->members()->attach($user->id, ['role' => OrganisationRole::Owner]);

    return [$user, $team];
}

/** Runs the merge step of the 21 Dec migration for one team, as it ran on upgrade. */
function mergeProjectsOf(Organisation $team): void
{
    $migration = require database_path('migrations/2026_12_21_000300_merge_projects_into_one_per_team.php');
    (fn () => $this->mergeTeam($team->id))->call($migration);
}

test('upgrading merges a team\'s groups into one, keeping every repository, task and Jira link with where its tickets went', function () {
    [, $team] = defaultsTeam();
    $first = Project::factory()->for($team)->create(['name' => 'Shop']);
    $second = Project::factory()->for($team)->create(['name' => 'Fernhill']);
    $shop = ProjectRepository::factory()->for($first)->create(['full_name' => 'acme/shop', 'jira_default' => true]);
    $fern = ProjectRepository::factory()->for($second)->create(['full_name' => 'fernhill/site', 'jira_default' => true, 'watch_site' => true]);
    $task = Task::factory()->for($second)->create(['project_repository_id' => $fern->id, 'title' => 'Fern task']);
    JiraProjectLink::create(['project_id' => $first->id, 'jira_project_key' => 'SHOP', 'purpose' => 'work']);
    JiraProjectLink::create(['project_id' => $second->id, 'jira_project_key' => 'FERN', 'purpose' => 'work']);
    // The same Jira project linked in both groups: the first group's settings are kept.
    JiraProjectLink::create(['project_id' => $first->id, 'jira_project_key' => 'BOTH', 'purpose' => 'work']);
    JiraProjectLink::create(['project_id' => $second->id, 'jira_project_key' => 'BOTH', 'purpose' => 'support']);
    $other = Project::factory()->create(['name' => 'Another team']);

    mergeProjectsOf($team);

    expect(Project::where('organisation_id', $team->id)->pluck('name')->all())->toBe(['Acme'])
        ->and($fern->fresh()->project_id)->toBe($first->id)
        ->and($fern->fresh()->watch_site)->toBeTrue()
        ->and($shop->fresh()->jira_default)->toBeTrue()
        ->and($task->fresh()->project_id)->toBe($first->id)
        ->and(JiraProjectLink::where('jira_project_key', 'FERN')->sole()->default_repository_id)->toBe($fern->id)
        ->and(JiraProjectLink::where('jira_project_key', 'FERN')->sole()->repositoryForTickets()->id)->toBe($fern->id)
        ->and(JiraProjectLink::where('jira_project_key', 'SHOP')->sole()->repositoryForTickets()->id)->toBe($shop->id)
        ->and(JiraProjectLink::where('jira_project_key', 'BOTH')->sole()->purpose)->toBe('work')
        ->and(Project::withTrashed()->find($second->id)->trashed())->toBeTrue()
        ->and($other->fresh()->name)->toBe('Another team');

    $audit = AuditEvent::where('action', 'project.merged')->sole();
    expect($audit->metadata['from_name'])->toBe('Fernhill')
        ->and($audit->metadata['kept'])->toBe(['FERN'])
        ->and($audit->metadata['clashes'][0]['jira_project'])->toBe('BOTH');
});

test('a repository in two groups keeps one row and every task', function () {
    [, $team] = defaultsTeam();
    $first = Project::factory()->for($team)->create();
    $second = Project::factory()->for($team)->create();
    $kept = ProjectRepository::factory()->for($first)->create(['full_name' => 'acme/shop', 'github_repository_id' => 77]);
    $twin = ProjectRepository::factory()->for($second)->create(['full_name' => 'acme/shop', 'github_repository_id' => 77]);
    $task = Task::factory()->for($second)->create(['project_repository_id' => $twin->id]);

    mergeProjectsOf($team);

    expect(ProjectRepository::where('github_repository_id', 77)->pluck('id')->all())->toBe([$kept->id])
        ->and($task->fresh()->project_repository_id)->toBe($kept->id)
        ->and($task->fresh()->project_id)->toBe($first->id);
});

test('Repositories shows each repository on team defaults or its own settings, and the defaults themselves', function () {
    [$user, $team] = defaultsTeam();
    $project = Project::factory()->for($team)->create();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $fern = ProjectRepository::factory()->for($project)->create(['full_name' => 'fernhill/site']);
    $workflow = $team->workflows()->create(['name' => 'Security updates']);
    $fern->update(['workflow_id' => $workflow->id]);
    JiraProjectLink::create(['project_id' => $project->id, 'jira_project_key' => 'FERN', 'purpose' => 'work', 'default_repository_id' => $fern->id]);

    $this->actingAs($user)->get(route('repositories.index'))->assertOk()
        ->assertSeeInOrder(['acme', 'shop', 'Team defaults', 'fernhill', 'site', 'Own settings: workflow, Jira FERN'])
        ->assertSeeInOrder(['Team defaults', 'Workflow', 'Jira', 'FERN on acme.atlassian.net', 'Hosting', 'Monitoring'])
        ->assertSee(route('settings.defaults'))
        ->assertDontSee('New group');
});

test('a Jira project\'s tickets can go to one repository, but never to another team\'s', function () {
    [$user, $team] = defaultsTeam();
    $project = Project::factory()->for($team)->create();
    $shop = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/site']);
    $foreign = ProjectRepository::factory()->create();

    $this->actingAs($user)->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'purpose' => 'work', 'repository' => $shop->id]]]])->assertRedirect();
    expect(JiraProjectLink::sole()->default_repository_id)->toBe($shop->id);

    $this->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP', 'purpose' => 'work', 'repository' => $foreign->id]]]]);
    expect(JiraProjectLink::sole()->default_repository_id)->toBeNull()
        ->and(AuditEvent::where('action', 'project.jira_links_changed')->count())->toBe(2);

    $this->get(route('settings.jira.project', JiraProjectLink::sole()))->assertOk()->assertSee('Its tickets go to')->assertDontSee($foreign->full_name);
});

test('Repository defaults waits for the first repository', function () {
    [$user] = defaultsTeam();

    $this->actingAs($user)->get(route('settings.defaults'))->assertRedirect(route('repositories.index'));
});

test('repository defaults read as one line per area, folded, and a refused save opens its own area', function () {
    [$user, $team] = defaultsTeam();
    $project = Project::factory()->for($team)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'hosting_site_id' => 'shop', 'hosting_provider' => 'lifna']);
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/blog']);

    $page = $this->actingAs($user)->get(route('settings.defaults'))->assertOk();
    foreach (['workflow', 'jira', 'tickets', 'hosting', 'logs', 'repositories'] as $area) {
        $page->assertSee('id="'.$area.'" data-lifna-disclosure', false);
    }
    $page->assertSee('Previews for 1 of 2 · no live site watched')
        ->assertSee('No logs linked yet');
    expect($page->getContent())->not->toMatch('/data-lifna-disclosure\s+open/');

    $refused = $this->from(route('settings.defaults'))->followingRedirects()
        ->put(route('projects.repositories.tickets', [$project, $repository]), ['form' => 'tickets-'.$repository->id, 'show_issues' => '1', 'issue_labels' => str_repeat('x', 1001)]);
    expect($refused->getContent())->toMatch('/id="tickets" data-lifna-disclosure\s+open/')
        ->not->toMatch('/id="hosting" data-lifna-disclosure\s+open/');
});
