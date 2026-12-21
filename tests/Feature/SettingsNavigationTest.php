<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;

function settingsMember(OrganisationRole $role): array
{
    $user = User::factory()->create();
    $team = Organisation::factory()->create(['name' => 'Acme']);
    $team->members()->attach($user->id, ['role' => $role]);

    return [$user, $team];
}

test('settings is one list, You then Team, and the phone index links every page', function () {
    [$owner] = settingsMember(OrganisationRole::Owner);

    $this->actingAs($owner)->get(route('settings.index'))->assertOk()
        ->assertSeeInOrder(['You', 'Account', 'Sign-in and security', 'Notifications', 'Team · Acme', 'Members', 'Workflows', 'AI providers', 'Integrations', 'Usage and spend'])
        ->assertSee(route('settings.security'), false)->assertSee(route('settings.integrations'), false)
        // From lg up the same address is Account, chosen in the persistent list; phones get the list on its own.
        ->assertSee('data-settings-index', false)
        ->assertSee('data-settings-page="account"', false)
        ->assertSee('settings/account"  aria-current="page"', false)
        ->assertSee('Profile');

    // Each page marks where it is and offers a way back to the index on small screens.
    $this->get(route('settings.notifications'))->assertOk()
        ->assertSee('data-settings-back', false)
        ->assertSee('settings/notifications"  aria-current="page"', false)
        ->assertSee('In Pilot')->assertSee('Failures on my tasks');
    $this->get(route('settings.security'))->assertOk()->assertSee('Password')->assertSee('Two-factor authentication');
    $this->get(route('members.index'))->assertOk()->assertSee('settings/members"  aria-current="page"', false);
});

test('people only see the team pages they may use', function () {
    [$viewer] = settingsMember(OrganisationRole::Viewer);

    $this->actingAs($viewer)->get(route('settings.index'))->assertOk()
        ->assertSee('Members')->assertSee('Integrations')
        ->assertDontSee(route('settings.ai'), false);
});

test('Integrations lists what is set up, and only admins get the buttons that need them', function () {
    [$owner, $team] = settingsMember(OrganisationRole::Owner);
    $team->githubInstallations()->create(['installation_id' => 99, 'account_login' => 'acme-org', 'account_type' => 'Organization', 'connected_by' => $owner->id]);
    $developer = User::factory()->create();
    $team->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);

    $this->actingAs($owner)->get(route('settings.integrations'))->assertOk()
        ->assertSee('Jira')->assertSee('Previews and logs')
        ->assertSee(route('settings.hosting'), false)->assertSee(route('settings.jira'), false);

    $this->actingAs($developer)->get(route('settings.integrations'))->assertOk()
        ->assertSee(route('settings.jira'), false)
        ->assertDontSee(route('settings.hosting'), false);
});
