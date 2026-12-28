<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\FeatureRequest;
use App\Models\FeatureVote;
use App\Models\Organisation;
use App\Models\User;
use App\Services\Accounts\AccountEraser;
use App\Services\Accounts\PersonalDataExport;
use App\Services\Feedback\BuildCommit;
use App\Services\GitHub\GitHubApp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

const RUNNING_COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

function featureIssue(int $number, string $title, array $more = []): array
{
    return ['number' => $number, 'title' => $title, 'body' => "## Why\n\nBecause **people** asked.\n\n## Done when\n\nInternal detail.", 'html_url' => "https://github.com/acme/pilot/issues/{$number}", ...$more];
}

/** GitHub as it answers for acme/pilot. The App is installed on it only when $installed. */
function fakePilotRepository(array $issues = [], bool $installed = false): void
{
    config(['pilot.feedback.repository' => 'acme/pilot', 'app.version' => null, 'app.commit' => RUNNING_COMMIT]);

    if ($installed) {
        test()->partialMock(GitHubApp::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('repositoryInstallation')->with('acme/pilot')->andReturn(77);
            $mock->shouldReceive('installationToken')->with(77)->andReturn('token-77');
        });
    }

    Http::preventStrayRequests();
    Http::fake([
        'api.github.com/repos/acme/pilot/issues/12' => Http::response(featureIssue(12, 'Dark emails')),
        'api.github.com/repos/acme/pilot/issues/13' => Http::response(featureIssue(13, 'A pull request', ['pull_request' => []])),
        'api.github.com/repos/acme/pilot/issues/99' => Http::response([], 404),
        'api.github.com/repos/acme/pilot/issues*' => fn ($request) => $request->method() === 'POST'
            ? Http::response(featureIssue(40, $request['title']), 201)
            : Http::response($issues),
        'api.github.com/repos/acme/pilot/tags*' => Http::response([
            ['name' => 'v0.3.0', 'commit' => ['sha' => str_repeat('b', 40)]],
            ['name' => 'v0.2.0', 'commit' => ['sha' => RUNNING_COMMIT]],
        ]),
        'api.github.com/repos/acme/pilot/releases*' => Http::response([
            ['tag_name' => 'v0.4.0', 'body' => 'Not out yet', 'html_url' => 'https://github.com/acme/pilot/releases/tag/v0.4.0', 'published_at' => null, 'draft' => true],
            ['tag_name' => 'v0.3.0', 'body' => 'Newer things', 'html_url' => 'https://github.com/acme/pilot/releases/tag/v0.3.0', 'published_at' => '2026-12-27T09:00:00Z'],
            ['tag_name' => 'v0.2.0', 'body' => "- Votes <script>alert(1)</script>\n- [bad](javascript:alert(1))", 'html_url' => 'https://github.com/acme/pilot/releases/tag/v0.2.0', 'published_at' => '2026-12-26T09:00:00Z'],
        ]),
    ]);
}

test('guests are sent to sign in', function () {
    $this->get('/whats-new')->assertRedirect('/login');
    $this->post('/whats-new/features/12/vote')->assertRedirect('/login');
});

test('without a repository the page shows the version alone and GitHub is never asked', function () {
    config(['pilot.feedback.repository' => null, 'app.version' => '0.1.0']);
    Http::preventStrayRequests();
    Http::fake();

    $this->actingAs(User::factory()->create())->get('/whats-new')->assertOk()->assertSee('0.1.0')->assertDontSee('Request a feature')->assertDontSee('Vote on features');
    $this->get('/whats-new/request')->assertNotFound();
    $this->post('/whats-new/request', ['title' => 'A', 'body' => 'B'])->assertNotFound();
    $this->post('/whats-new/features/12/vote')->assertNotFound();
    Http::assertNothingSent();
});

