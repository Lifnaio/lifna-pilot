<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Services\InvitationService;
use App\Services\OrganisationService;
use Illuminate\Support\Facades\Notification;

function teamWith(OrganisationRole ...$roles): array
{
    $organisation = Organisation::factory()->create();
    $users = array_map(function (OrganisationRole $role) use ($organisation) {
        $user = User::factory()->create();
        $organisation->members()->attach($user->id, ['role' => $role]);

        return $user;
    }, $roles);

    return [$organisation, ...$users];
}

test('anyone signed in can create a team, becomes its owner and is switched into it', function () {
    $user = User::factory()->create();
    app(OrganisationService::class)->create($user, 'Me', personal: true);

    $this->actingAs($user)->get('/teams/create')->assertOk()->assertSee('Team name');

    $this->post('/teams', ['name' => '  Acme Agency '])
        ->assertRedirect(route('members.index'));

    $team = Organisation::where('name', 'Acme Agency')->sole();
    expect($team->personal)->toBeFalse()
        ->and($team->roleOf($user))->toBe(OrganisationRole::Owner)
        ->and(AuditEvent::where('organisation_id', $team->id)->where('action', 'organisation.created')->exists())->toBeTrue();

    $this->get('/settings/members')->assertOk()->assertSee('Acme Agency');
});

test('a team needs a name', function () {
    $this->actingAs(User::factory()->create())
        ->post('/teams', ['name' => ''])
        ->assertSessionHasErrors('name');

    expect(Organisation::count())->toBe(0);
});

test('the sidebar offers a new team and the members page', function () {
    [, $viewer] = teamWith(OrganisationRole::Viewer);

    $this->actingAs($viewer)->get('/dashboard')
        ->assertSee(route('teams.create'))
        ->assertSee(route('settings.index'));
});

test('every member can see the member list, but only managers get controls', function () {
    [$team, $owner, $viewer] = teamWith(OrganisationRole::Owner, OrganisationRole::Viewer);

    $this->actingAs($viewer)->get('/settings/members')
        ->assertOk()
        ->assertSee($owner->email)
        ->assertDontSee(route('members.update', $owner));

    $this->actingAs($owner)->get('/settings/members')
        ->assertOk()
        ->assertSee(route('members.update', $viewer));
});

test('the members page never lists people from another team', function () {
    [, $owner] = teamWith(OrganisationRole::Owner);
    [, $stranger] = teamWith(OrganisationRole::Owner);

    $this->actingAs($owner)->get('/settings/members')->assertDontSee($stranger->email);
});

test('an admin can change a developer\'s role and it is audited', function () {
    [$team, $admin, $dev] = teamWith(OrganisationRole::Admin, OrganisationRole::Developer);

    $this->actingAs($admin)->patch(route('members.update', $dev), ['role' => 'reviewer'])
        ->assertRedirect()
        ->assertSessionHas('status');

    expect($team->roleOf($dev))->toBe(OrganisationRole::Reviewer)
        ->and($team->auditEvents()->where('action', 'member.role_changed')->value('metadata'))
        ->toEqualCanonicalizing(['from' => 'developer', 'to' => 'reviewer']);
});

test('an admin cannot promote anyone to owner or touch an owner', function () {
    [$team, $owner, $admin, $dev] = teamWith(OrganisationRole::Owner, OrganisationRole::Admin, OrganisationRole::Developer);

    $this->actingAs($admin)->patch(route('members.update', $dev), ['role' => 'owner'])->assertForbidden();
    $this->actingAs($admin)->patch(route('members.update', $owner), ['role' => 'viewer'])->assertForbidden();
    $this->actingAs($admin)->delete(route('members.destroy', $owner))->assertForbidden();

    expect($team->roleOf($dev))->toBe(OrganisationRole::Developer)
        ->and($team->roleOf($owner))->toBe(OrganisationRole::Owner);
});

