<?php

use App\Enums\OrganisationRole;
use App\Models\AuditEvent;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskHelperRun;
use App\Models\TaskMessage;
use App\Models\User;
use App\Services\Reports\BudgetGuard;
use App\Services\Reports\SpendReport;

function spendTeam(OrganisationRole $role = OrganisationRole::Owner): array
{
    $user = User::factory()->create(['name' => 'Alex']);
    $organisation = Organisation::factory()->create();
    $organisation->members()->attach($user->id, ['role' => $role]);
    $project = Project::factory()->for($organisation)->create(['name' => 'Shop']);

    return [$user, $organisation, $project];
}

function spendReply(Task $task, string $model, int $input, int $output, int $cacheRead = 0, $at = null): TaskMessage
{
    $message = $task->messages()->create([
        'role' => TaskMessage::ROLE_ASSISTANT, 'status' => TaskMessage::STATUS_COMPLETE, 'body' => 'ok', 'model' => $model,
        'input_tokens' => $input, 'output_tokens' => $output, 'cache_read_tokens' => $cacheRead, 'cache_write_tokens' => 0,
    ]);

    if ($at) {
        $message->forceFill(['created_at' => $at])->save();
    }

    return $message;
}

test('owners and admins see the dashboard, other roles cannot', function (OrganisationRole $role, int $status) {
    [$user] = spendTeam($role);

    $this->actingAs($user)->get(route('reports.spend'))->assertStatus($status);
})->with([
    'owner' => [OrganisationRole::Owner, 200],
    'admin' => [OrganisationRole::Admin, 200],
    'developer' => [OrganisationRole::Developer, 403],
    'reviewer' => [OrganisationRole::Reviewer, 403],
    'viewer' => [OrganisationRole::Viewer, 403],
]);

test('the sidebar links to the dashboard only for people who can see it', function () {
    [$owner, $organisation] = spendTeam();
    $developer = User::factory()->create();
    $organisation->members()->attach($developer->id, ['role' => OrganisationRole::Developer]);

    Task::factory()->for($organisation->projects()->first())->create(['created_by' => $owner->id]);
    $this->actingAs($owner)->get(route('dashboard'))->assertSee('Usage and spend');
    $this->actingAs($developer)->get(route('dashboard'))->assertDontSee('Usage and spend');
});

test('spend is totalled by model price and broken down by project, member, model and task', function () {
    [$user, $organisation, $project] = spendTeam();
    $shop = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/shop']);
    $blog = ProjectRepository::factory()->for($project)->create(['full_name' => 'acme/blog']);
    $starter = User::factory()->create(['name' => 'Robin']);
    $checkout = Task::factory()->for($project)->create(['title' => 'Checkout', 'created_by' => $user->id, 'project_repository_id' => $shop->id]);
    $theme = Task::factory()->for($project)->create(['title' => 'Theme', 'created_by' => $starter->id, 'project_repository_id' => $blog->id]);

    // Opus: 1M input at $4 + 100k output at $20 = $6. Sonnet: 1M input at $2 = $2. Cache reads: 1M at $0.20.
    spendReply($checkout, 'claude-opus-5-5', 1_000_000, 100_000);
    spendReply($checkout, 'claude-opus-5-5', 0, 0, 1_000_000);
    spendReply($theme, 'claude-sonnet-5-5', 1_000_000, 0);
    $checkout->messages()->create(['role' => TaskMessage::ROLE_USER, 'user_id' => $user->id, 'body' => 'not counted']);

    $report = app(SpendReport::class)->for($organisation, now()->subDays(29)->startOfDay(), now());

    expect($report['total']['cost'])->toBe(8.2)
        ->and($report['total']['replies'])->toBe(3)
        ->and($report['total']['tokens'])->toBe(3_100_000)
        ->and($report['total']['cache_rate'])->toBe(0.333)
        ->and($report['repositories']->pluck('cost', 'label')->all())->toBe(['acme/shop' => 6.2, 'acme/blog' => 2.0])
        ->and($report['members']->pluck('cost', 'label')->all())->toBe(['Alex' => 6.2, 'Robin' => 2.0])
        ->and($report['models']->pluck('cost', 'label')->all())->toBe(['claude-opus-5-5' => 6.2, 'claude-sonnet-5-5' => 2.0])
        ->and($report['tasks']->first())->toMatchArray(['label' => 'Checkout', 'extra' => $project->id, 'cost' => 6.2])
        ->and(collect($report['daily'])->last())->toBe(['date' => now()->toDateString(), 'cost' => 8.2])
        ->and($report['daily'])->toHaveCount(30);

    $this->actingAs($user)->get(route('reports.spend', ['period' => '7d']))
        ->assertOk()
        ->assertSee('$8.20')
        ->assertSee('Checkout')
        ->assertSee('Robin')
        ->assertSee('claude-sonnet-5-5')
        ->assertSee(route('projects.tasks.show', [$project, $checkout]), false);
});

