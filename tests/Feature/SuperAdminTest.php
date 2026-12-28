<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskMessage;
use App\Models\User;

function superAdmin(): User
{
    $user = User::factory()->create(['name' => 'Chris']);
    $user->forceFill(['super_admin_at' => now(), 'two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();

    return $user;
}

function adminTeam(string $name = 'Acme Agency'): array
{
    $owner = User::factory()->create(['name' => 'Olive Owner', 'email' => 'olive@'.str($name)->slug().'.test']);
    $organisation = Organisation::factory()->create(['name' => $name]);
    $organisation->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);

    return [$owner, $organisation, $project];
}

test('the command grants super admin by email and records it', function () {
    $user = User::factory()->create(['email' => 'chris@example.test']);

    $this->artisan('pilot:super-admin', ['email' => 'chris@example.test'])
        ->expectsOutputToContain('is now a super admin')
        ->assertSuccessful();

    expect($user->fresh()->isSuperAdmin())->toBeTrue();

    $event = AuditEvent::where('action', 'platform.super_admin_granted')->sole();
    expect($event->organisation_id)->toBeNull()
        ->and($event->subject->is($user))->toBeTrue()
        ->and($event->metadata)->toBe(['via' => 'console']);
});

test('the command revokes super admin and records it', function () {
    $user = superAdmin();

    $this->artisan('pilot:super-admin', ['email' => $user->email, '--revoke' => true])
        ->expectsOutputToContain('no longer a super admin')
        ->assertSuccessful();

    expect($user->fresh()->isSuperAdmin())->toBeFalse()
        ->and(AuditEvent::where('action', 'platform.super_admin_revoked')->count())->toBe(1);
});

test('the command fails for an unknown email and changes nothing when nothing changes', function () {
    $this->artisan('pilot:super-admin', ['email' => 'nobody@example.test'])->assertFailed();

    $user = superAdmin();
    $this->artisan('pilot:super-admin', ['email' => $user->email])->expectsOutputToContain('already')->assertSuccessful();

    expect(AuditEvent::count())->toBe(0);
});

test('super admin cannot be granted through a web form', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->put('/user/profile-information', [
        'name' => 'Sneaky', 'email' => $user->email, 'super_admin_at' => now()->toDateTimeString(),
    ]);

    expect($user->fresh()->isSuperAdmin())->toBeFalse()
        ->and((new User)->isFillable('super_admin_at'))->toBeFalse();
});

test('a super admin without two-factor authentication sets it up before the area opens, and comes back to the page they asked for', function () {
    $user = superAdmin();
    $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.teams'))->assertRedirect(route('settings.two-factor.setup'));
    $this->get(route('settings.two-factor.setup'))->assertOk()->assertSee('The super admin area needs a code from your phone');
    $this->post(route('admin.users.block', User::factory()->create()))->assertRedirect(route('settings.two-factor.setup'));
    $this->get(route('dashboard'))->assertOk();

    $user->forceFill(['two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();
    $this->get(route('settings.two-factor.continue'))->assertRedirect(route('admin.teams'));
    $this->get(route('admin.teams'))->assertOk();
});

test('everyone else gets a 404 from every super admin page, team owners included', function (string $route) {
    [$owner, $organisation] = adminTeam();

    $url = route($route, $route === 'admin.teams.show' ? $organisation : []);

    $this->actingAs($owner)->get($url)->assertNotFound();
    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));
})->with(['admin.overview', 'admin.teams', 'admin.teams.show', 'admin.users']);

test('super admins confirm their password before the area opens', function () {
    $this->actingAs(superAdmin())->get(route('admin.overview'))->assertRedirect(route('password.confirm'));
});

test('the sidebar links to the area only for super admins', function () {
    [$owner] = adminTeam();

    $this->actingAs($owner)->get(route('dashboard'))->assertDontSee('Super admin');
    $this->actingAs(superAdmin())->get(route('dashboard'))->assertSee('Super admin')->assertSee(route('admin.overview'));
});

test('a super admin in no team lands on a way into the area, not on links that lead nowhere', function () {
    $admin = superAdmin();

    $page = $this->actingAs($admin)->get(route('dashboard'))->assertOk()
        ->assertSee('You look after this Pilot installation')
        ->assertSee('Open Super admin')
        ->assertSee('data-super-admin-entry', false)
        ->assertDontSee("You're not in a team");

    // Tasks, repositories and workflows belong to a team, so nothing on the page may point at them.
    preg_match_all('/href="([^"#]+)"/', $page->getContent(), $links);
    foreach (collect($links[1])->map(fn ($url) => html_entity_decode($url))->filter(fn ($url) => str_starts_with($url, url('/')) && ! preg_match('~/build/|\.(ico|svg|png|webmanifest)$~', $url))->unique() as $url) {
        expect($this->get($url)->getStatusCode())->toBeLessThan(400, $url);
    }
});