test('an owner can make another owner', function () {
    [$team, $owner, $admin] = teamWith(OrganisationRole::Owner, OrganisationRole::Admin);

    $this->actingAs($owner)->patch(route('members.update', $admin), ['role' => 'owner'])->assertRedirect();

    expect($team->roleOf($admin))->toBe(OrganisationRole::Owner);
});

test('developers, reviewers and viewers cannot change roles or remove people', function (OrganisationRole $role) {
    [$team, $actor, $other] = teamWith($role, OrganisationRole::Viewer);

    $this->actingAs($actor)->patch(route('members.update', $other), ['role' => 'admin'])->assertForbidden();
    $this->actingAs($actor)->delete(route('members.destroy', $other))->assertForbidden();

    expect($team->roleOf($other))->toBe(OrganisationRole::Viewer);
})->with([OrganisationRole::Developer, OrganisationRole::Reviewer, OrganisationRole::Viewer]);

test('an unknown role is rejected', function () {
    [, $owner, $dev] = teamWith(OrganisationRole::Owner, OrganisationRole::Developer);

    $this->actingAs($owner)->patch(route('members.update', $dev), ['role' => 'superuser'])
        ->assertSessionHasErrors('role');
});

test('the last owner cannot be demoted from the members page', function () {
    [$team, $owner] = teamWith(OrganisationRole::Owner);

    $this->actingAs($owner)->patch(route('members.update', $owner), ['role' => 'admin'])
        ->assertSessionHas('error');

    expect($team->roleOf($owner))->toBe(OrganisationRole::Owner);
});

test('a manager can remove a member, who then loses access', function () {
    [$team, $admin, $dev] = teamWith(OrganisationRole::Admin, OrganisationRole::Developer);

    $this->actingAs($admin)->delete(route('members.destroy', $dev))->assertRedirect()->assertSessionHas('status');

    expect($team->roleOf($dev))->toBeNull()
        ->and($team->auditEvents()->where('action', 'member.removed')->exists())->toBeTrue();

    $this->actingAs($dev)->get('/settings/members')->assertNotFound();
});

test('any member can leave a team', function () {
    [$team, $owner, $viewer] = teamWith(OrganisationRole::Owner, OrganisationRole::Viewer);

    $this->actingAs($viewer)->delete(route('members.destroy', $viewer))
        ->assertRedirect(route('dashboard'));

    expect($team->roleOf($viewer))->toBeNull();
});

test('the last owner cannot leave', function () {
    [$team, $owner, $dev] = teamWith(OrganisationRole::Owner, OrganisationRole::Developer);

    $this->actingAs($owner)->delete(route('members.destroy', $owner))
        ->assertSessionHas('error', 'You are the last owner. Make someone else an owner before you leave.');

    expect($team->roleOf($owner))->toBe(OrganisationRole::Owner);
});

test('members of another team cannot be changed or removed', function () {
    [, $owner] = teamWith(OrganisationRole::Owner);
    [$otherTeam, $stranger] = teamWith(OrganisationRole::Developer);

    $this->actingAs($owner)->patch(route('members.update', $stranger), ['role' => 'viewer'])->assertNotFound();
    $this->actingAs($owner)->delete(route('members.destroy', $stranger))->assertNotFound();

    expect($otherTeam->roleOf($stranger))->toBe(OrganisationRole::Developer);
});

test('a personal workspace explains it is just you and offers a team', function () {
    $user = User::factory()->create();
    app(OrganisationService::class)->create($user, 'Me', personal: true);

    $this->actingAs($user)->get('/settings/members')
        ->assertOk()
        ->assertSee('This is your personal workspace')
        ->assertDontSee('Leave team');
});

