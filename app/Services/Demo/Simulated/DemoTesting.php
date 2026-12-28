<?php

namespace App\Services\Demo\Simulated;

use App\Models\Organisation;
use App\Models\Task;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Demo\DemoStore;
use App\Services\Demo\DemoTestingWorld;
use App\Services\Monitoring\MonitoredSite;
use App\Services\Monitoring\Monitoring;
use App\Services\Tasks\TaskService;
use App\Services\Testing\Journey;
use App\Services\Testing\PlaywrightScript;
use App\Services\Testing\Testing;
use App\Services\Testing\TestRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Testing in a demonstration environment. "Running" a journey writes a made-up result: no browser opens and no page is
 * requested. What people change is kept in the demo store for their team.
 */
class DemoTesting extends Testing
{
    private const KEEP_RUNS = 50;

    public function __construct(
        Monitoring $monitoring,
        private readonly DemoStore $store,
        private readonly TaskService $tasks,
        private readonly AuditLogger $audit,
    ) {
        parent::__construct($monitoring);
    }

    public function available(): bool
    {
        return true;
    }

    public function suites(Organisation $organisation, User $user): array
    {
        $repositories = $this->monitoring->repositories($organisation)->toBase()->keyBy('full_name');
        $saved = $this->store->get($this->key($organisation, 'suites'), []);
        $runs = $this->runs($organisation, $user);

        return collect(DemoTestingWorld::suites())->filter(fn (array $suite) => $repositories->has($suite['repository']))
            ->map(function (array $suite, string $key) use ($repositories, $saved, $runs) {
                $suite = [...['enabled' => true, 'state' => 'ready'], ...$suite, ...($saved[$key] ?? [])];

                return [...$suite, 'key' => $key, 'repository' => $repositories[$suite['repository']], 'state' => $suite['enabled'] ? $suite['state'] : 'off', 'run' => $runs->get($suite['run'] ?? '')];
            })->values()->all();
    }

    public function saveSuite(Organisation $organisation, User $user, string $key, array $values): void
    {
        $this->store->update($this->key($organisation, 'suites'), fn (array $saved) => [...$saved, $key => $values]);
        $this->audit->record($organisation, $user, 'testing.suite_updated', null, ['suite' => $key, 'settings' => $values, 'simulated' => true]);
    }

    public function journeys(Organisation $organisation, User $user): Collection
    {
        $sites = $this->monitoring->sites($organisation, $user);
        $runs = $this->runs($organisation, $user)->whereNotNull('journey')->groupBy('journey');

        return collect([...DemoTestingWorld::journeys(), ...$this->store->get($this->key($organisation, 'journeys'), [])])
            ->filter(fn (array $journey) => $sites->has($journey['site']))
            ->map(fn (array $journey, string $key) => $this->journey($key, $journey, $sites[$journey['site']], $runs->get($key, collect())));
    }

    public function runs(Organisation $organisation, User $user): Collection
    {
        $repositories = $this->monitoring->repositories($organisation)->toBase()->keyBy('full_name');
        $sites = $this->monitoring->sites($organisation, $user);
        $made = $this->store->get($this->key($organisation, 'runs'), []);

        return collect([...DemoTestingWorld::runs(), ...$made])
            // A run of a site built from several repositories is as private as the site.
            ->filter(fn (array $run) => $repositories->has($run['repository']) && (! isset($run['site']) || $sites->has($run['site'])))
            ->map(fn (array $run, string $key) => new TestRun(
                key: $key, name: $run['name'], suite: $run['suite'], repository: $repositories[$run['repository']], site: isset($run['site']) ? $sites[$run['site']]->name : null, environment: $run['environment'] ?? null,
                status: $run['status'], startedAt: isset($run['started']) ? CarbonImmutable::parse($run['started']) : CarbonImmutable::now()->subMinutes($run['at']), duration: $run['duration'],
                commit: $run['commit'], branch: $run['branch'], trigger: $run['trigger'], deployment: $run['deployment'] ?? null, journey: $run['journey'] ?? null, previous: $run['previous'] ?? null,
                results: $run['results'] ?? [], details: $run['details'] ?? [],
            ))->sortByDesc(fn (TestRun $run) => [$run->startedAt->getTimestamp(), $run->key]);
    }

    public function save(Organisation $organisation, User $user, ?string $key, array $values): string
    {
        $key ??= 'journey-'.Str::lower(Str::random(10));

        $this->store->update($this->key($organisation, 'journeys'), function (array $saved) use ($key, $values) {
            $before = $saved[$key] ?? DemoTestingWorld::journeys()[$key] ?? [];
            // An approval is for the journey as it was read, so any change needs a fresh one.
            $saved[$key] = [...array_intersect_key($before, array_flip(['file', 'regression', 'task_id'])), ...$values, 'status' => Journey::DRAFT];

            return $saved;
        });
        $this->audit->record($organisation, $user, 'testing.journey_saved', null, ['journey' => $key, 'simulated' => true]);

        return $key;
    }

    public function approve(Organisation $organisation, User $user, Journey $journey): void
    {
        $this->change($organisation, $journey, ['status' => Journey::APPROVED, 'approved_by' => $user->name]);
        $this->audit->record($organisation, $user, 'testing.journey_approved', null, ['journey' => $journey->key, 'simulated' => true]);
    }

