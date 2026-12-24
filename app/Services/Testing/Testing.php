<?php

namespace App\Services\Testing;

use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\TaskTestRun;
use App\Models\User;
use App\Services\Monitoring\Monitoring;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * What the Testing screens show. Pilot doesn't run or record automated tests yet, so this class has no suites, journeys
 * or runs to give; checks on a task's pull request stay on the task. A demonstration environment binds a subclass with
 * simulated ones (App\Services\Demo\Simulated\DemoTesting).
 */
class Testing
{
    public function __construct(protected readonly Monitoring $monitoring) {}

    /** Whether journeys can be written, approved and run here. */
    public function available(): bool
    {
        return false;
    }

    /** @return list<array{key: string, type: string, repository: ProjectRepository, name: string, command: string, enabled: bool, trigger: string, timeout: int, required: bool, state: string, run: ?TestRun}> */
    public function suites(Organisation $organisation, User $user): array
    {
        return [];
    }

    /** @return Collection<string, Journey> */
    public function journeys(Organisation $organisation, User $user): Collection
    {
        return collect();
    }

    /** @return Collection<string, TestRun> newest first */
    public function runs(Organisation $organisation, User $user): Collection
    {
        return collect();
    }

    /**
     * People's own testing (UAT), from the tasks it belongs to. Shown beside automated results and never counted with them.
     *
     * @return Collection<int, TaskTestRun>
     */
    public function manual(Organisation $organisation): Collection
    {
        // Through the task model, so its access rules leave out work on repositories this person can't read.
        $tasks = Task::query()->whereIn('project_id', $organisation->projects()->select('id'))->notArchived()->select('tasks.id');

        return TaskTestRun::query()->whereIn('task_id', $tasks)->where('status', '!=', TaskTestRun::STATUS_OUTDATED)
            ->with('task:id,project_id,title,status', 'tester:id,name')->latest('id')->limit(5)->get();
    }

    public function saveSuite(Organisation $organisation, User $user, string $key, array $values): void
    {
        $this->unavailable();
    }

    public function save(Organisation $organisation, User $user, ?string $key, array $values): string
    {
        $this->unavailable();
    }

    public function approve(Organisation $organisation, User $user, Journey $journey): void
    {
        $this->unavailable();
    }

    public function run(Organisation $organisation, User $user, Journey $journey): string
    {
        $this->unavailable();
    }

    /** Starts the task that adds an approved journey to its repository, so the test is reviewed like any other code. */
    public function addToRepository(Organisation $organisation, User $user, Journey $journey): Task
    {
        $this->unavailable();
    }

    /** @return ?array<string, mixed> a first draft of a journey, from a description */
    public function suggest(string $description, Organisation $organisation, User $user): ?array
    {
        return null;
    }

    protected function unavailable(): never
    {
        throw new InvalidArgumentException('Pilot can\'t run automated tests yet.');
    }
}