test('with another owner, an owner can step down, leave, or be removed by the other owner', function () {
    [$team, $first, $second] = teamWith(OrganisationRole::Owner, OrganisationRole::Owner);

    $this->actingAs($first)->get('/settings/members')
        ->assertSee('id="role-'.$first->id.'"', false)
        ->assertSee('Change your own role?')
        ->assertSee('Leave this team? You will lose access');

    $this->actingAs($first)->patch(route('members.update', $first), ['role' => 'admin'])->assertSessionHas('status');
    expect($team->roleOf($first))->toBe(OrganisationRole::Admin);

    $team->members()->updateExistingPivot($first->id, ['role' => OrganisationRole::Owner]);
    $this->actingAs($second)->delete(route('members.destroy', $first))->assertSessionHas('status');
    expect($team->roleOf($first))->toBeNull()
        ->and($team->roleOf($second))->toBe(OrganisationRole::Owner);
});

test('the last owner sees why they cannot step down, with no controls on their own row', function () {
    [, $owner] = teamWith(OrganisationRole::Owner, OrganisationRole::Developer);

    $this->actingAs($owner)->get('/settings/members')
        ->assertDontSee('id="role-'.$owner->id.'"', false)
        ->assertSee('Make someone else an owner before you step down.');
});

test('an empty personal workspace is hidden once you are in a team, and you land in the team', function () {
    [$team, $member] = teamWith(OrganisationRole::Developer);
    $team->update(['name' => 'Vintage Saga']);
    app(OrganisationService::class)->create($member, 'Sam Personal', personal: true);

    $this->actingAs($member)->get('/dashboard')
        ->assertOk()
        ->assertSee('Vintage Saga')
        ->assertDontSee('Sam Personal')
        ->assertSee('New team');
});

test('a personal workspace with projects stays in the switcher and is still where you land', function () {
    [$team, $member] = teamWith(OrganisationRole::Developer);
    $team->update(['name' => 'Vintage Saga']);
    $personal = app(OrganisationService::class)->create($member, 'Sam Personal', personal: true);
    Project::factory()->for($personal)->create(['name' => 'Side project']);

    $this->actingAs($member)->get('/dashboard')
        ->assertOk()
        ->assertSee('Sam Personal')
        ->assertSee('Vintage Saga')
        // The setup list is the owner's, so it shows only in the personal workspace: a developer in the team never gets it.
        ->assertSee('Finish setting up Pilot');
});

test('without a personal workspace, a team the person is in comes first', function () {
    [$team, $member] = teamWith(OrganisationRole::Developer);
    $team->update(['name' => 'Vintage Saga']);

    $this->actingAs($member)->get('/dashboard')->assertOk()->assertSee('Vintage Saga');
});

test('someone who is in no team is offered a new team instead of an empty dashboard', function () {
    [$team, $owner, $member] = teamWith(OrganisationRole::Owner, OrganisationRole::Developer);

    $this->actingAs($member)->delete(route('members.destroy', $member))->assertRedirect(route('dashboard'));

    $this->get('/dashboard')
        ->assertOk()
        ->assertSee("You're not in a team")
        ->assertSee(route('teams.create'));
});

test('an expired invitation stays on the members page, marked, and can be sent again', function () {
    Notification::fake();
    [$team, $admin] = teamWith(OrganisationRole::Admin);
    $invitation = app(InvitationService::class)->invite($team, $admin, 'late@example.com', OrganisationRole::Developer);
    $invitation->update(['expires_at' => now()->subDay()]);

    $this->actingAs($admin)->get(route('members.index'))->assertOk()->assertSee('late@example.com')->assertSee('Expired');
    $this->post(route('member-invitations.resend', $invitation))->assertSessionHas('status');
    $this->get(route('members.index'))->assertDontSee('Expired');

    expect($invitation->fresh()->expires_at->isFuture())->toBeTrue();
});

test('settings list only the pages a person can open', function (OrganisationRole $role) {
    [$team, $member] = teamWith($role);
    Project::factory()->for($team)->create();

    preg_match_all('/href="([^"#]*\/settings\/[^"#]*)"/', $this->actingAs($member)->get(route('settings.account'))->assertOk()->getContent(), $links);
    foreach (array_unique($links[1]) as $url) {
        expect($this->get($url)->getStatusCode())->toBeLessThan(400, $url);
    }
})->with(OrganisationRole::cases());
