<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\Carbon;

function lastSeenUser(): User
{
    $user = User::factory()->create(['name' => 'Sam Patel']);
    Organisation::factory()->create()->members()->attach($user->id, ['role' => OrganisationRole::Owner]);

    return $user;
}

test('a signed-in request records when the person was last seen, without touching updated_at', function () {
    $user = lastSeenUser();
    $updatedAt = $user->updated_at;
    $this->travel(1)->hour();

    $this->actingAs($user)->get(route('dashboard'))->assertOk();

    $user->refresh();
    expect($user->last_seen_at->equalTo(now()->startOfSecond()))->toBeTrue()
        ->and($user->updated_at->equalTo($updatedAt))->toBeTrue();
});

test('last seen is written at most every five minutes', function () {
    $user = lastSeenUser();
    $first = Carbon::parse('2026-12-15 10:00:00');
    $this->travelTo($first);
    $this->actingAs($user)->get(route('dashboard'));

    $this->travelTo($first->copy()->addMinutes(4));
    $this->actingAs($user->fresh())->get(route('dashboard'));
    expect($user->fresh()->last_seen_at->equalTo($first))->toBeTrue();

    $this->travelTo($first->copy()->addMinutes(6));
    $this->actingAs($user->fresh())->get(route('dashboard'));
    expect($user->fresh()->last_seen_at->equalTo($first->copy()->addMinutes(6)))->toBeTrue();
});

test('guests record nothing', function () {
    $user = lastSeenUser();

    $this->get(route('login'))->assertOk();

    expect($user->fresh()->last_seen_at)->toBeNull();
});

test('the super admin People list shows last seen from the user row, not sessions', function () {
    $admin = User::factory()->create();
    $admin->forceFill(['super_admin_at' => now(), 'two_factor_secret' => 'set', 'two_factor_confirmed_at' => now()])->save();
    $seen = lastSeenUser();
    $seen->forceFill(['last_seen_at' => now()->subHours(3)])->save();
    $never = User::factory()->create(['name' => 'Nina New']);

    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('admin.users'))
        ->assertOk()
        ->assertSee('3 hours ago')
        ->assertSee('Not yet recorded')
        ->assertDontSee('Unknown');
});
