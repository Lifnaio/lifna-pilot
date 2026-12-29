<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\SiteFinding;
use App\Models\Task;
use App\Models\User;
use App\Services\Repositories\RepositoryStatus;

function repositoryWorkspaceTeam(OrganisationRole $role = OrganisationRole::Admin, array $repository = []): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'default_branch' => 'main', ...$repository]);

    return [$user, $project, $repository];
}

test('the repositories list opens a repository, and its tabs reach every part of it', function () {
    [$user, $project, $repository] = repositoryWorkspaceTeam();

    $this->actingAs($user)->get(route('repositories.index'))
        ->assertOk()
        ->assertSee(route('projects.repositories.show', [$project, $repository]), false);

    foreach (['show', 'tasks', 'health', 'notes', 'settings'] as $page) {
        $response = $this->get(route('projects.repositories.'.$page, [$project, $repository]))->assertOk()->assertSee('acme/shop');
        foreach (['show', 'tasks', 'health', 'notes', 'settings'] as $tab) {
            $response->assertSee('href="'.route('projects.repositories.'.$tab, [$project, $repository]).'"', false);
        }
    }
});

test('viewers can read a repository but see no settings or way to change it', function () {
    [$user, $project, $repository] = repositoryWorkspaceTeam(OrganisationRole::Viewer);

    foreach (['show', 'tasks', 'health', 'notes'] as $page) {
        $this->actingAs($user)->get(route('projects.repositories.'.$page, [$project, $repository]))
            ->assertOk()
            ->assertDontSee(route('projects.repositories.settings', [$project, $repository]), false)
            ->assertDontSee('New task here')
            ->assertDontSee('Scan now');
    }
    $this->get(route('projects.repositories.settings', [$project, $repository]))->assertForbidden();
});

test('another team can open none of a repository\'s pages, by its own address or through theirs', function () {
    [, $project, $repository] = repositoryWorkspaceTeam(repository: ['branch_pattern' => 'feature/{slug}']);
    [$outsider, $theirProject] = repositoryWorkspaceTeam();

    foreach (['show', 'tasks', 'health', 'notes', 'settings'] as $page) {
        $this->actingAs($outsider)->get(route('projects.repositories.'.$page, [$project, $repository]))->assertNotFound();
        $this->get(route('projects.repositories.'.$page, [$theirProject, $repository]))->assertNotFound();
    }
    $this->get(route('projects.repositories.index', $project))->assertNotFound();
    $this->delete(route('projects.repositories.settings.restore', [$project, $repository, 'branch_pattern']))->assertNotFound();
    $this->delete(route('projects.repositories.settings.restore', [$theirProject, $repository, 'branch_pattern']))->assertNotFound();

    expect($repository->fresh()->branch_pattern)->toBe('feature/{slug}');
});

test('the tasks tab lists this repository\'s open tasks only', function () {
    [$user, $project, $repository] = repositoryWorkspaceTeam();
    $other = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/blog']);
    Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'title' => 'Fix the basket total', 'created_by' => $user->id]);
    Task::factory()->for($project)->create(['project_repository_id' => $other->id, 'title' => 'Add an archive page', 'created_by' => $user->id]);

    $page = $this->actingAs($user)->get(route('projects.repositories.tasks', [$project, $repository]))->assertOk();
    $list = str($page->getContent())->between('data-repository-tasks', '</ul>')->toString();

    expect($list)->toContain('Fix the basket total')->not->toContain('Add an archive page');
});

test('the old Site and health address opens the repository\'s health, or the list', function () {
    [$user, $project, $repository] = repositoryWorkspaceTeam();
    [, , $foreign] = repositoryWorkspaceTeam();

    $this->actingAs($user)->get(route('projects.repositories.index', [$project, 'repository' => $repository->id]))
        ->assertRedirect(route('projects.repositories.health', [$project, $repository]));
    $this->get(route('projects.repositories.index', $project))->assertRedirect(route('repositories.index'));
    $this->get(route('projects.repositories.index', [$project, 'repository' => $foreign->id]))->assertRedirect(route('repositories.index'));
});

