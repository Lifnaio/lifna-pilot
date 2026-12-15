<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Accounts\DevixarLinks;

function devixarTask(?string $folder = null): array
{
    $user = User::factory()->create(['devixar_folder' => $folder]);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $task = Task::factory()->for($project)->create(['project_repository_id' => $repository->id, 'branch' => 'pilot/12-banner']);

    return [$user, $project, $task, $organisation];
}

test('a person saves the folder their repositories are in, and it is audited without the path', function () {
    [$user, , , $organisation] = devixarTask();

    $this->actingAs($user)->put(route('settings.account.editor'), ['devixar_folder' => ' /home/sam/Sites/ '])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->devixar_folder)->toBe('/home/sam/Sites')
        ->and(AuditEvent::where('organisation_id', $organisation->id)->where('action', 'account.devixar_updated')->value('metadata'))->toEqual(['enabled' => true]);

    $this->get(route('settings.account'))->assertOk()->assertSee('Open in Devixar')->assertSee('/home/sam/Sites');

    $this->put(route('settings.account.editor'), ['devixar_folder' => ''])->assertSessionHasNoErrors();
    expect($user->fresh()->devixar_folder)->toBeNull();
});

test('relative, network and parent-folder paths are refused', function (string $folder) {
    [$user] = devixarTask();

    $this->actingAs($user)->put(route('settings.account.editor'), ['devixar_folder' => $folder])
        ->assertSessionHasErrors('devixar_folder');

    expect($user->fresh()->devixar_folder)->toBeNull();
})->with(['Sites', '~/Sites', '//server/share', '\\\\server\\share', '/home/sam/../root', "/home/sam\nSites"]);

test('the task page opens the repository in Devixar for a person who set a folder', function () {
    [$user, $project, $task] = devixarTask('/home/sam/Sites');

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('devixar://open?file=%2Fhome%2Fsam%2FSites%2Fshop', false)
        ->assertSee('pilot/12-banner');
});

test('Windows folders keep their separators', function () {
    $user = new User(['devixar_folder' => 'C:\\Users\\Sam\\Sites\\']);
    $repository = new ProjectRepository(['full_name' => 'acme/shop']);

    expect(app(DevixarLinks::class)->path($user, $repository))->toBe('C:\\Users\\Sam\\Sites\\shop');
});

test('the link is each person\'s own and is hidden without a folder', function () {
    [$withFolder, $project, $task, $organisation] = devixarTask('/home/sam/Sites');
    $teammate = User::factory()->create();
    $organisation->members()->attach($teammate->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($teammate)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertDontSee('Open in Devixar')
        ->assertDontSee('/home/sam');
});