test('the period filter leaves out older replies', function () {
    [$user, $organisation, $project] = spendTeam();
    $task = Task::factory()->for($project)->create(['created_by' => $user->id]);
    spendReply($task, 'claude-sonnet-5-5', 1_000_000, 0);
    spendReply($task, 'claude-sonnet-5-5', 1_000_000, 0, at: now()->subDays(10));

    $this->actingAs($user)->get(route('reports.spend', ['period' => '7d']))->assertSeeInOrder(['data-spend-stats', 'Estimated spend', '$2.00'], false);
    $this->actingAs($user)->get(route('reports.spend', ['period' => '30d']))->assertSeeInOrder(['data-spend-stats', 'Estimated spend', '$4.00'], false);
});

test('spend per day is drawn as a bar chart with the total, highest day and period', function () {
    [$user, , $project] = spendTeam();
    $task = Task::factory()->for($project)->create(['created_by' => $user->id]);
    spendReply($task, 'claude-sonnet-5-5', 1_000_000, 0);
    spendReply($task, 'claude-sonnet-5-5', 1_000_000, 0, at: now()->subDays(2));
    spendReply($task, 'claude-sonnet-5-5', 1_000_000, 0, at: now()->subDays(2));

    $this->actingAs($user)->get(route('reports.spend', ['period' => '7d']))
        ->assertOk()
        ->assertSee('data-chart="bar"', false)
        ->assertSee('data-chart-max>$4.00<', false)
        ->assertSeeInOrder(['Estimated spend per day', 'Highest day', '$4.00', 'Total', '$6.00'])
        ->assertSee(now()->subDays(6)->format(now()->subDays(6)->isSameYear(now()) ? 'j M' : 'j M Y').' to '.now()->format('j M Y'))
        ->assertSee(now()->subDays(2)->format('j M'))
        ->assertSee('Estimated cost of agent replies, in US dollars');
});

test('another team\'s usage and projects never appear', function () {
    [$user, $organisation, $project] = spendTeam();
    [, $otherOrganisation, $otherProject] = spendTeam();
    $otherProject->update(['name' => 'Secret client']);
    $secret = Task::factory()->for($otherProject)->create(['title' => 'Secret task']);
    spendReply($secret, 'claude-opus-5-5', 1_000_000, 0);

    $report = app(SpendReport::class)->for($organisation, now()->subDays(29)->startOfDay(), now(), $otherProject->id);
    expect($report['total']['replies'])->toBe(0);

    $this->actingAs($user)->get(route('reports.spend', ['project' => $otherProject->id]))
        ->assertOk()
        ->assertDontSee('Secret client')
        ->assertDontSee('Secret task')
        ->assertSee('No AI usage in this period');
});