    public function run(Organisation $organisation, User $user, Journey $journey): string
    {
        if (! $journey->isApproved()) {
            throw new InvalidArgumentException('Someone needs to approve this journey before it runs.');
        }

        $finding = DemoTestingWorld::journeys()[$journey->key]['regression'] ?? null;
        $finding = $finding ? $this->monitoring->find($organisation, $user, $finding) : null;
        $fails = $finding && $finding->status->isActive() && $finding->status->value !== 'awaiting_verification';
        $key = 'run-'.$this->store->next('testing-run', 1043);

        $run = [
            'name' => $journey->name, 'suite' => 'playwright', 'journey' => $journey->key, 'repository' => $journey->site->repositories->first()->full_name, 'site' => $journey->site->key, 'environment' => $journey->environment,
            'status' => $fails ? 'failed' : 'passed', 'started' => now()->toIso8601String(), 'duration' => $fails ? '48.9 sec' : number_format(1.4 + 1.3 * count($journey->steps), 1).' sec',
            'commit' => $journey->lastRun->commit ?? 'e93b1c7', 'branch' => 'main', 'trigger' => 'Run by '.$user->name, 'deployment' => $journey->lastRun?->deployment, 'previous' => $journey->lastRun?->key,
            ...($fails ? DemoTestingWorld::checkoutFailed() : ['results' => $this->passes($journey)]),
        ];
        $this->store->update($this->key($organisation, 'runs'), fn (array $runs) => array_slice([...$runs, $key => $run], -self::KEEP_RUNS, null, true));
        $this->audit->record($organisation, $user, 'testing.journey_run', null, ['journey' => $journey->key, 'run' => $key, 'simulated' => true]);

        return $key;
    }

    public function addToRepository(Organisation $organisation, User $user, Journey $journey): Task
    {
        if (! $journey->isApproved()) {
            throw new InvalidArgumentException('Approve the journey first, so the test that goes in the repository is one someone has read.');
        }

        $task = null;
        $this->store->update($this->key($organisation, 'journeys'), function (array $saved) use ($organisation, $user, $journey, &$task) {
            $id = $saved[$journey->key]['task_id'] ?? null;
            $task = $id ? Task::query()->whereIn('project_id', $organisation->projects()->select('id'))->find($id) : null;

            if (! $task) {
                $repository = $journey->site->repositories->first();
                $file = $journey->file ?? 'tests/browser/'.Str::slug($journey->name).'.spec.ts';
                $task = $this->tasks->create($repository->project, $user, 'Add the browser journey: '.$journey->name,
                    "Add this approved Playwright test to the repository as `{$file}`, and make sure CI runs it.\n\n```ts\n".PlaywrightScript::for($journey->toForm())."```\n\nKeep the steps and checks as they are. If the site needs a better label or role to find something, say so rather than changing what is tested.", $repository);
                $saved[$journey->key] = [...($saved[$journey->key] ?? DemoTestingWorld::journeys()[$journey->key]), 'task_id' => $task->id];
            }

            return $saved;
        });

        return $task;
    }

    /** Picks a prepared journey by its words. A demonstration never calls a model. */
    public function suggest(string $description, Organisation $organisation, User $user): ?array
    {
        $example = collect(DemoTestingWorld::examples())->first(fn (array $example) => Str::contains(mb_strtolower($description), $example['words']));

        return $example ? array_diff_key($example, ['words' => true]) : null;
    }

    private function journey(string $key, array $journey, MonitoredSite $site, Collection $runs): Journey
    {
        return new Journey(
            key: $key, name: $journey['name'], description: $journey['description'], site: $site, environment: $journey['environment'], path: $journey['path'], account: $journey['account'], changesData: $journey['changes_data'],
            steps: $journey['steps'], checks: $journey['checks'], browser: $journey['browser'], viewport: $journey['viewport'], schedule: $journey['schedule'], onDeployment: $journey['on_deployment'], onPullRequest: $journey['on_pull_request'],
            timeout: $journey['timeout'], notify: $journey['notify'], status: $journey['status'], approvedBy: $journey['approved_by'] ?? null, file: $journey['file'] ?? null, taskId: $journey['task_id'] ?? null,
            lastRun: $runs->first(), lastPassed: $runs->firstWhere('status', 'passed')?->startedAt,
        );
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function passes(Journey $journey): array
    {
        return [
            ['Open '.$journey->path, 'passed', '1.4 sec'],
            ...array_map(fn (array $step) => [Journey::ACTIONS[$step['action']].' "'.$step['target'].'"', 'passed', '1.1 sec'], $journey->steps),
            ...array_map(fn (array $check) => [Journey::CHECKS[$check['kind']].' "'.$check['value'].'"', 'passed', '0.1 sec'], $journey->checks),
        ];
    }

    private function change(Organisation $organisation, Journey $journey, array $values): void
    {
        $this->store->update($this->key($organisation, 'journeys'), fn (array $saved) => [...$saved, $journey->key => [...($saved[$journey->key] ?? DemoTestingWorld::journeys()[$journey->key]), ...$values]]);
    }

    private function key(Organisation $organisation, string $what): string
    {
        return "testing:{$organisation->id}:{$what}";
    }
}
