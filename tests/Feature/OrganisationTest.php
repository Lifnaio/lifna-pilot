<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\OrganisationService;

test('creating an organisation makes the creator its owner and audits it', function () {
    $user = User::factory()->create();

    $organisation = app(OrganisationService::class)->create($user, 'Acme Agency');

    expect($organisation->slug)->toBe('acme-agency')
        ->and($organisation->roleOf($user))->toBe(OrganisationRole::Owner);

    $event = AuditEvent::sole();
    expect($event->action)->toBe('organisation.created')
        ->and($event->actor_id)->toBe($user->id)
        ->and($event->organisation_id)->toBe($organisation->id);
});

test('organisation slugs stay unique, including against deleted organisations', function () {
    $service = app(OrganisationService::class);
    $user = User::factory()->create();

    $first = $service->create($user, 'Acme');
    $first->delete();
    $second = $service->create($user, 'Acme');

    expect($second->slug)->toBe('acme-2');
});

test('personal organisations cannot gain other members', function () {
    $service = app(OrganisationService::class);
    $owner = User::factory()->create();
    $personal = $service->create($owner, 'Me', personal: true);

    $service->addMember($personal, $owner, User::factory()->create(), OrganisationRole::Developer);
})->throws(InvalidArgumentException::class, 'Personal organisations');

test('adding a member records their role', function () {
    $service = app(OrganisationService::class);
    $owner = User::factory()->create();
    $dev = User::factory()->create();
    $organisation = $service->create($owner, 'Acme');

    $service->addMember($organisation, $owner, $dev, OrganisationRole::Developer);

    expect($organisation->roleOf($dev))->toBe(OrganisationRole::Developer)
        ->and($organisation->auditEvents()->where('action', 'member.added')->value('metadata'))->toBe(['role' => 'developer']);
});

test('the last owner cannot be demoted', function () {
    $service = app(OrganisationService::class);
    $owner = User::factory()->create();
    $organisation = $service->create($owner, 'Acme');

    $service->changeRole($organisation, $owner, $owner, OrganisationRole::Admin);
})->throws(InvalidArgumentException::class, 'at least one owner');

test('the last owner cannot be removed', function () {
    $service = app(OrganisationService::class);
    $owner = User::factory()->create();
    $organisation = $service->create($owner, 'Acme');

    $service->removeMember($organisation, $owner, $owner);
})->throws(InvalidArgumentException::class, 'at least one owner');

test('an owner can step down once another owner exists', function () {
    $service = app(OrganisationService::class);
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $organisation = $service->create($owner, 'Acme');
    $service->addMember($organisation, $owner, $other, OrganisationRole::Owner);

    $service->changeRole($organisation, $owner, $owner, OrganisationRole::Developer);

    expect($organisation->roleOf($owner))->toBe(OrganisationRole::Developer);
});