test('only a finished check that found nothing is called healthy', function (array $repository, string $check, string $state, string $summary) {
    [, , $repository] = repositoryWorkspaceTeam(repository: $repository);
    $status = app(RepositoryStatus::class);

    expect($status->of($repository)[$check]['state'])->toBe($state)
        ->and($status->summary($repository)['state'])->toBe($summary);
})->with([
    'never scanned' => [[], 'security', 'Not scanned', 'Not checked'],
    'scan failed' => [['security_scan_error' => 'GitHub said no.'], 'security', 'Check failed', 'Security: check failed'],
    'scanned, nothing open' => [['security_scanned_at' => '2026-12-01 10:00:00'], 'security', 'Healthy', 'Healthy'],
    'no live site' => [[], 'site', 'Not configured', 'Not checked'],
    'site waiting for its first check' => [['watch_site' => true], 'site', 'Not checked', 'Not checked'],
    'site check failed' => [['watch_site' => true, 'watch_error' => 'No answer.', 'watch_checked_at' => '2026-12-01 10:00:00'], 'site', 'Check failed', 'Live site: check failed'],
    'site checked, nothing wrong' => [['watch_site' => true, 'watch_checked_at' => '2026-12-01 10:00:00'], 'site', 'Healthy', 'Healthy'],
    'files scanned, advice only' => [['scanned_at' => '2026-12-01 10:00:00', 'health_report' => ['checks' => [['key' => 'licence', 'label' => 'Licence', 'status' => 'missing']]]], 'practice', '0 of 1', 'Not checked'],
]);

test('a failed or missing site check never says the site has no problems', function (array $watch) {
    [$user, $project, $repository] = repositoryWorkspaceTeam(repository: ['watch_site' => true, ...$watch]);

    $this->actingAs($user)->get(route('projects.repositories.health', [$project, $repository]))
        ->assertOk()->assertDontSee('No problems on the live site right now');
})->with([[['watch_error' => 'No answer.', 'watch_checked_at' => '2026-12-01 10:00:00']], [[]]]);

test('the list names the most serious problem', function () {
    [$user, , $repository] = repositoryWorkspaceTeam(repository: ['watch_site' => true, 'watch_checked_at' => now(), 'security_scanned_at' => now()]);
    SiteFinding::factory()->for($repository, 'repository')->create();

    $this->actingAs($user)->get(route('repositories.index'))->assertSee('Live site: needs attention');
});

test('health keeps a committed secret apart from good practice suggestions', function () {
    [$user, $project, $repository] = repositoryWorkspaceTeam(repository: ['scanned_at' => now(), 'health_report' => ['checks' => [
        ['key' => 'committed_env', 'label' => 'No committed .env', 'status' => 'risk'],
        ['key' => 'licence', 'label' => 'Licence', 'status' => 'missing'],
    ]]]);

    $this->actingAs($user)->get(route('projects.repositories.health', [$project, $repository]))
        ->assertSeeInOrder(['Risks', 'Secrets in the code', 'Risk found', 'Suggestions', 'Missing: Licence']);
});

test('settings say whose value is in force, and an admin can go back to the default', function () {
    [$user, $project, $repository] = repositoryWorkspaceTeam(repository: ['branch_pattern' => 'feature/{slug}', 'pr_title_format' => '[Pilot] {title}']);
    $restore = route('projects.repositories.settings.restore', [$project, $repository, 'branch_pattern']);

    $this->actingAs($user)->get(route('projects.repositories.settings', [$project, $repository]))
        ->assertOk()->assertSee('action="'.$restore.'"', false)->assertSee('Own setting')
        ->assertDontSee(route('projects.repositories.settings.restore', [$project, $repository, 'base_branch']), false);

    $this->delete($restore)->assertRedirect(route('projects.repositories.settings', [$project, $repository]));

    expect($repository->fresh()->branch_pattern)->toBeNull()
        ->and($repository->fresh()->pr_title_format)->toBe('[Pilot] {title}')
        ->and(AuditEvent::where('action', 'repository.settings_updated')->sole()->metadata['changed'])->toBe(['branch_pattern']);
    $this->get(route('projects.repositories.settings', [$project, $repository]))->assertDontSee('action="'.$restore.'"', false);

    // Already the default: nothing changed, so nothing to record.
    $this->delete($restore)->assertRedirect();
    expect(AuditEvent::where('action', 'repository.settings_updated')->count())->toBe(1);
});

test('only settings with a default can be handed back, and only by owners and admins', function () {
    [$user, $project, $repository] = repositoryWorkspaceTeam(repository: ['branch_pattern' => 'feature/{slug}']);
    $this->actingAs($user)->delete(route('projects.repositories.settings.restore', [$project, $repository, 'full_name']))->assertNotFound();

    $developer = User::factory()->create();
    $project->organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);
    $this->actingAs($developer)->delete(route('projects.repositories.settings.restore', [$project, $repository, 'branch_pattern']))->assertForbidden();

    expect($repository->fresh())->full_name->toBe('acme/shop')->branch_pattern->toBe('feature/{slug}');
});