test('the release in use is the one whose tag points at the commit Pilot was built from, not the newest', function () {
    fakePilotRepository();

    $page = $this->actingAs(User::factory()->create())->get('/whats-new')->assertOk()
        ->assertSeeInOrder(['You are using Pilot', 'v0.2.0', 'Released 26 December 2026'])
        ->assertSeeInOrder(['data-release="v0.3.0"', 'data-release="v0.2.0"', 'In use'], false)
        ->assertDontSee('v0.4.0')
        ->assertDontSee('<script>alert(1)', false)
        ->assertDontSee('javascript:alert', false);

    expect(substr_count($page->getContent(), 'In use'))->toBe(1);
});

test('a build from any other commit says it is not a numbered release', function () {
    fakePilotRepository();
    config(['app.commit' => str_repeat('c', 40)]);

    $this->actingAs(User::factory()->create())->get('/whats-new')->assertSee("isn't a numbered release", false)->assertSee('ccccccc')->assertDontSee('In use');
});

test('a build Pilot could not look up is never said not to be a release', function () {
    config(['pilot.feedback.repository' => null, 'app.version' => null, 'app.commit' => RUNNING_COMMIT]);
    $this->actingAs(User::factory()->create())->get('/whats-new')->assertOk()
        ->assertSee('aaaaaaa')->assertSee("isn't set up to look up which release")->assertDontSee("isn't a numbered release", false);

    config(['pilot.feedback.repository' => 'acme/pilot']);
    Http::fake(['*' => Http::response('down', 500)]);
    $this->get('/whats-new')->assertOk()->assertSee("GitHub didn't answer")->assertDontSee("isn't a numbered release", false);
});

test('the menu names the release without asking GitHub', function () {
    fakePilotRepository();
    $this->actingAs(User::factory()->create());

    $this->get('/help')->assertOk()->assertDontSee('Pilot v0.2.0');
    Http::assertNothingSent();

    $this->get('/whats-new');
    $this->get('/help')->assertSee('Pilot v0.2.0');
});

test('the build commit is read from an archive, a detached checkout or a branch', function () {
    $root = storage_path('framework/testing/build-commit');
    File::deleteDirectory($root);
    File::ensureDirectoryExists("{$root}/.git/refs/heads");

    expect(BuildCommit::read($root))->toBeNull();

    File::put("{$root}/release-commit.txt", '$Format:%H$');
    File::put("{$root}/.git/HEAD", "ref: refs/heads/main\n");
    File::put("{$root}/.git/packed-refs", str_repeat('d', 40)." refs/heads/main\n");
    expect(BuildCommit::read($root))->toBe(str_repeat('d', 40));

    File::put("{$root}/.git/refs/heads/main", str_repeat('e', 40)."\n");
    expect(BuildCommit::read($root))->toBe(str_repeat('e', 40));

    File::put("{$root}/.git/HEAD", str_repeat('f', 40)."\n");
    expect(BuildCommit::read($root))->toBe(str_repeat('f', 40));

    File::put("{$root}/release-commit.txt", RUNNING_COMMIT."\n");
    expect(BuildCommit::read($root))->toBe(RUNNING_COMMIT);

    File::deleteDirectory($root);
});

test('features are the labelled issues, most votes first, with only their first paragraph', function () {
    fakePilotRepository([featureIssue(12, 'Dark emails'), featureIssue(11, 'Passkeys <b>now</b>'), featureIssue(13, 'A pull request', ['pull_request' => []])]);
    [$me, $other] = User::factory(2)->create();
    FeatureVote::create(['repository' => 'acme/pilot', 'issue_number' => 11, 'user_id' => $other->id]);
    // Votes for a repository named before this one don't carry over to its issues.
    FeatureVote::create(['repository' => 'acme/old', 'issue_number' => 12, 'user_id' => $other->id]);

    $this->actingAs($me)->get('/whats-new')->assertOk()
        ->assertSeeInOrder(['Passkeys <b>now</b>', 'Dark emails'])
        ->assertSee('Because people asked.')
        ->assertSee('Vote for Dark emails, no votes')
        ->assertDontSee('Internal detail')
        ->assertDontSee('A pull request')
        ->assertDontSee($other->name);

    Http::assertSent(fn ($request) => str_contains($request->url(), '/issues') && $request['labels'] === 'open for votes' && $request['state'] === 'open');
});