test('people outside the area are never offered it, in a team or not', function () {
    [$owner] = adminTeam();

    foreach ([$owner, User::factory()->create()] as $person) {
        $this->actingAs($person)->get(route('dashboard'))->assertOk()
            ->assertDontSee('data-super-admin-entry', false)->assertDontSee(route('admin.overview'));
    }
});

test('the password check says it opens the area, and leads back into it', function () {
    $admin = superAdmin();

    $this->actingAs($admin)->get(route('admin.users'))->assertRedirect(route('password.confirm'));
    $this->get(route('password.confirm'))->assertOk()->assertSee('Enter your password to open Super admin')->assertDontSee('change security settings');
    $this->post(route('password.confirm.store'), ['password' => 'wrong'])->assertSessionHasErrors('password');
    $this->get(route('admin.users'))->assertRedirect(route('password.confirm'));
    $this->post(route('password.confirm.store'), ['password' => 'password'])->assertRedirect(route('admin.users'));
    $this->get(route('admin.users'))->assertOk()->assertSee('Back to Pilot');
});

test('a password confirmed too long ago is asked for again, and nothing changes meanwhile', function () {
    [$owner, $organisation] = adminTeam();
    $admin = superAdmin();
    $expired = ['auth.password_confirmed_at' => time() - config('auth.password_timeout') - 1];

    $this->actingAs($admin)->withSession($expired)->get(route('admin.overview'))->assertRedirect(route('password.confirm'));
    $this->withSession($expired)->post(route('admin.teams.free-plan', $organisation), ['reason' => 'Charity'])->assertRedirect(route('password.confirm'));
    $this->withSession($expired)->post(route('admin.users.block', $owner), ['reason' => 'Test'])->assertRedirect(route('password.confirm'));

    expect($organisation->fresh()->hasFreePlan())->toBeFalse()->and($owner->fresh()->isBlocked())->toBeFalse();
});

test('the overview totals teams, people, tasks and AI spend across every team', function () {
    [, $acme, $shop] = adminTeam('Acme Agency');
    [, $globex, $site] = adminTeam('Globex');
    Task::factory()->for($shop)->create();
    $task = Task::factory()->for($site)->create();
    $task->messages()->create([
        'role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'ok', 'model' => 'claude-sonnet-5-5',
        'input_tokens' => 1_000_000, 'output_tokens' => 100_000, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0,
    ]);
    $admin = superAdmin();

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.overview'))
        ->assertOk()
        ->assertSee('data-stat="teams">2<', false)
        ->assertSee('data-stat="people">3<', false)
        ->assertSee('data-stat="tasks">2<', false)
        ->assertSee('data-stat="estimated-ai-spend-this-month">$3.00<', false)
        ->assertSee('Globex');

    $this->get(route('admin.billing'))->assertOk()->assertSee('Billing is off on this installation');
});

test('the super admin area replaces the task sidebar with its own sections', function () {
    $this->actingAs(superAdmin())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.teams'))
        ->assertOk()
        ->assertSee('data-admin-sidebar', false)
        ->assertSee('data-back-to-tasks', false)
        ->assertSeeInOrder(['data-admin-link="overview"', 'data-admin-link="teams"', 'data-admin-link="workspaces"', 'data-admin-link="people"', 'data-admin-link="usage"', 'data-admin-link="billing"'], false)
        ->assertSee('Personal workspaces')
        ->assertDontSee('data-new-task', false);
});

test('AI usage lists each team by this month\'s estimated spend, highest first', function () {
    [, , $shop] = adminTeam('Acme Agency');
    [, , $site] = adminTeam('Globex');
    adminTeam('Quiet Co');
    foreach ([[$shop, 1_000_000], [$site, 2_000_000]] as [$project, $tokens]) {
        Task::factory()->for($project)->create()->messages()->create([
            'role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'Private reply text', 'model' => 'claude-sonnet-5-5',
            'input_tokens' => $tokens, 'output_tokens' => 0, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0,
        ]);
    }

    $this->actingAs(superAdmin())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.usage'))
        ->assertOk()
        ->assertSee('data-admin-usage', false)
        ->assertSeeInOrder(['Globex', 'Acme Agency'])
        ->assertDontSee('Quiet Co')
        ->assertDontSee('Private reply text');
});

