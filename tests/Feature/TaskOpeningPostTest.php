<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\TaskDescription;

function openingPostTask(array $attributes): array
{
    $user = User::factory()->create();
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);

    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id,
        'created_by' => $user->id,
        ...$attributes,
    ]);

    return [$user, $project, $task];
}

function jiraTicketDescription(): string
{
    return implode("\n", [
        'Picked up from Jira WEB-5371 (Bug, status To Do, priority Medium), reported by Alex.',
        'Labels: AUC, Front end',
        '',
        'The watched items summary is wrong.',
        '',
        'AI Development Context',
        '',
        'Repository: https://github.com/acme/shop',
        'Stack: Drupal 11',
        '',
        'Check the ticket has',
        '',
        '- Steps to reproduce',
        '- Expected vs actual result',
        '',
        '```',
        'Short line',
        '',
        'Key: value',
        '```',
    ]);
}

test('a picked-up ticket shows its summary and labels apart from the ticket, with headings and lists', function () {
    [, , $task] = openingPostTask(['source' => Task::SOURCE_JIRA, 'external_id' => 'WEB-5371', 'external_url' => 'https://acme.atlassian.net/browse/WEB-5371', 'description' => jiraTicketDescription()]);

    $post = app(TaskDescription::class)->present($task);
    $html = (string) $post['body'];

    expect($post['intro'])->toBe(['Picked up from Jira WEB-5371 (Bug, status To Do, priority Medium), reported by Alex.'])
        ->and($post['labels'])->toBe(['AUC', 'Front end'])
        ->and($html)->not->toContain('Picked up from')
        ->and($html)->toContain('<h3>AI Development Context</h3>')
        ->and($html)->toContain('<h3>Check the ticket has</h3>')
        ->and($html)->toContain('<strong>Repository:</strong> <a href="https://github.com/acme/shop">https://github.com/acme/shop</a><br>')
        ->and($html)->toContain('<li>Steps to reproduce</li>')
        ->and($html)->toContain("<code>Short line\n\nKey: value\n</code>")
        ->and($html)->toContain('<p>The watched items summary is wrong.</p>');
});

test('the opening post escapes HTML and drops unsafe links', function () {
    [, , $task] = openingPostTask(['source' => Task::SOURCE_JIRA, 'external_id' => 'WEB-1', 'description' => "Picked up from Jira WEB-1.\n\n<script>alert(1)</script> [click](javascript:alert(1))"]);

    $html = (string) app(TaskDescription::class)->present($task)['body'];

    expect($html)->not->toContain('<script>')
        ->and($html)->toContain('&lt;script&gt;')
        ->and($html)->not->toContain('href="javascript:');
});

test('a task typed into Pilot keeps its lines as written, without guessed headings', function () {
    [, , $task] = openingPostTask(['source' => Task::SOURCE_MANUAL, 'description' => "Fix the button\n\nIt breaks on Safari.\nOnly on iOS."]);

    $post = app(TaskDescription::class)->present($task);

    expect($post['intro'])->toBe([])
        ->and((string) $post['body'])->toContain('<p>Fix the button</p>')
        ->and((string) $post['body'])->toContain("It breaks on Safari.<br>\nOnly on iOS.");
});

test('the task page shows the ticket summary and labels above the ticket', function () {
    [$user, $project, $task] = openingPostTask(['source' => Task::SOURCE_JIRA, 'external_id' => 'WEB-5371', 'external_url' => 'https://acme.atlassian.net/browse/WEB-5371', 'description' => jiraTicketDescription()]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('data-ticket-summary', false)
        ->assertSee('Front end')
        ->assertSee('<h3>AI Development Context</h3>', false);
});

test('people from another team cannot see a task\'s opening post', function () {
    [, $project, $task] = openingPostTask(['source' => Task::SOURCE_JIRA, 'external_id' => 'WEB-5371', 'description' => jiraTicketDescription()]);
    $outsider = User::factory()->create();
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($outsider)->get(route('projects.tasks.show', [$project, $task]))->assertNotFound();
});