test('anyone in any team and any role has one vote for each feature, and can take it back', function (OrganisationRole $role) {
    fakePilotRepository([featureIssue(12, 'Dark emails')]);
    $user = User::factory()->create();
    Organisation::factory(2)->create()->each(fn ($team) => $team->members()->attach($user->id, ['role' => $role]));

    $this->actingAs($user)->post('/whats-new/features/12/vote')->assertRedirect(route('whats-new').'#feature-12');
    $this->post('/whats-new/features/12/vote');
    expect(FeatureVote::count())->toBe(1);
    $this->get('/whats-new')->assertSee('aria-pressed="true"', false)->assertSee('Vote for Dark emails, 1 vote');

    FeatureVote::create(['repository' => 'acme/pilot', 'issue_number' => 12, 'user_id' => User::factory()->create()->id]);
    $this->delete('/whats-new/features/12/vote')->assertRedirect();
    expect(FeatureVote::pluck('user_id')->all())->not->toContain($user->id)->toHaveCount(1);
})->with([OrganisationRole::Owner, OrganisationRole::Viewer]);

test('an issue that is not up for votes can\'t be voted for', function () {
    fakePilotRepository([featureIssue(12, 'Dark emails')]);

    $this->actingAs(User::factory()->create())->post('/whats-new/features/11/vote')->assertRedirect(route('whats-new'))->assertSessionHas('error');
    expect(FeatureVote::count())->toBe(0);
});

test('voting and asking need a confirmed email', function () {
    fakePilotRepository([featureIssue(12, 'Dark emails')]);
    $this->actingAs(User::factory()->unverified()->create());

    $this->post('/whats-new/features/12/vote')->assertRedirect();
    $this->post('/whats-new/request', ['title' => 'A', 'body' => 'B'])->assertRedirect();
    expect(FeatureVote::count())->toBe(0)->and(FeatureRequest::count())->toBe(0);
});

test('when GitHub fails the last list stays, and with none the page says so', function () {
    config(['pilot.feedback.repository' => 'acme/pilot', 'app.version' => null, 'app.commit' => RUNNING_COMMIT]);
    $up = true;
    Http::fake(function ($request) use (&$up) {
        return $up ? Http::response(str_contains($request->url(), '/issues') ? [featureIssue(12, 'Dark emails')] : []) : Http::response('down', 500);
    });
    $this->actingAs(User::factory()->create());

    $this->get('/whats-new')->assertSee('Dark emails');
    $up = false;
    $this->travel(11)->minutes();
    $this->get('/whats-new')->assertOk()->assertSee('Dark emails');

    Cache::flush();
    $this->get('/whats-new')->assertOk()->assertSee("The list couldn't be loaded");
});

test('a request is seen by its sender and super admins only, whatever team they share', function () {
    fakePilotRepository();
    [$sender, $teammate, $outsider] = User::factory(3)->create();
    Organisation::factory()->create()->members()->attach([$sender->id => ['role' => OrganisationRole::Owner], $teammate->id => ['role' => OrganisationRole::Owner]]);

    $this->actingAs($sender)->post('/whats-new/request', ['title' => 'Export for Northwind', 'body' => 'They want a CSV.'])->assertRedirect(route('whats-new'));
    $this->get('/whats-new')->assertSee('Export for Northwind')->assertSee('Waiting for review');

    foreach ([$teammate, $outsider] as $other) {
        $this->actingAs($other)->get('/whats-new')->assertDontSee('Northwind');
        $this->get('/admin/feature-requests')->assertNotFound();
        $this->post('/admin/feature-requests/'.FeatureRequest::sole()->id.'/decline')->assertNotFound();
    }

    expect(FeatureRequest::sole()->status)->toBe(FeatureRequest::PENDING)
        ->and(AuditEvent::where('action', 'feature.requested')->sole()->metadata)->toBeNull();
    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
});

test('a request needs a title and a description', function () {
    fakePilotRepository();

    $this->actingAs(User::factory()->create())->post('/whats-new/request', ['title' => str_repeat('a', 151)])->assertSessionHasErrors(['title', 'body']);
});