test('AI usage says so when nothing has been spent', function () {
    $this->actingAs(superAdmin())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.usage'))
        ->assertOk()
        ->assertSee('No AI usage yet');
});

test('billing lists the free plans and discounts super admins granted', function () {
    [, $acme] = adminTeam('Acme Agency');
    [, $globex] = adminTeam('Globex');
    adminTeam('Paying Co');
    $acme->forceFill(['free_plan_granted_at' => now()])->save();
    $globex->forceFill(['discount_percent' => 20, 'discount_months' => 6])->save();

    $this->actingAs(superAdmin())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.billing'))
        ->assertOk()
        ->assertSee('data-admin-grants', false)
        ->assertSee('Acme Agency')
        ->assertSee('20% off for 6 months')
        ->assertDontSee('Paying Co');
});

test('usage and billing are hidden from everyone but super admins, and ask for the password again', function () {
    [$owner] = adminTeam();

    foreach (['admin.usage', 'admin.billing'] as $route) {
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->get(route($route))->assertNotFound();
    }

    $this->flushSession();
    $this->actingAs(superAdmin())->get(route('admin.usage'))->assertRedirect(route('password.confirm'));
});

test('the teams list shows every team with its counts and spend, and searches by name', function () {
    [, $acme, $shop] = adminTeam('Acme Agency');
    Task::factory()->count(2)->for($shop)->create();
    adminTeam('Globex');

    $this->actingAs(superAdmin())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.teams'))
        ->assertOk()
        ->assertSee('Acme Agency')
        ->assertSee('Globex');

    $this->get(route('admin.teams', ['search' => 'acme']))
        ->assertSee('Acme Agency')
        ->assertDontSee('Globex');
});

test('opening a team shows members and counts, never task content, and lands in its audit trail', function () {
    [$owner, $organisation, $project] = adminTeam();
    $task = Task::factory()->for($project)->create(['title' => 'Secret client redesign']);
    ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/secret-client']);
    $task->messages()->create(['role' => TaskMessage::ROLE_USER, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'The launch password is hunter2']);
    $admin = superAdmin();

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.teams.show', $organisation))
        ->assertOk()
        ->assertSee('Olive Owner')
        ->assertSee('olive@acme-agency.test')
        ->assertSee('data-stat="tasks">1<', false)
        ->assertSee('data-stat="repositories">1<', false)
        ->assertDontSee('acme/secret-client')
        ->assertDontSee('Secret client redesign')
        ->assertDontSee('hunter2');

    $event = $organisation->auditEvents()->where('action', 'platform.team_viewed')->sole();
    expect($event->actor_id)->toBe($admin->id);
});

test('deleted teams can still be opened', function () {
    [, $organisation] = adminTeam();
    $organisation->delete();

    $this->actingAs(superAdmin())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.teams.show', $organisation))
        ->assertOk()
        ->assertSee('This team was deleted');
});

test('the people list shows every account and searches by name or email', function () {
    adminTeam();
    $admin = superAdmin();

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSee('Olive Owner')
        ->assertSee('Chris');

    $this->get(route('admin.users', ['search' => 'olive@acme-agency']))
        ->assertSee('Olive Owner')
        ->assertDontSee('data-user="'.$admin->id.'"', false);
});

test('the teams list shows real teams by default and personal workspaces behind a filter, with their owner\'s email', function () {
    adminTeam('Acme Agency');
    $chris = User::factory()->create(['name' => 'Chris Archer', 'email' => 'chris@one.test']);
    $otherChris = User::factory()->create(['name' => 'Chris Archer', 'email' => 'chris@two.test']);
    foreach ([$chris, $otherChris] as $owner) {
        Organisation::factory()->create(['name' => 'Chris Archer', 'personal' => true])->members()->attach($owner->id, ['role' => OrganisationRole::Owner]);
    }

    $this->actingAs(superAdmin())->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.teams'))
        ->assertOk()
        ->assertSee('1 team')
        ->assertSee('Acme Agency')
        ->assertDontSee('Chris Archer')
        ->assertSee('Personal workspaces');

    $this->get(route('admin.teams', ['show' => 'personal']))
        ->assertOk()
        ->assertSee('2 personal workspaces')
        ->assertSee('chris@one.test')
        ->assertSee('chris@two.test')
        ->assertDontSee('Acme Agency');

    $this->get(route('admin.teams', ['show' => 'personal', 'search' => 'acme']))
        ->assertSee('No personal workspaces found')
        ->assertSee('name="show" value="personal"', false);
});
