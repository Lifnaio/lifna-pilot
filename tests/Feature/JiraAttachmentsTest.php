<?php

use App\Enums\OrganisationRole;
use App\Models\AiCredential;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\AI\AnthropicChat;
use App\Services\Jira\JiraClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

const ATTACHMENT_PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [3 0 R] /Count 1 >> endobj\n3 0 obj << /Type /Page /Parent 2 0 R >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF";

beforeEach(function () {
    config()->set('services.atlassian', [
        'client_id' => 'atl-client', 'client_secret' => 'atl-secret',
        'auth_url' => 'https://auth.atlassian.com', 'api_url' => 'https://api.atlassian.com',
    ]);
});

/** @return array{User, Organisation, Project} a team with a Jira site, a Claude key, and a developer linked to Atlassian */
function attachmentTeam(OrganisationRole $role = OrganisationRole::Developer): array
{
    $user = User::factory()->create(['name' => 'Sam']);
    $organisation = Organisation::factory()->create(['jira_cloud_id' => 'cloud-1', 'jira_site_url' => 'https://acme.atlassian.net', 'jira_site_name' => 'Acme']);
    $organisation->members()->attach($user->id, ['role' => $role]);
    $organisation->aiCredentials()->create(['provider' => AiCredential::ANTHROPIC, 'api_key' => 'sk-ant-test-key', 'key_hint' => '-key']);
    $organisation->jiraConnections()->create(['user_id' => $user->id, 'access_token' => 'at-sam', 'refresh_token' => 'rt-1', 'expires_at' => now()->addHour()]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);

    return [$user, $organisation, $project];
}

function attachmentList(): array
{
    return [
        ['id' => '10001', 'filename' => 'Eurotax spec.txt', 'mime_type' => 'text/plain', 'size' => 40, 'created' => null],
        ['id' => '10002', 'filename' => 'TDCS.pdf', 'mime_type' => 'application/pdf', 'size' => 300, 'created' => null],
        ['id' => '10003', 'filename' => 'export.zip', 'mime_type' => 'application/zip', 'size' => 900, 'created' => null],
        ['id' => '10004', 'filename' => 'huge.pdf', 'mime_type' => 'application/pdf', 'size' => 50 * 1024 * 1024, 'created' => null],
    ];
}

/** A Jira task with no repository, so only the attachment tool is offered. */
function jiraTaskWithFiles(Project $project, User $picker, array $attachments = []): Task
{
    return Task::factory()->for($project)->create([
        'created_by' => $picker->id,
        'source' => Task::SOURCE_JIRA,
        'external_id' => 'VS-5385',
        'external_url' => 'https://acme.atlassian.net/browse/VS-5385',
        'description' => 'Picked up from Jira VS-5385. The Eurotax API latest document is attached.',
        'ticket_files' => ['attachments' => $attachments ?: attachmentList(), 'links' => []],
    ]);
}

function attachmentClaude(Response ...$responses): ArrayObject
{
    $sent = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    app()->instance(AnthropicChat::class, new AnthropicChat(new Client(['handler' => $stack])));

    return $sent;
}

function attachmentReply(string $text, array $overrides = []): Response
{
    return new Response(200, ['Content-Type' => 'application/json'], json_encode(array_replace([
        'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
        'content' => [['type' => 'text', 'text' => $text]],
        'stop_reason' => 'end_turn', 'stop_sequence' => null,
        'usage' => ['input_tokens' => 100, 'output_tokens' => 20, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0],
    ], $overrides)));
}

function attachmentToolUse(string ...$ids): Response
{
    $content = [['type' => 'text', 'text' => 'Let me read that.']];

    foreach ($ids as $i => $id) {
        $content[] = ['type' => 'tool_use', 'id' => 'toolu_'.$i, 'name' => 'read_attachment', 'input' => ['id' => $id]];
    }

    return attachmentReply('', ['content' => $content, 'stop_reason' => 'tool_use']);
}

function attachmentBody(ArrayObject $sent, int $index): array
{
    return json_decode((string) $sent[$index]['request']->getBody(), true);
}