test('an owner sets a monthly budget, and the change is audited', function () {
    [$user, $organisation] = spendTeam();

    $this->actingAs($user)->put(route('reports.spend.budget'), ['monthly_ai_budget' => '50', 'pause_at_budget' => '1'])
        ->assertRedirect()
        ->assertSessionHas('status', 'Budget saved.');

    $organisation->refresh();
    expect($organisation->monthly_ai_budget)->toBe('50.00')
        ->and($organisation->pause_at_budget)->toBeTrue()
        ->and(AuditEvent::where('action', 'organisation.ai_budget_changed')->where('organisation_id', $organisation->id)->exists())->toBeTrue();

    $this->actingAs($user)->put(route('reports.spend.budget'), ['monthly_ai_budget' => '', 'pause_at_budget' => '1'])->assertRedirect();
    expect($organisation->fresh()->monthly_ai_budget)->toBeNull()
        ->and($organisation->fresh()->pause_at_budget)->toBeFalse();

    $this->actingAs($user)->put(route('reports.spend.budget'), ['monthly_ai_budget' => '-5'])->assertSessionHasErrors('monthly_ai_budget');
});

test('developers cannot change the budget', function () {
    [$user, $organisation] = spendTeam(OrganisationRole::Developer);

    $this->actingAs($user)->put(route('reports.spend.budget'), ['monthly_ai_budget' => '5'])->assertForbidden();
    expect($organisation->fresh()->monthly_ai_budget)->toBeNull();
});

test('the budget guard blocks only when pausing is on and this month is over budget', function () {
    [$user, $organisation, $project] = spendTeam();
    $task = Task::factory()->for($project)->create();
    spendReply($task, 'claude-sonnet-5-5', 4_000_000, 0);
    spendReply($task, 'claude-sonnet-5-5', 50_000_000, 0, at: now()->subMonthNoOverflow()->startOfMonth()->addDay());
    $guard = app(BudgetGuard::class);

    $organisation->update(['monthly_ai_budget' => 10, 'pause_at_budget' => false]);
    expect($guard->blockReason($organisation))->toBeNull();

    $organisation->update(['pause_at_budget' => true]);
    expect($guard->blockReason($organisation))->toBeNull();

    spendReply($task, 'claude-sonnet-5-5', 1_000_000, 0);
    expect($guard->blockReason($organisation))->toContain('monthly AI budget of $10.00');

    $this->actingAs($user)->get(route('reports.spend'))->assertSee('the agent is paused');
});

test('AI costs and budgets are shown in the operator\'s currency, converted at their rate', function () {
    config(['pilot.ai.currency' => 'gbp', 'pilot.ai.usd_rate' => 0.8]);
    [$user, $organisation, $project] = spendTeam();
    $organisation->update(['monthly_ai_budget' => 2, 'pause_at_budget' => true]);
    $task = Task::factory()->for($project)->create();
    // Sonnet: $2 a million in and $10 a million out, so $3.00 before conversion.
    spendReply($task, 'claude-sonnet-5-5', 1_000_000, 100_000);

    expect(app(SpendReport::class)->monthToDate($organisation))->toBe(2.4)
        ->and(app(BudgetGuard::class)->blockReason($organisation))->toContain('monthly AI budget of £2.00');

    $this->actingAs($user)->get(route('reports.spend'))
        ->assertOk()
        ->assertSee('£2.40')
        ->assertSee('in pounds sterling')
        ->assertSee('Budget per month (GBP)')
        ->assertDontSee('$3.00');

    $this->actingAs($user)->get(route('projects.tasks.show', [$project, $task]))->assertOk()->assertSee('~£2.40');
});

test('AI costs stay in US dollars unless the operator picks another currency', function () {
    [$user, $organisation, $project] = spendTeam();
    spendReply(Task::factory()->for($project)->create(), 'claude-sonnet-5-5', 1_000_000, 100_000);

    expect(app(SpendReport::class)->monthToDate($organisation))->toBe(3.0);

    $this->actingAs($user)->get(route('reports.spend'))->assertOk()->assertSee('$3.00')->assertSee('in US dollars');
});

