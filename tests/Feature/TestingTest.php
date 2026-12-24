<?php

use App\Http\Controllers\JourneyController;
use App\Models\Task;
use App\Services\Monitoring\Monitoring;
use App\Services\Testing\PlaywrightScript;
use App\Services\Testing\Testing;

function journeyForm(array $values = []): array
{
    return ['name' => 'Open the lot list', 'description' => 'Anyone can.', 'target' => 'saltmarsh|Staging', 'path' => '/lots', 'account' => 'none', 'changes_data' => 0,
        'steps' => [['action' => 'click', 'target' => 'Lot 2207', 'value' => ''], ['action' => 'click', 'target' => '', 'value' => '']], 'checks' => [['kind' => 'text', 'value' => 'Current bid'], ['kind' => 'text', 'value' => '']],
        'browser' => 'chromium', 'viewport' => 'phone', 'schedule' => '1d', 'on_deployment' => 1, 'on_pull_request' => 0, 'timeout' => 60, 'notify' => 'all', ...$values];
}

function demoJourney(string $key, string $person = 'chris')
{
    $user = demoUser($person);

    return app(Testing::class)->journeys($user->organisations()->where('name', 'Lifna')->first(), $user)->get($key);
}

it('writes a journey as a Playwright test that its text can\'t break out of', function () {
    $script = PlaywrightScript::for([...journeyForm(), 'name' => "It's a \"test\"\n'); process.exit(); ('", 'account' => 'customer', 'browser' => 'webkit',
        'steps' => [['action' => 'fill', 'target' => 'Name \\', 'value' => "O'Neil"], ['action' => 'click', 'target' => 'Save', 'value' => '']], 'checks' => [['kind' => 'no-text', 'value' => '`${x}`'], ['kind' => 'enabled', 'value' => 'Go']]]);

    expect($script)->toContain('test(\'It\\\'s a "test"\\n\\\'); process.exit(); (\\\'\', async')
        ->toContain("getByLabel('Name \\\\').fill('O\\'Neil')")
        ->toContain('process.env.PLAYWRIGHT_STATE_CUSTOMER')->toContain("browserName: 'webkit'")
        ->toContain("getByText('`\${x}`')).toHaveCount(0)")->toContain('toBeEnabled()');
});