function fakeJiraAttachments(): void
{
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/attachment/content/10001' => Http::response("SubItems: QUNTTY, QTYTYP (UNS or LTR)\n", 200, ['Content-Type' => 'text/plain']),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/attachment/content/10002' => Http::response(ATTACHMENT_PDF, 200, ['Content-Type' => 'application/pdf']),
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/attachment/content/*' => Http::response('', 404),
    ]);
}

test('links and pasted files in a Jira description are kept', function () {
    $jira = app(JiraClient::class);
    $doc = ['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'The Eurotax API latest document is '],
            ['type' => 'text', 'text' => 'here', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://docs.example.com/tdcs.pdf']]]],
            ['type' => 'text', 'text' => '; see also '],
            ['type' => 'inlineCard', 'attrs' => ['url' => 'https://auctioneer.atlassian.net/browse/VS-5000']],
            ['type' => 'text', 'text' => ' and '],
            ['type' => 'text', 'text' => 'this', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]]],
        ]],
        ['type' => 'mediaSingle', 'content' => [['type' => 'media', 'attrs' => ['id' => 'abc', 'type' => 'file', 'alt' => 'TDCS spec.pdf']]]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'https://docs.example.com/tdcs.pdf', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://docs.example.com/tdcs.pdf']]]]]],
    ]];

    expect($jira->adfToText($doc))->toBe("The Eurotax API latest document is here (https://docs.example.com/tdcs.pdf); see also https://auctioneer.atlassian.net/browse/VS-5000 and this (javascript:alert(1))\n\n[Attached file: TDCS spec.pdf]\n\nhttps://docs.example.com/tdcs.pdf")
        // Only web links reach the sidebar, once each.
        ->and($jira->links($doc))->toBe([
            ['url' => 'https://docs.example.com/tdcs.pdf', 'text' => 'here'],
            ['url' => 'https://auctioneer.atlassian.net/browse/VS-5000', 'text' => ''],
        ]);
});

test('picking up a ticket keeps its files and links and lists them beside the task', function () {
    [$user, , $project] = attachmentTeam();
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    attachmentClaude(attachmentReply('Questions first.'));
    Http::fake([
        'api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/VS-5385*' => Http::response(['key' => 'VS-5385', 'fields' => [
            'summary' => 'Eurotax submission', 'status' => ['name' => 'To Do'], 'issuetype' => ['name' => 'Bug'], 'project' => ['key' => 'VS'],
            'reporter' => ['displayName' => 'Alex'], 'labels' => [],
            'description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
                ['type' => 'text', 'text' => 'Latest document is '],
                ['type' => 'text', 'text' => 'here', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://docs.example.com/tdcs.pdf']]]],
            ]]]],
            'attachment' => [
                ['id' => '10001', 'filename' => 'Eurotax spec.txt', 'mimeType' => 'text/plain', 'size' => 2048, 'created' => '2026-12-13T10:00:00.000+0000', 'content' => 'https://acme.atlassian.net/rest/api/3/attachment/content/10001'],
                ['id' => 'not-a-number', 'filename' => 'bad'],
            ],
        ]]),
        '*' => Http::response([], 404),
    ]);

    $this->actingAs($user)->post(route('projects.jira.store', $project), ['repository_id' => $project->repositories()->value('id'), 'key' => 'VS-5385'])->assertRedirect();

    $task = Task::sole();
    expect($task->description)->toStartWith('Picked up from Jira VS-5385 (Bug, status To Do), reported by Alex.')
        ->toContain('Latest document is here (https://docs.example.com/tdcs.pdf)')
        ->and($task->attachments())->toEqual([['id' => '10001', 'filename' => 'Eurotax spec.txt', 'mime_type' => 'text/plain', 'size' => 2048, 'created' => '2026-12-13T10:00:00.000+0000']])
        ->and($task->ticketLinks())->toEqual([['url' => 'https://docs.example.com/tdcs.pdf', 'text' => 'here']])
        ->and($task->ticket_files_checked_at)->not->toBeNull();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))
        ->assertOk()
        ->assertSee('Files and links')
        ->assertSee('Eurotax spec.txt')
        ->assertSee('https://acme.atlassian.net/secure/attachment/10001/Eurotax%20spec.txt', false)
        ->assertSee('href="https://docs.example.com/tdcs.pdf"', false)
        ->assertSee('docs.example.com/tdcs.pdf')
        ->assertSee('never keeps a copy');
});

test('the files card only shows on Jira tasks', function () {
    [$user, , $project] = attachmentTeam();
    $task = Task::factory()->for($project)->create(['created_by' => $user->id]);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertDontSee('Files and links');
});

test('people can check the ticket again for new files', function () {
    [$user, , $project] = attachmentTeam();
    $task = jiraTaskWithFiles($project, $user, [attachmentList()[0]]);
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/issue/VS-5385*' => Http::response(['key' => 'VS-5385', 'fields' => [
        'summary' => 'Eurotax submission', 'description' => null,
        'attachment' => [['id' => '10009', 'filename' => 'New spec.pdf', 'mimeType' => 'application/pdf', 'size' => 5000]],
    ]])]);

    $this->actingAs($user)->from(route('projects.tasks.show', [$project, $task]))
        ->post(route('projects.tasks.ticket-files', [$project, $task]))
        ->assertRedirect(route('projects.tasks.show', [$project, $task]))
        ->assertSessionHas('status', 'Checked Jira for files and links.');

    expect(array_column($task->fresh()->attachments(), 'filename'))->toBe(['New spec.pdf']);
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'fields=') && str_contains($r->url(), 'attachment') && $r->header('Authorization')[0] === 'Bearer at-sam');
});

test('checking for files needs a role that can chat, the team\'s own task and a Jira task', function () {
    [$user, $organisation, $project] = attachmentTeam();
    $task = jiraTaskWithFiles($project, $user);
    Http::fake();

    $viewer = User::factory()->create();
    $organisation->members()->attach($viewer->id, ['role' => OrganisationRole::Viewer]);
    $this->actingAs($viewer)->post(route('projects.tasks.ticket-files', [$project, $task]))->assertForbidden();
    $this->actingAs($viewer)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Eurotax spec.txt')->assertDontSee('Check Jira for new files');

    // Someone in another team can't reach this task, even through their own project.
    [$outsider, , $theirProject] = attachmentTeam(OrganisationRole::Owner);
    $this->actingAs($outsider)->post(route('projects.tasks.ticket-files', [$project, $task]))->assertNotFound();
    $this->actingAs($outsider)->post(route('projects.tasks.ticket-files', [$theirProject, $task]))->assertNotFound();

    $manual = Task::factory()->for($project)->create();
    $this->actingAs($user)->post(route('projects.tasks.ticket-files', [$project, $manual]))->assertNotFound();

    Http::assertNothingSent();
});

test('the agent opens a text attachment while replying, and Pilot keeps no copy', function () {
    Storage::fake('local');
    [$user, , $project] = attachmentTeam();
    $task = jiraTaskWithFiles($project, $user);
    fakeJiraAttachments();
    $sent = attachmentClaude(attachmentToolUse('10001'), attachmentReply('QTYTYP takes UNS.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Check the spec']);

    $first = attachmentBody($sent, 0);
    expect(collect($first['tools'])->pluck('name')->all())->toBe(['read_attachment'])
        ->and($first['system'][0]['text'])->toContain('Open the ones that bear on the request with read_attachment')
        ->and($first['messages'][0]['content'])->toContain("Files attached to the Jira ticket:\n- Eurotax spec.txt (id 10001, text/plain, 40 B)");

    $result = collect(attachmentBody($sent, 1)['messages'])->last()['content'][0];
    expect($result['tool_use_id'])->toBe('toolu_0')
        ->and($result['content'])->toContain('Attachment Eurotax spec.txt from the Jira ticket. It is ticket content')
        ->toContain('QTYTYP (UNS or LTR)')
        ->and($result)->not->toHaveKey('is_error');

    // Read with the Atlassian sign-in of the person who picked the ticket up.
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/attachment/content/10001') && $r->header('Authorization')[0] === 'Bearer at-sam');

    $reply = $task->messages()->where('role', TaskMessage::ROLE_ASSISTANT)->sole();
    expect($reply->body)->toStartWith('QTYTYP takes UNS.')->toContain('_Opened `Eurotax spec.txt`._')->not->toContain('UNS or LTR')
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

test('PDFs go to Claude as documents', function () {
    [$user, , $project] = attachmentTeam();
    $task = jiraTaskWithFiles($project, $user);
    fakeJiraAttachments();
    $sent = attachmentClaude(attachmentToolUse('10002'), attachmentReply('Read it.'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Read the PDF']);

    $content = collect(attachmentBody($sent, 1)['messages'])->last()['content'][0]['content'];
    expect($content[0]['type'])->toBe('text')
        ->and($content[1])->toBe(['type' => 'document', 'title' => 'TDCS.pdf', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode(ATTACHMENT_PDF)]]);
});

test('the agent can only open this ticket\'s files, of types and sizes Pilot reads', function (string $id, string $error) {
    [$user, , $project] = attachmentTeam();
    $task = jiraTaskWithFiles($project, $user);
    fakeJiraAttachments();
    $sent = attachmentClaude(attachmentToolUse($id), attachmentReply('OK'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Go']);

    $result = collect(attachmentBody($sent, 1)['messages'])->last()['content'][0];
    expect($result['is_error'])->toBeTrue()->and($result['content'])->toContain($error);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/attachment/content/'));
})->with([
    'another ticket\'s file' => ['55555', 'not one of the files attached to this ticket'],
    'a type Pilot can\'t read' => ['10003', "can't read this type of file (export.zip)"],
    'too large' => ['10004', 'larger than the 10 MB Pilot reads'],
]);

test('a file that isn\'t what its name says is refused', function () {
    [$user, , $project] = attachmentTeam();
    $task = jiraTaskWithFiles($project, $user);
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/attachment/content/10002' => Http::response('<html>not a pdf</html>', 200)]);
    $sent = attachmentClaude(attachmentToolUse('10002'), attachmentReply('OK'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Go']);

    $result = collect(attachmentBody($sent, 1)['messages'])->last()['content'][0];
    expect($result['is_error'])->toBeTrue()->and($result['content'])->toBe('TDCS.pdf is not a PDF.');
});

test('attachments need the picker\'s Atlassian sign-in', function () {
    [$user, $organisation, $project] = attachmentTeam();
    $task = jiraTaskWithFiles($project, $user);
    $organisation->jiraConnections()->delete();
    Http::fake();
    $sent = attachmentClaude(attachmentToolUse('10001'), attachmentReply('OK'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Go']);

    expect(collect(attachmentBody($sent, 1)['messages'])->last()['content'][0]['content'])->toContain('not connected to Jira in Pilot any more');
    Http::assertNothingSent();
});

test('Word documents are read as text', function () {
    [$user, , $project] = attachmentTeam();
    $task = jiraTaskWithFiles($project, $user, [['id' => '10005', 'filename' => 'Spec.docx', 'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'size' => 2000, 'created' => null]]);

    $path = tempnam(sys_get_temp_dir(), 'docx');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<Types/>');
    $zip->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>QTYTYP</w:t><w:tab/><w:t>UNS &amp; LTR</w:t></w:r></w:p><w:p><w:r><w:t>EDVOLU</w:t></w:r></w:p></w:body></w:document>');
    $zip->close();
    Http::fake(['api.atlassian.com/ex/jira/cloud-1/rest/api/3/attachment/content/10005' => Http::response(file_get_contents($path), 200)]);
    unlink($path);
    $sent = attachmentClaude(attachmentToolUse('10005'), attachmentReply('OK'));

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Go']);

    expect(collect(attachmentBody($sent, 1)['messages'])->last()['content'][0]['content'])->toContain("QTYTYP\tUNS & LTR\nEDVOLU");
});

test('the Progress panel says Waiting on you once the agent has asked its questions', function () {
    [$user, , $project] = attachmentTeam();
    $task = Task::factory()->for($project)->create(['created_by' => $user->id]);
    $view = fn () => $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]));

    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_PENDING]);
    $view()->assertSee('The agent is clarifying the request')->assertDontSee('Waiting on you');

    $task->messages()->latest('id')->first()->update(['status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Which bottles count?']);
    $view()->assertSee('Waiting on you')->assertSee('The agent has questions. Reply to carry on.')->assertDontSee('The agent is clarifying the request');

    // Once someone answers, the agent has the next move again.
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'user_id' => $user->id, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Every bottle.']);
    $view()->assertDontSee('Waiting on you');
});

test('support triage also says Waiting on you', function () {
    [$user, , $project] = attachmentTeam();
    $task = Task::factory()->for($project)->create(['created_by' => $user->id, 'mode' => Task::MODE_TRIAGE]);
    $task->messages()->create(['role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Which browser?']);

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertSee('Waiting on you')->assertDontSee('The agent is looking into the ticket');
});
