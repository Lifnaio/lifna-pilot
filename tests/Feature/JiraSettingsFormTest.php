<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\JiraProjectLink;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\User;
use Illuminate\Support\Facades\Http;

const FORM_JIRA = 'api.atlassian.com/ex/jira/cloud-1/rest/api/3';

/** @return array{0: User, 1: Project, 2: ProjectRepository, 3: ProjectRepository} */
function jiraFormTeam(bool $linked = true): array
{
    config()->set('services.atlassian.client_id', 'client');
    config()->set('services.atlassian.client_secret', 'secret');
    $owner = User::factory()->create();
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($owner, ['role' => OrganisationRole::Owner->value]);
    if ($linked) {
        $organisation->jiraConnections()->create(['user_id' => $owner->id, 'access_token' => 'token', 'refresh_token' => 'refresh', 'expires_at' => now()->addHour(), 'account_name' => 'Sam']);
    }
    $project = Project::factory()->for($organisation)->create();
    $api = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/api', 'jira_default' => true]);
    $shop = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'provider' => 'gitlab', 'gitlab_host' => 'gitlab.com', 'jira_labels' => ['AUC', 'auc-web']]);
    Http::fake([
        FORM_JIRA.'/project/search*' => Http::response(['values' => [['key' => 'SHOP', 'name' => 'Bottle shop'], ['key' => 'HELP', 'name' => 'Help desk']], 'isLast' => true]),
        FORM_JIRA.'/project/*/statuses' => Http::response([['name' => 'Bug', 'statuses' => [
            ['id' => '10001', 'name' => 'To Do', 'statusCategory' => ['key' => 'new']],
            ['id' => '10002', 'name' => 'Code review', 'statusCategory' => ['key' => 'indeterminate']],
            ['id' => '10003', 'name' => 'Released', 'statusCategory' => ['key' => 'done']],
        ]]]),
    ]);

    return [$owner, $project, $api, $shop];
}

/** Every setting a linked Jira project has, none of them at its default. */
function everyJiraSetting(Project $project, User $owner, ProjectRepository $repository, array $with = []): JiraProjectLink
{
    return JiraProjectLink::create([
        'project_id' => $project->id, 'jira_project_key' => 'SHOP', 'purpose' => 'work', 'default_repository_id' => $repository->id,
        'pickup_by' => $owner->id, 'pickup_overnight' => true, 'filter_label' => 'AUC', 'hidden_status_ids' => ['10002', '10003'],
        'pickup_trigger' => 'either', 'pickup_status_ids' => ['10001'], 'status_moves' => ['picked_up' => '10002', 'uat' => '10003', 'comment_posted' => '10003'],
        'comment_on_pull_request' => true, 'comment_on_plan_approved' => false, 'comment_test_steps' => true,
        'plan_ahead_by' => $owner->id, 'plan_ahead_per_night' => 7, 'plan_ahead_comment' => true, ...$with,
    ]);
}

function jiraSettingsXPath(string $html): DOMXPath
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8">'.$html);

    return new DOMXPath($document);
}

/** What a browser would send if someone opened the page and only pressed Save, folded rows and hidden rules included. */
function untouchedJiraForm(string $html): array
{
    $xpath = jiraSettingsXPath($html);
    $pairs = [];

    foreach ($xpath->query('//form[@data-project-jira]//*[self::input or self::select][@name][not(@disabled)]') as $field) {
        if (in_array($field->getAttribute('type'), ['checkbox', 'radio'], true) && ! $field->hasAttribute('checked')) {
            continue;
        }

        $value = $field->getAttribute('value');
        if ($field->nodeName === 'select') {
            $option = $xpath->query('.//option[@selected]', $field)->item(0) ?? $xpath->query('.//option', $field)->item(0);
            $value = $option->getAttribute('value');
        }
        $pairs[] = urlencode($field->getAttribute('name')).'='.urlencode($value);
    }

    parse_str(implode('&', $pairs), $data);

    return $data;
}

test('saving the page untouched changes nothing, whatever is folded away', function (array $with, bool $linked) {
    [$owner, $project, $api, $shop] = jiraFormTeam($linked);
    everyJiraSetting($project, $owner, $shop, $with);
    everyJiraSetting($project, $owner, $shop, ['jira_project_key' => 'HELP', 'purpose' => 'support', 'default_repository_id' => null, 'plan_ahead_by' => null]);
    $state = fn () => [
        $project->jiraLinks()->orderBy('id')->get()->map(fn ($link) => $link->makeHidden(['created_at', 'updated_at'])->toArray())->all(),
        $project->repositories()->orderBy('id')->get(['id', 'jira_labels', 'jira_default'])->toArray(),
    ];
    $before = $state();

    $page = $this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()->getContent();
    $this->put(route('projects.jira', $project), untouchedJiraForm($page))->assertSessionHasNoErrors()->assertRedirect(route('projects.settings', $project).'#jira');

    expect($state())->toEqual($before)
        ->and(AuditEvent::whereIn('action', ['project.jira_links_changed', 'project.jira_routes_changed'])->count())->toBe(0);
})->with([
    'everything on' => [[], true],
    'pick-up off keeps its other choices' => [['pickup_by' => null], true],
    'Jira not linked, so statuses can\'t be shown' => [[], false],
]);

