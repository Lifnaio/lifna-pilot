<?php

use App\Enums\OrganisationRole;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('services.atlassian', [
        'client_id' => 'atl-client', 'client_secret' => 'atl-secret',
        'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com',
    ]);
    Http::fake(['*' => Http::response([], 500)]);
});

function projectSettingsTeam(OrganisationRole $role = OrganisationRole::Admin, bool $jira = true): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create($jira ? ['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme'] : []);
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Atelier']);
    $shop = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $site = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/site']);

    return [$user, $organisation, $project, $shop, $site];
}

test('repository defaults bring the team\'s workflow, Jira, issues, hosting and logs together, with no delete', function () {
    [$user, $organisation, $project] = projectSettingsTeam();
    $organisation->hostingConnections()->create(['provider' => 'upsun', 'credential' => 'upsun-token-1234', 'credential_hint' => '1234', 'verified_at' => now()]);
    $organisation->logConnections()->create(['provider' => 'logzio', 'region' => 'eu', 'credential' => 'logzio-token-4321', 'credential_hint' => '4321', 'verified_at' => now()]);
    JiraProjectLink::create(['project_id' => $project->id, 'jira_project_key' => 'SHOP', 'purpose' => 'work']);

    $this->actingAs($user)->get(route('projects.settings', $project))
        ->assertOk()
        ->assertSeeInOrder([
            'Repository defaults', 'Workflow', 'Change in Workflows',
            'Jira projects', 'on Acme', 'SHOP', 'Which repository tickets go to', 'From Jira project', 'Everything else goes to',
            'Issues', 'acme/shop', 'acme/site',
            'Preview sites', 'Upsun project ID',
            'Watch the live site',
            'Error logs on Logz.io', 'Which logs belong to this site',
            'Branches and workflow',
        ])
        ->assertDontSee('Delete group')
        ->assertSee('action="'.route('projects.jira', $project).'"', false)
        ->assertSee(route('settings.jira'))->assertSee(route('settings.hosting'))->assertSee(route('settings.logs'));
});

test('without team connections, each section says where to connect instead of showing a form', function () {
    [$user, , $project] = projectSettingsTeam(jira: false);

    $this->actingAs($user)->get(route('projects.settings', $project))
        ->assertOk()
        ->assertSee('Connect your team\'s Jira site first', false)
        ->assertSee('No hosting is connected for this team yet.')
        ->assertSee('Logz.io isn\'t connected for this team yet.', false)
        ->assertDontSee('name="links[', false)
        ->assertDontSee('name="log_scope"', false);
});

test('a project with no repositories asks for one before repository settings', function () {
    [$user, , $project, $shop, $site] = projectSettingsTeam();
    $shop->delete();
    $site->delete();

    $this->actingAs($user)->get(route('projects.settings', $project))
        ->assertOk()->assertSee('No repositories yet')->assertDontSee('Watch the live site')->assertDontSee('Delete group');
});

test('saving one repository\'s issue settings returns to that section and keeps errors on its own form', function () {
    [$user, , $project, $shop, $site] = projectSettingsTeam();

    $this->actingAs($user)->put(route('projects.repositories.tickets', [$project, $shop]), ['form' => 'tickets-'.$shop->id, 'show_issues' => '1', 'issue_labels' => 'pilot'])
        ->assertRedirect(route('projects.settings', $project).'#tickets');
    expect($shop->fresh()->issueLabels())->toBe(['pilot']);

    $this->from(route('projects.settings', $project))
        ->put(route('projects.repositories.tickets', [$project, $site]), ['form' => 'tickets-'.$site->id, 'show_issues' => '1', 'issue_labels' => 'bad;label']);
    $page = $this->get(route('projects.settings', $project))->assertOk();

    expect(substr_count($page->getContent(), 'isn&#039;t a label Pilot can search for'))->toBe(1)
        ->and($page->getContent())->toContain('value="bad;label"')
        ->and($site->fresh()->issueLabels())->toBe([]);
});

test('the team Jira page lists the linked Jira projects and sends people to the repository defaults', function () {
    [$user, , $project] = projectSettingsTeam();
    JiraProjectLink::create(['project_id' => $project->id, 'jira_project_key' => 'SHOP', 'purpose' => 'work']);

    $this->actingAs($user)->get(route('settings.jira'))
        ->assertOk()
        ->assertSee('data-jira-project-list', false)
        ->assertSee('SHOP')
        ->assertSee(route('settings.defaults').'#jira')
        ->assertDontSee('name="links[', false);
});

test('repository settings keep branches and point to the repository defaults for integrations', function () {
    [$user, , $project, $shop] = projectSettingsTeam();

    $this->actingAs($user)->get(route('projects.repositories.settings', [$project, $shop]))
        ->assertOk()
        ->assertSee('Branch name pattern')
        ->assertSee('data-shared-settings', false)
        ->assertSee(route('projects.settings', $project).'#jira')
        ->assertDontSee('Watch the live site')
        ->assertDontSee('name="issue_labels"', false);
});

test('developers can neither open project settings nor save its Jira links', function () {
    [$user, , $project] = projectSettingsTeam(OrganisationRole::Developer);

    $this->actingAs($user)->get(route('projects.settings', $project))->assertForbidden();
    $this->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP']]]])->assertForbidden();

    expect(JiraProjectLink::count())->toBe(0);
});

test('another team can neither see a project\'s settings nor change its Jira links', function () {
    [, , $project] = projectSettingsTeam();
    [$outsider, , $theirProject] = projectSettingsTeam(OrganisationRole::Owner);

    $this->actingAs($outsider)->get(route('projects.settings', $project))->assertNotFound();
    $this->put(route('projects.jira', $project), ['links' => [$project->id => [['key' => 'SHOP']]]])->assertNotFound();
    // Fields keyed by another project are ignored on your own project's form.
    $this->put(route('projects.jira', $theirProject), ['links' => [$project->id => [['key' => 'SHOP']], $theirProject->id => [['key' => 'WEB']]]])
        ->assertRedirect(route('projects.settings', $theirProject).'#jira');

    expect($project->jiraLinks()->count())->toBe(0)
        ->and($theirProject->jiraLinks()->pluck('jira_project_key')->all())->toBe(['WEB']);
});