describe('in a demonstration', function () {
    beforeEach(function () {
        seedDemo();
        $this->actingAs(demoUser('chris'));
    });

    it('saves a journey as a draft that can\'t run until someone approves what they read', function () {
        $this->post('/testing/journeys', journeyForm())->assertRedirect();
        $key = app(Testing::class)->journeys(demoUser('chris')->organisations()->where('name', 'Lifna')->first(), demoUser('chris'))->firstWhere('name', 'Open the lot list')->key;
        $page = '/testing/journeys/'.$key;
        expect(demoJourney($key)->steps)->toHaveCount(1)->and(demoJourney($key)->checks)->toHaveCount(1);

        $this->post($page.'/run')->assertSessionHas('error');
        $this->post($page.'/repository')->assertSessionHas('error');
        $read = JourneyController::fingerprint(demoJourney($key));
        $this->put($page, journeyForm(['path' => '/sale']));
        $this->post($page.'/approve', ['version' => $read])->assertSessionHas('error');
        $this->actingAs(demoUser('taylor'))->post($page.'/approve')->assertNotFound();
        $this->actingAs(demoUser('chris'))->post($page.'/approve', ['version' => JourneyController::fingerprint(demoJourney($key))])->assertSessionHas('status');
        $this->post($page.'/run')->assertRedirectContains('/testing/runs/run-');
        expect(demoJourney($key)->lastRun->status)->toBe('passed');

        // Any change asks for a new approval.
        $this->put($page, journeyForm());
        expect(demoJourney($key)->isApproved())->toBeFalse();
    });

    it('keeps journeys on their own site, and off Production when they sign in or change data', function (array $values, string $field) {
        $this->post('/testing/journeys', journeyForm($values))->assertSessionHasErrors($field);
    })->with([
        'another host' => [['path' => '//evil.example/x'], 'path'],
        'a full address' => [['path' => 'https://evil.example'], 'path'],
        'a backslash host' => [['path' => '/\\evil.example'], 'path'],
        'a step to another host' => [['steps' => [['action' => 'visit', 'target' => 'https://evil.example', 'value' => '']]], 'steps.0.target'],
        'signing in on Production' => [['target' => 'saltmarsh|Production', 'account' => 'customer'], 'target'],
        'changing data on Production' => [['target' => 'saltmarsh|Production', 'changes_data' => 1], 'target'],
        'another team\'s site' => [['target' => 'westbrook|Production'], 'target'],
        'nothing to check' => [['checks' => []], 'checks'],
    ]);

    it('lets a viewer read but not write, run or approve', function () {
        $this->actingAs(demoUser('jordan'))->get('/testing/journeys/checkout')->assertOk()->assertDontSee('Run now');
        $this->get('/testing/journeys/create')->assertForbidden();
        $this->post('/testing/journeys', journeyForm())->assertForbidden();
        $this->post('/testing/journeys/checkout/run')->assertForbidden();
        $this->post('/testing/journeys/checkout/approve')->assertForbidden();
        $this->put('/testing/suites/shop-phpunit', [])->assertForbidden();
    });

    it('keeps failing a journey while its regression stands, and passes once it is resolved', function () {
        $this->post('/testing/journeys/checkout/run');
        expect(demoJourney('checkout')->lastRun->status)->toBe('failed')->and(demoJourney('checkout')->lastRun->previous)->toBe('run-1042');
        $this->post('/monitoring/findings/demo-checkout-journey/dismiss');
        $this->post('/testing/journeys/checkout/run');
        expect(demoJourney('checkout')->lastRun->status)->toBe('passed');
    });

    it('puts an approved test in the repository through one ordinary task', function () {
        $this->post('/testing/journeys/pilot-help/repository')->assertRedirect();
        $task = Task::query()->latest('id')->first();
        $this->post('/testing/journeys/pilot-help/repository')->assertRedirect(route('projects.tasks.show', [$task->project_id, $task]));
        expect($task->description)->toContain("import { test, expect } from '@playwright/test';")->and(Task::query()->latest('id')->first()->id)->toBe($task->id);
        $this->get('/testing/journeys/pilot-help')->assertSee('Being added to the repository');
    });

    it('suggests a prepared journey, or says none fits', function () {
        $this->get('/testing/journeys/create?describe='.urlencode('A customer buys a mug and pays at checkout'))->assertOk()->assertSee('Pay with the test card')->assertSee('A first draft is below');
        $this->get('/testing/journeys/create?describe=xyzzy')->assertOk()->assertSee('No prepared example fits that');
    });

    it('accepts a new picture only from someone who approves plans', function () {
        $url = '/testing/regressions/demo-lot-page-visual';
        $this->get('/monitoring/findings/demo-lot-page-visual')->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('Accept the new picture');
        $this->post('/monitoring/findings/demo-lot-page-visual/accept-baseline')->assertSessionHas('status');
        $chris = demoUser('chris');
        expect(app(Monitoring::class)->find($chris->organisations()->where('name', 'Lifna')->first(), $chris, 'demo-lot-page-visual')->status->value)->toBe('resolved');
        $this->actingAs(demoUser('priya'))->get($url)->assertOk();
    });

    it('keeps testing by people apart from automated results', function () {
        $this->get('/testing')->assertOk()->assertSee('Tested by people (UAT)')->assertSee('Automated results never replace these');
        $this->get('/testing/runs')->assertOk()->assertDontSee('Tested by people');
    });

    it('saves a suite\'s settings and filters runs', function () {
        $this->put('/testing/suites/shop-phpunit', ['enabled' => 0, 'trigger' => 'nightly', 'timeout' => 90, 'required' => 0])->assertSessionHasErrors('timeout');
        $this->put('/testing/suites/shop-phpunit', ['enabled' => 0, 'trigger' => 'nightly', 'timeout' => 30, 'required' => 0])->assertSessionHas('status');
        $this->get('/testing/suites')->assertSee('data-suite="off"', false);
        $this->put('/testing/suites/nope', ['enabled' => 1])->assertNotFound();
        $this->get('/testing/runs?status=failed')->assertSee('run-1042')->assertDontSee('run-1041');
        $this->get('/testing/runs?status[]=x')->assertOk();
    });
});
