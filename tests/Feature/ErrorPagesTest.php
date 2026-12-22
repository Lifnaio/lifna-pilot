<?php

use App\Models\User;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    config(['app.debug' => false]);
    // Stand-in routes that fail the way real ones do; each message is something a page must never repeat.
    Route::middleware('web')->group(function () {
        Route::get('/_errors/403', fn () => abort(403, 'Repository Lifnaio/secret-thing'));
        Route::get('/_errors/404', fn () => abort(404, 'Task 42 on Lifnaio/secret-thing'));
        Route::get('/_errors/419', fn () => abort(419));
        Route::get('/_errors/429', fn () => abort(429, 'Slow down', ['Retry-After' => 120]));
        Route::get('/_errors/500', fn () => throw new RuntimeException('SQLSTATE password=hunter2'));
        Route::get('/_errors/503', fn () => abort(503));
    });
});

test('a page that does not exist gets the branded page, not the framework one', function () {
    $this->get('/no-such-page')->assertNotFound()
        ->assertSee('data-error-page="404"', false)->assertSee("We can't find that page")->assertSee('Lifna Pilot, home');
});

test('signed in, a missing or forbidden page keeps the app around it and says nothing about what is behind it', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/_errors/404')->assertNotFound()
        ->assertSee('data-error-page="404"', false)->assertSee('Go to the overview')->assertSee('id="sidebar"', false)
        ->assertDontSee('secret-thing');

    $this->actingAs($user)->get('/_errors/403')->assertForbidden()
        ->assertSee("You don't have access to this")->assertSee('id="sidebar"', false)->assertDontSee('secret-thing');
});

test('signed out, a forbidden page is standalone', function () {
    $this->get('/_errors/403')->assertForbidden()->assertSee('data-error-page="403"', false)->assertDontSee('id="sidebar"', false)->assertDontSee('secret-thing');
});

test('expired forms, rate limits, server errors and maintenance each explain what to do', function () {
    $this->get('/_errors/419')->assertStatus(419)->assertSee('This page expired')->assertSee('Sign in');
    $this->get('/_errors/429')->assertStatus(429)->assertSee('Too many attempts')->assertSee('Wait about 2 minutes');
    $this->get('/_errors/500')->assertStatus(500)->assertSee('Something went wrong on our side')->assertDontSee('hunter2')->assertDontSee('SQLSTATE');
    $this->get('/_errors/503')->assertStatus(503)->assertSee('Pilot is being updated');
});

test('a server error page stays standalone even for someone signed in, so it never depends on the database', function () {
    $this->actingAs(User::factory()->create())->get('/_errors/500')->assertStatus(500)->assertDontSee('id="sidebar"', false);
});

test('the sign-ups closed page tells invited people and demo visitors what to do', function () {
    $this->view('auth.registration-closed')->assertSee('Sign-ups are closed')->assertSee('Ask an owner or admin of your team to invite you');

    config(['pilot.demo.enabled' => true]);
    $this->view('auth.registration-closed')->assertSee('This demonstration uses test accounts only')->assertDontSee('Ask an owner or admin');
});

test('a refusal without a page of its own still looks like Pilot, not a bare status code', function (int $status) {
    config(['app.debug' => false]);
    Route::get('/_errors/other', fn () => abort($status, 'secret-thing'));

    $this->get('/_errors/other')->assertStatus($status)->assertSee('data-error-page', false)
        ->assertSee('That can&#039;t be done right now', false)->assertDontSee('secret-thing');
})->with([405, 409, 422]);