test('each Jira project says what it is set to do while its settings are folded', function () {
    [$owner, $project, , $shop] = jiraFormTeam();
    everyJiraSetting($project, $owner, $shop);

    $this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()
        ->assertSeeInOrder([
            'Bottle shop · picks up tickets automatically',
            'What Pilot does', 'Builds changes',
            'Which tickets', 'Labelled AUC. Hides Code review and Released',
            'Updates to Jira', 'Suggests Code review when picked up. Move to UAT sets Released. Comments with the pull request link and test steps',
            'Automatic pick-up', 'When a ticket is labelled lifna-pilot or reaches To Do',
            'Overnight planning', 'Tickets Pilot picks up automatically, and up to 7 To Do tickets a night',
        ]);
});

test('settings that are off read as off, and overnight planning needs pick-up to be on', function () {
    [$owner, $project] = jiraFormTeam();
    JiraProjectLink::create(['project_id' => $project->id, 'jira_project_key' => 'SHOP', 'purpose' => 'work', 'pickup_overnight' => true]);

    $page = $this->actingAs($owner)->get(route('projects.settings', $project))->assertOk()
        ->assertSee('Leaves tickets as they are')->assertSee('People pick up tickets themselves')->assertSee('Plans straight away, at the normal price')
        ->assertDontSee('picks up tickets automatically');

    $badges = jiraSettingsXPath($page->getContent())->query('//*[@data-jira-link="SHOP"]//*[@data-row-badge]');
    expect(collect($badges)->map(fn ($badge) => trim($badge->textContent))->all())->toBe(['Off', 'Off']);
});

test('a paused pick-up is open and says why', function () {
    [$owner, $project, , $shop] = jiraFormTeam();
    everyJiraSetting($project, $owner, $shop, ['pickup_trigger' => 'status', 'pickup_status_ids' => null]);

    $page = $this->actingAs($owner)->get(route('projects.settings', $project))->assertSee('automatic pick-up is paused')->getContent();
    $open = jiraSettingsXPath($page)->query('//*[@data-jira-link="SHOP"]//details[@data-summary-row][@open]');
    expect($open->length)->toBeGreaterThan(0)->and($open->item(0)->textContent)->toContain('Paused')->toContain('Choose at least one status to pick up from.');
});

test('the repository list shows only rules that exist, with each repository\'s own provider', function () {
    [$owner, $project, $api, $shop] = jiraFormTeam();
    everyJiraSetting($project, $owner, $shop, ['default_repository_id' => null]);

    $xpath = jiraSettingsXPath($this->actingAs($owner)->get(route('projects.settings', $project))->getContent());
    $rule = fn (string $query) => $xpath->query($query)->item(0);

    expect($rule("//*[@data-label-rule='{$api->id}']")->hasAttribute('hidden'))->toBeTrue()
        ->and($rule("//*[@data-label-rule='{$shop->id}']")->hasAttribute('hidden'))->toBeFalse()
        ->and($rule("//*[@data-label-rule='{$shop->id}']//*[@data-rule-shown]")->textContent)->toContain('AUC')->toContain('auc-web')
        ->and($rule("//*[@data-label-rule='{$shop->id}']")->ownerDocument->saveHTML($rule("//*[@data-label-rule='{$shop->id}']")))->toContain('gitlab')
        ->and($rule("//*[@data-project-rule='SHOP']")->hasAttribute('hidden'))->toBeTrue();
});

test('refused labels come back on show, ready to correct', function () {
    [$owner, $project, $api, $shop] = jiraFormTeam();
    everyJiraSetting($project, $owner, $shop);

    $page = $this->actingAs($owner)->from(route('projects.settings', $project))->followingRedirects()->put(route('projects.jira', $project), [
        'links' => [$project->id => [['key' => 'SHOP', 'purpose' => 'work']]],
        'routes' => [$project->id => [$api->id => 'needs work!', $shop->id => 'AUC']],
    ])->assertSee('Labels are letters, numbers, dots, dashes and underscores')->getContent();
    $xpath = jiraSettingsXPath($page);
    expect($xpath->query("//*[@data-label-rule='{$api->id}'][not(@hidden)]//*[@data-rule-edit][not(@hidden)]//input[@value='needs work!']")->length)->toBe(1)
        ->and($xpath->query("//*[@data-label-rule='{$shop->id}']//*[@data-rule-edit][@hidden]")->length)->toBe(1);
});