function featureAdmin(): User
{
    $admin = User::factory()->create();
    $admin->forceFill(['super_admin_at' => now(), 'two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();
    test()->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);

    return $admin;
}

test('a super admin adds a request to GitHub in their own wording, once, and the sender starts with a vote', function () {
    fakePilotRepository(installed: true);
    $request = FeatureRequest::factory()->create(['title' => 'Export for Northwind', 'body' => 'Northwind wants it.']);
    featureAdmin();

    $this->get('/admin/feature-requests')->assertOk()->assertSee('Export for Northwind')->assertSee('Add to GitHub');
    $this->post("/admin/feature-requests/{$request->id}/publish", ['title' => 'Export to CSV', 'body' => 'Download a report.'])->assertSessionHasNoErrors();
    $this->post("/admin/feature-requests/{$request->id}/publish", ['title' => 'Again', 'body' => 'Again'])->assertSessionHasErrors('request');

    $posts = Http::recorded(fn ($sent) => $sent->method() === 'POST');
    expect($posts)->toHaveCount(1)
        ->and($posts[0][0]->data())->toBe(['title' => 'Export to CSV', 'body' => 'Download a report.', 'labels' => ['open for votes']])
        ->and($request->fresh())->status->toBe(FeatureRequest::ADDED)->issue_number->toBe(40)
        ->and(FeatureVote::sole())->issue_number->toBe(40)->user_id->toBe($request->user_id)
        ->and(AuditEvent::where('action', 'platform.feature_request_published')->count())->toBe(1);

    $this->actingAs($request->user)->get('/whats-new')->assertSee('https://github.com/acme/pilot/issues/40', false)->assertSee('Added');
});

test('when GitHub refuses the issue the request keeps waiting', function () {
    config(['pilot.feedback.repository' => 'acme/pilot']);
    $this->partialMock(GitHubApp::class, function ($mock) {
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $mock->shouldReceive('repositoryInstallation')->andReturn(77);
        $mock->shouldReceive('createIssue')->andThrow(new RuntimeException('no'));
    });
    $request = FeatureRequest::factory()->create();
    featureAdmin();

    $this->post("/admin/feature-requests/{$request->id}/publish", ['title' => 'A', 'body' => 'B'])->assertSessionHasErrors('title');
    expect($request->fresh()->status)->toBe(FeatureRequest::PENDING);
});

test('a request can be linked to a real issue, or declined with a reason its sender sees', function () {
    fakePilotRepository();
    [$same, $no] = FeatureRequest::factory(2)->create();
    featureAdmin();

    $this->get('/admin/feature-requests')->assertSee('Install the Pilot GitHub App')->assertDontSee('Add to GitHub');
    foreach ([99, 13] as $wrong) {
        $this->post("/admin/feature-requests/{$same->id}/link", ['issue_number' => $wrong])->assertSessionHasErrors('issue_number');
    }
    $this->post("/admin/feature-requests/{$same->id}/link", ['issue_number' => 12])->assertSessionHasNoErrors();
    $this->post("/admin/feature-requests/{$no->id}/decline", ['reply' => 'Jira already does this.'])->assertSessionHasNoErrors();

    expect($same->fresh()->issue_number)->toBe(12)->and(FeatureVote::sole()->user_id)->toBe($same->user_id);
    $this->actingAs($no->user)->get('/whats-new')->assertSee('Not planned')->assertSee('Jira already does this.');
});

test('votes and requests are in a person\'s export and go when they are erased', function () {
    $user = User::factory()->create();
    FeatureVote::create(['repository' => 'acme/pilot', 'issue_number' => 12, 'user_id' => $user->id]);
    FeatureRequest::factory()->create(['user_id' => $user->id, 'title' => 'Dark emails']);

    $export = app(PersonalDataExport::class)->build($user);
    expect($export['feature_votes'][0]['issue'])->toBe(12)->and($export['feature_requests'][0]['title'])->toBe('Dark emails');

    app(AccountEraser::class)->erase(featureAdmin(), $user);
    expect(FeatureVote::count())->toBe(0)->and(FeatureRequest::count())->toBe(0);
});
