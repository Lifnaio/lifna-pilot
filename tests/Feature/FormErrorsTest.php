<?php

use App\Enums\OrganisationRole;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;

function formErrorsAdmin(): User
{
    $user = User::factory()->create(['password' => 'password']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => OrganisationRole::Admin]);

    return $user;
}

test('a page shown after a failed save lists its errors for the browser to scroll to', function () {
    $user = formErrorsAdmin();

    $this->actingAs($user)->from(route('projects.create'))
        ->followingRedirects()
        ->post(route('projects.store'), ['name' => ''])
        ->assertOk()
        ->assertSee('<script type="application/json" id="form-errors">', false)
        ->assertSee('"fields":["name"]', false)
        ->assertSee('The name field is required.');
});

test('errors in a named error bag are listed too', function () {
    $user = formErrorsAdmin();

    $this->actingAs($user)->from(route('settings.account'))
        ->followingRedirects()
        ->put(route('user-password.update'), ['current_password' => 'wrong', 'password' => 'a-new-long-password', 'password_confirmation' => 'a-new-long-password'])
        ->assertOk()
        ->assertSee('id="form-errors"', false)
        ->assertSee('"current_password"', false);
});

test('pages without errors carry no error list', function () {
    $user = formErrorsAdmin();

    $this->actingAs($user)->get(route('projects.create'))
        ->assertOk()
        ->assertDontSee('id="form-errors"', false);
});

test('guest pages list errors after a failed sign in', function () {
    User::factory()->create(['email' => 'sam@example.com']);

    $this->from(route('login'))
        ->followingRedirects()
        ->post(route('login'), ['email' => 'sam@example.com', 'password' => 'wrong'])
        ->assertOk()
        ->assertSee('id="form-errors"', false)
        ->assertSee('"fields":["email"]', false);
});

test('error messages are escaped inside the error list', function () {
    $errors = (new ViewErrorBag)->put('default', new MessageBag(['name' => ['</script><script>alert(1)</script>']]));

    $html = view('components.form-errors', ['errors' => $errors])->render();

    expect($html)->not->toContain('</script><script>')
        ->and($html)->toContain('<\/script>');
});
