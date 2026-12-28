<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

const PREVIEW_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

beforeEach(function () {
    config()->set('services.atlassian', [
        'client_id' => 'atl-client', 'client_secret' => 'atl-secret',
        'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com',
    ]);
});

/** @return array{User, Project, Task} a team member linked to Atlassian, and a Jira task picked up by someone else */
function previewTask(): array
{
    $viewer = User::factory()->create();
    $picker = User::factory()->create();
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Developer]);
    $organisation->members()->attach($picker->id, ['role' => OrganisationRole::Developer]);
    $organisation->jiraConnections()->create(['user_id' => $viewer->id, 'access_token' => 'at-viewer', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $organisation->jiraConnections()->create(['user_id' => $picker->id, 'access_token' => 'at-picker', 'refresh_token' => 'rt-2', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create();

    $task = Task::factory()->for($project)->create([
        'created_by' => $picker->id,
        'source' => Task::SOURCE_JIRA,
        'external_id' => 'WEB-1',
        'external_url' => 'https://acme.atlassian.net/browse/WEB-1',
        'ticket_files' => ['attachments' => [
            ['id' => '20001', 'filename' => 'screen.png', 'mime_type' => 'image/png', 'size' => 70, 'created' => null],
            ['id' => '20002', 'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'size' => 20, 'created' => null],
            ['id' => '20003', 'filename' => 'export.zip', 'mime_type' => 'application/zip', 'size' => 900, 'created' => null],
            ['id' => '20004', 'filename' => 'sneaky.png', 'mime_type' => 'image/png', 'size' => 60, 'created' => null],
            ['id' => '20005', 'filename' => 'gone.pdf', 'mime_type' => 'application/pdf', 'size' => 60, 'created' => null],
        ]],
    ]);

    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/attachment/content/20001' => Http::response(base64_decode(PREVIEW_PNG), 200, ['Content-Type' => 'image/png']),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/attachment/content/20002' => Http::response("Use the staging API\n", 200, ['Content-Type' => 'text/plain']),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/attachment/content/20004' => Http::response('<html><script>alert(1)</script></html>', 200, ['Content-Type' => 'image/png']),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/attachment/content/*' => Http::response('', 404),
    ]);

    return [$viewer, $project, $task];
}

test('the task page opens images, PDFs and text files in a dialog and leaves other files to Jira', function () {
    [$viewer, $project, $task] = previewTask();

    $html = $this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->getContent();

    expect($html)->toContain('data-attachment-dialog')
        ->toContain('data-attachment-preview="'.route('projects.tasks.ticket-files.show', [$project, $task, '20001']).'" data-attachment-kind="image"')
        ->toContain('data-attachment-kind="text"')
        ->toContain('data-attachment-kind="pdf"')
        ->not->toContain(route('projects.tasks.ticket-files.show', [$project, $task, '20003']));
});

test('an image is fetched with the viewer\'s own Atlassian sign-in and never cached', function () {
    [$viewer, $project, $task] = previewTask();

    $response = $this->actingAs($viewer)->get(route('projects.tasks.ticket-files.show', [$project, $task, '20001']))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->getContent())->toBe(base64_decode(PREVIEW_PNG))
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Security-Policy'))->toStartWith("default-src 'none'");
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/attachment/content/20001') && $r->header('Authorization')[0] === 'Bearer at-viewer');
});

test('a text file is served as plain text', function () {
    [$viewer, $project, $task] = previewTask();

    $response = $this->actingAs($viewer)->get(route('projects.tasks.ticket-files.show', [$project, $task, '20002']))->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('text/plain; charset=utf-8')
        ->and($response->getContent())->toBe("Use the staging API\n");
});

test('a file whose bytes don\'t match its name is refused, so HTML can\'t pass as an image', function () {
    [$viewer, $project, $task] = previewTask();

    $response = $this->actingAs($viewer)->get(route('projects.tasks.ticket-files.show', [$project, $task, '20004']))->assertStatus(422);

    expect($response->getContent())->toContain("isn't what its name says")->not->toContain('<script>')
        ->and($response->headers->get('Content-Type'))->toStartWith('text/plain');
});

test('a file Jira no longer has comes back as a message', function () {
    [$viewer, $project, $task] = previewTask();

    $this->actingAs($viewer)->get(route('projects.tasks.ticket-files.show', [$project, $task, '20005']))
        ->assertStatus(422)->assertSee('Jira says this file is gone');
});

test('only files listed on the task, and only types Pilot shows, are fetched', function (string $id, int $status) {
    [$viewer, $project, $task] = previewTask();

    $this->actingAs($viewer)->get(route('projects.tasks.ticket-files.show', [$project, $task, $id]))->assertStatus($status);

    Http::assertNothingSent();
})->with([
    'another ticket\'s file' => ['55555', 404],
    'a zip' => ['20003', 422],
]);

test('someone not linked to Atlassian is asked to link their account', function () {
    [, $project, $task] = previewTask();
    $other = User::factory()->create();
    $project->organisation->members()->attach($other->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($other)->get(route('projects.tasks.ticket-files.show', [$project, $task, '20001']))
        ->assertStatus(422)->assertSee('Link your Atlassian account');

    Http::assertNothingSent();
});

test('another team can\'t open a task\'s files', function () {
    [, $project, $task] = previewTask();
    $outsider = User::factory()->create();
    Organisation::factory()->create()->members()->attach($outsider->id, ['role' => OrganisationRole::Owner]);

    $this->actingAs($outsider)->get(route('projects.tasks.ticket-files.show', [$project, $task, '20001']))->assertNotFound();

    Http::assertNothingSent();
});
