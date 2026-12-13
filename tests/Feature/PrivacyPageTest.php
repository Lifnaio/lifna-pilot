<?php

use App\Models\User;

test('the privacy page is public', function () {
    $this->get('/privacy')
        ->assertOk()
        ->assertSee('Privacy policy')
        ->assertSee('Anthropic')
        ->assertSee('Resend');
});

test('the privacy page shows the configured operator, contact and host', function () {
    config([
        'pilot.privacy.operator' => 'Acme Hosting Ltd',
        'pilot.privacy.contact' => 'privacy@acme.test',
        'pilot.privacy.hosting' => 'Example Cloud, London',
    ]);

    $this->get('/privacy')
        ->assertOk()
        ->assertSee('Acme Hosting Ltd')
        ->assertSee('mailto:privacy@acme.test', false)
        ->assertSee('Example Cloud, London');
});

test('without an operator configured the page says who is responsible generically', function () {
    config(['pilot.privacy.operator' => null, 'pilot.privacy.contact' => null]);

    $this->get('/privacy')
        ->assertOk()
        ->assertSee('the organisation that runs this Pilot installation')
        ->assertDontSee('mailto:', false);
});

test('signed-in users can open the privacy page too', function () {
    $this->actingAs(User::factory()->create())->get('/privacy')->assertOk();
});

test('the sign-in page links to the privacy page', function () {
    $this->get('/login')->assertOk()->assertSee(route('privacy'), false);
});

test('the app sidebar links to the privacy page', function () {
    $this->actingAs(User::factory()->create())
        ->get('/dashboard')
        ->assertOk()
        ->assertSee(route('privacy'), false);
});
