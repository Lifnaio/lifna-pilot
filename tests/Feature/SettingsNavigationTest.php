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

test('settings is one list, Personal then Team, in a sidebar that takes the task sidebar\'s place', function () {
    [$owner] = settingsMember(OrganisationRole::Owner);

    $page = $this->actingAs($owner)->get(route('settings.index'))->assertOk()
        ->assertSeeInOrder(['Back to tasks', 'Settings', 'Personal', 'Account', 'Sign-in and security', 'Notifications', 'Team', 'Acme', 'Your role: Owner', 'Members', 'Workflows', 'AI providers', 'Integrations', 'Usage and spend'])
        ->assertSee(route('settings.security'), false)->assertSee(route('settings.integrations'), false)
        // From lg up the same address is Account, chosen in the sidebar; phones get the plain index.
        ->assertSee('data-settings-index', false)
        ->assertSee('data-settings-page="account"', false)
        ->assertSee('Profile');
    $html = $page->getContent();
    // One navigation at a time: no task list, and no second settings list inside the page.
    expect($html)->toContain('data-settings-sidebar')->not->toContain('data-sidebar-tasks')
        ->and(substr_count($html, 'data-settings-link="account"'))->toBe(2) // the sidebar, and the phone index
        ->and($html)->toMatch('/href="[^"]*settings\/account" data-nav-item\s+aria-current="page"/');

    // Each page marks where it is and offers a way back to the index on small screens.
    $this->get(route('settings.notifications'))->assertOk()
        ->assertSee('data-settings-back', false)
        ->assertSee('data-settings-sidebar', false)
        ->assertSee('Push notifications')->assertSee('Failures on my tasks');
    expect($this->get(route('settings.notifications'))->getContent())->toMatch('/settings\/notifications" data-nav-item\s+aria-current="page"/');
    $this->get(route('settings.security'))->assertOk()->assertSee('Password')->assertSee('Two-factor authentication');
    expect($this->get(route('members.index'))->assertOk()->getContent())->toMatch('/settings\/members" data-nav-item\s+aria-current="page"/');
    expect($this->get(route('reports.spend'))->assertOk()->getContent())->toContain('data-settings-sidebar')->not->toContain('data-sidebar-tasks');

    // Every other page keeps the main sidebar.
    expect($this->get(route('repositories.index'))->getContent())->toContain('data-sidebar-pages')->not->toContain('data-settings-sidebar');
});

test('Back to tasks returns to the task page, list and filters someone had open', function () {
    [$owner] = settingsMember(OrganisationRole::Owner);

    $this->actingAs($owner)->get(route('settings.account'))->assertOk()
        ->assertSee('href="'.route('dashboard').'" data-nav-item', false);

    $this->get(route('tasks.index', ['scope' => 'all', 'q' => 'vat']))->assertOk();
    $this->get(route('settings.account'))->assertOk()
        ->assertSee('href="'.e(url('/tasks?q=vat&scope=all')).'" data-nav-item', false);

    // Settings pages, a prefetch and an error page never become the place to go back to.
    $this->get(route('reports.spend'));
    $this->get(route('repositories.index'), ['Sec-Purpose' => 'prefetch']);
    $this->get('/tasks/does-not-exist');
    $this->get(route('settings.notifications'))
        ->assertSee('href="'.e(url('/tasks?q=vat&scope=all')).'" data-nav-item', false);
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

test('services show their official logo, and Lifna Cloud hosting its own product symbol, not generic icons', function () {
    [$owner, $team] = settingsMember(OrganisationRole::Owner);

    $integrations = $this->actingAs($owner)->get(route('settings.integrations'))->assertOk();
    $integrations->assertSee('data-brand-logo="jira"', false)->assertSee('data-brand-logo="lifna-cloud"', false)
        ->assertDontSee('lucide:server', false)->assertDontSee('lucide:ticket', false);

    $this->actingAs($owner)->get(route('settings.hosting'))->assertOk()->assertSee('data-brand-logo="lifna-cloud"', false);
    $this->actingAs($owner)->get(route('settings.ai'))->assertOk()->assertSee('data-brand-logo="claude"', false);
    $this->actingAs($owner)->get(route('settings.account'))->assertOk()->assertSee('data-brand-logo="github"', false);
});
