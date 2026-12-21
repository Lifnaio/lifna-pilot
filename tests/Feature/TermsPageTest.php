<?php

test('the terms page names the operator and its registered company details', function () {
    config(['pilot.privacy' => [
        'operator' => 'Lifna',
        'legal_name' => 'Example Software Ltd',
        'company_number' => '01234567',
        'registered_office' => '1 High Street, London',
        'terms_email' => 'legal@example.test',
        'governing_law' => 'England and Wales',
    ]]);

    $this->get('/terms')
        ->assertOk()
        ->assertSee('Terms of service')
        ->assertSee('Example Software Ltd, a company registered under number 01234567, with its registered office at 1 High Street, London')
        ->assertSee('mailto:legal@example.test', false)
        ->assertSee('governed by the law of England and Wales');
});

test('a self-hosted install without billing or company details gets terms with no plans or payments', function () {
    config(['pilot.billing.enabled' => false, 'pilot.privacy' => []]);

    $this->get('/terms')
        ->assertOk()
        ->assertSee('the organisation that runs this Pilot installation')
        ->assertSee('the country where the operator of this installation is established')
        ->assertDontSee('Plans and payment')
        ->assertDontSee('£');
});

test('with billing on, the terms state the plan prices from the billing config', function () {
    config(['pilot.billing.enabled' => true, 'pilot.billing.seat_price' => ['monthly' => 15, 'yearly' => 12]]);

    $this->get('/terms')
        ->assertOk()
        ->assertSee('Plans and payment')
        ->assertSee('£15 a seat a month, or £12 a seat a month paid yearly')
        ->assertSee('Cancelling')
        ->assertSee(route('pricing'), false);
});

test('the marketing footer shows the registered company details only when they are set', function () {
    config(['pilot.privacy.legal_name' => 'Example Software Ltd', 'pilot.privacy.company_number' => '01234567', 'pilot.privacy.registered_office' => '1 High Street, London']);

    $this->get('/')->assertOk()
        ->assertSee('Example Software Ltd · Company number 01234567 · Registered office: 1 High Street, London')
        ->assertSee('href="'.route('terms').'"', false);

    config(['pilot.privacy.legal_name' => null]);

    $this->get('/')->assertOk()->assertDontSee('Company number');
});

test('the sign-in pages link to the terms and the privacy policy', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('href="'.route('terms').'"', false)
        ->assertSee('href="'.route('privacy').'"', false);
});