test('helpers the agent sent are priced as their own model, without counting as replies, and stay in their team', function () {
    [, $organisation, $project] = spendTeam();
    $task = Task::factory()->for($project)->create();
    $reply = spendReply($task, 'claude-opus-5-5', 1_000_000, 0);
    $task->helperRuns()->create(['task_message_id' => $reply->id, 'stage' => TaskHelperRun::STAGE_EXPLORE, 'question' => 'Where is stock synced?', 'model' => 'claude-haiku-5-5', 'input_tokens' => 1_000_000, 'output_tokens' => 1_000_000]);

    [, $otherTeam, $otherProject] = spendTeam();
    Task::factory()->for($otherProject)->create()->helperRuns()->create(['stage' => TaskHelperRun::STAGE_EXPLORE, 'question' => 'x', 'model' => 'claude-opus-5-5', 'input_tokens' => 5_000_000]);

    $report = app(SpendReport::class)->for($organisation, now()->subDay(), now()->addDay());

    // $4 for the Opus reply, plus $0.10 + $0.50 for the Haiku helper.
    expect($report['total']['cost'])->toBe(4.6)
        ->and($report['total']['replies'])->toBe(1)
        ->and($report['models']->pluck('cost', 'label')->all())->toBe(['claude-opus-5-5' => 4.0, 'claude-haiku-5-5' => 0.6])
        ->and(app(SpendReport::class)->monthToDate($otherTeam))->toBe(20.0)
        ->and($task->tokensUsed())->toBe(3_000_000)
        ->and(round($task->estimatedCost(), 2))->toBe(4.6);
});

test('replies with no recorded cost get an explanation instead of an empty chart, and every figure is to the cent', function () {
    [$user, , $project] = spendTeam();
    $task = Task::factory()->for($project)->create(['created_by' => $user->id, 'title' => 'A task with a very long title that used to be cut short in the table']);
    spendReply($task, 'claude-sonnet-5-5', 0, 0);

    $html = $this->actingAs($user)->get(route('reports.spend'))->assertOk()
        ->assertSee('data-spend-empty', false)
        ->assertSee('No spend recorded in this period')
        ->assertDontSee('data-chart="bar"', false)
        ->assertDontSee('Highest day')
        ->assertSee('A task with a very long title that used to be cut short in the table')
        ->getContent();
    expect($html)->not->toContain('max-w-0 truncate');

    // A tiny cost reads "< $0.01", never four decimals beside two-decimal totals.
    spendReply($task, 'claude-sonnet-5-5', 100, 0);
    $this->get(route('reports.spend'))->assertSee('&lt; $0.01', false)->assertDontSee('$0.0003');
});

test('with no replies at all the chart says there was no usage', function () {
    [$user] = spendTeam();

    $this->actingAs($user)->get(route('reports.spend'))->assertOk()
        ->assertSee('No AI usage in this period')->assertDontSee('Highest day');
});

test('days without data are kept apart from days without spend', function () {
    [$user, $organisation, $project] = spendTeam();
    $organisation->forceFill(['created_at' => now()->subDays(4)])->save();
    $task = Task::factory()->for($project)->create(['created_by' => $user->id]);
    spendReply($task, 'claude-sonnet-5-5', 1_000_000, 0);
    // Answered, but the provider sent no token counts back.
    spendReply($task, 'claude-sonnet-5-5', 0, 0, at: now()->subDays(2));

    $report = app(SpendReport::class)->for($organisation, now()->subDays(6)->startOfDay(), now());

    expect(array_column($report['daily'], 'cost'))->toBe([null, null, 0.0, 0.0, null, 0.0, 2.0])
        ->and($report['unreported'])->toBe(1);

    $this->actingAs($user)->get(route('reports.spend', ['period' => '7d']))
        ->assertSee('data-chart-gap', false)
        ->assertSee('No data for 3 days')
        ->assertSee('1 without token counts');
});
