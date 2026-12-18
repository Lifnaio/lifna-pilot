<?php

use App\Enums\OrganisationRole;
use App\Jobs\GenerateAgentReply;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Services\Tasks\PullRequestSync;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

function instantSetup(): array
{
    $user = User::factory()->create(['name' => 'Sam Rivers']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Developer]);
    $project = Project::factory()->for($organisation)->create();
    $repository = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop', 'github_repository_id' => 555]);
    $task = Task::factory()->for($project)->create([
        'project_repository_id' => $repository->id, 'created_by' => $user->id, 'title' => 'Docs',
        'status' => Task::STATUS_PR_OPEN, 'branch' => 'pilot/task-1-docs', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/shop/pull/7',
    ]);

    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);
    config()->set('services.github', [...config('services.github'), 'app_id' => '1', 'app_slug' => 'pilot', 'client_id' => 'Iv1', 'client_secret' => 'x', 'private_key' => base64_encode($pem), 'api_url' => 'https://api.github.com']);
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 'ghs'], 201),
        'api.github.com/repos/acme/shop/pulls/7' => Http::response(['state' => 'open', 'merged' => false, 'draft' => false, 'head' => [], 'base' => ['ref' => 'main']]),
    ]);

    return [$user, $project, $task];
}

test('the task page shown after sending a message does not wait on GitHub, and the chat checks the pull request soon after', function () {
    Bus::fake([GenerateAgentReply::class]);
    [$user, $project, $task] = instantSetup();

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'Tighten the copy'])
        ->assertRedirect(route('projects.tasks.show', [$project, $task]).'#latest');
    $this->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('Tighten the copy');

    Http::assertNothingSent();

    $this->travel(PullRequestSync::POSTPONE_SECONDS + 1)->seconds();
    $this->get(route('projects.tasks.messages', [$project, $task]))->assertOk();

    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/repos/acme/shop/pulls/7'));
});

test('a message that could not be sent leaves the pull request check alone', function () {
    [$user, $project, $task] = instantSetup();
    $task->update(['planned_ahead_at' => now(), 'picked_up_at' => null]);

    $this->actingAs($user)->post(route('projects.tasks.messages.store', [$project, $task]), ['body' => 'hi']);

    expect(cache()->has("pilot:pr-check:{$task->id}"))->toBeFalse();
});

test('the task page has the message shown while it sends, under the sender\'s own name', function () {
    [$user, $project, $task] = instantSetup();

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()
        ->assertSee('data-sending-template', false)
        ->assertSeeInOrder(['data-sending-template', 'Sam Rivers', 'Sending…'], false);
});

test('pages preload links on hover, but never sign-out, sign-in callbacks or screenshots', function () {
    [$user] = instantSetup();

    $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();

    preg_match('#<script type="speculationrules"[^>]*>(.*?)</script>#s', $html, $match);
    $rules = json_decode($match[1] ?? '', true);
    $where = $rules['prefetch'][0]['where']['and'] ?? [];

    expect($rules['prefetch'][0]['eagerness'])->toBe('moderate')
        ->and($where[0])->toBe(['href_matches' => '/*'])
        ->and($where[1]['not']['href_matches'])->toContain('/logout', '/*/callback', '/projects/*/tasks/*/images/*')
        ->and($where[2]['not']['selector_matches'])->toContain('[data-no-prefetch]');
});
