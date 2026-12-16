<?php

namespace App\Services\Workflows;

use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowVersion;
use App\Services\AuditLogger;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class WorkflowService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** Every team has a default workflow; one is made with today's behaviour the first time it's needed. */
    public function defaultFor(Organisation $organisation): Workflow
    {
        $existing = $organisation->workflows()->where('is_default', true)->first();

        if ($existing) {
            return $existing;
        }

        return DB::transaction(function () use ($organisation): Workflow {
            // Locking the team row stops two first requests both creating a default.
            Organisation::query()->whereKey($organisation->id)->lockForUpdate()->first();

            return $organisation->workflows()->where('is_default', true)->first()
                ?? $this->make($organisation, null, Workflow::DEFAULT_NAME, new WorkflowSettings(liveSite: $this->usesLiveSite($organisation)), default: true);
        });
    }

    // A team that already set up log search or site watching keeps the agent using them until someone changes the workflow.
    private function usesLiveSite(Organisation $organisation): bool
    {
        return ProjectRepository::query()
            ->whereHas('project', fn ($query) => $query->where('organisation_id', $organisation->id))
            ->where(fn ($query) => $query->whereNotNull('log_provider')->orWhere('watch_site', true))
            ->exists();
    }

    public function workflowFor(ProjectRepository $repository): Workflow
    {
        $organisation = $repository->project->organisation;
        $chosen = $repository->workflow;

        // A repository can only follow its own team's workflows.
        return $chosen && $chosen->organisation_id === $organisation->id ? $chosen : $this->defaultFor($organisation);
    }

    public function currentVersionFor(ProjectRepository $repository): WorkflowVersion
    {
        return $this->workflowFor($repository)->latestVersion()->firstOrFail();
    }

    public function settingsFor(Task $task): WorkflowSettings
    {
        $version = $task->workflowVersion;

        if ($version && $version->organisation_id === $task->project->organisation_id) {
            return $version->settings();
        }

        return $task->repository ? $this->currentVersionFor($task->repository)->settings() : new WorkflowSettings;
    }

    /** A new workflow starts as a copy of the team's default. */
    public function create(Organisation $organisation, User $actor, string $name): Workflow
    {
        $from = $this->defaultFor($organisation)->latestVersion()->firstOrFail()->settings();

        return DB::transaction(fn (): Workflow => $this->make($organisation, $actor, $name, $from));
    }

    public function update(Workflow $workflow, User $actor, string $name, WorkflowSettings $settings): void
    {
        DB::transaction(function () use ($workflow, $actor, $name, $settings): void {
            $latest = $workflow->versions()->lockForUpdate()->orderByDesc('version')->firstOrFail();
            $before = $latest->settings();
            $renamed = $workflow->name !== $name;
            $changed = ! $before->equals($settings);

            if (! $renamed && ! $changed) {
                return;
            }

            $from = $workflow->name;
            $workflow->update(['name' => $name]);

            if ($changed) {
                $latest = $this->addVersion($workflow, $actor, $settings, $latest->version + 1);
            }

            $this->audit->record($workflow->organisation, $actor, 'workflow.changed', $workflow, array_filter([
                'name' => $renamed ? ['from' => $from, 'to' => $name] : null,
                'version' => $latest->version,
                'changed' => $changed ? $this->differences($before, $settings) : null,
            ]));
        });
    }

    public function makeDefault(Workflow $workflow, User $actor): void
    {
        if ($workflow->is_default) {
            return;
        }

        DB::transaction(function () use ($workflow, $actor): void {
            $previous = $workflow->organisation->workflows()->where('is_default', true)->lockForUpdate()->first();
            $previous?->update(['is_default' => false]);
            $workflow->update(['is_default' => true]);

            $this->audit->record($workflow->organisation, $actor, 'workflow.default_changed', $workflow, [
                'from' => $previous?->name,
                'to' => $workflow->name,
            ]);
        });
    }

    /** Refused while anything still follows it, so no task or repository is moved on to other rules silently. */
    public function delete(Workflow $workflow, User $actor): void
    {
        if ($workflow->is_default) {
            throw new InvalidArgumentException('Choose another default workflow before removing this one.');
        }

        if ($workflow->repositories()->exists()) {
            throw new InvalidArgumentException('Move its repositories to another workflow first.');
        }

        $underWay = Task::query()
            ->whereIn('workflow_version_id', $workflow->versions()->select('id'))
            ->whereNotIn('status', Task::FINISHED)
            ->exists();

        if ($underWay) {
            throw new InvalidArgumentException('Tasks under way still follow this workflow. Remove it once they are finished.');
        }

        DB::transaction(function () use ($workflow, $actor): void {
            $this->audit->record($workflow->organisation, $actor, 'workflow.deleted', $workflow, ['name' => $workflow->name]);
            $workflow->delete();
        });
    }

    private function make(Organisation $organisation, ?User $actor, string $name, WorkflowSettings $settings, bool $default = false): Workflow
    {
        $workflow = $organisation->workflows()->create(['name' => $name, 'is_default' => $default]);
        $this->addVersion($workflow, $actor, $settings, 1);

        $this->audit->record($organisation, $actor, 'workflow.created', $workflow, ['name' => $name, 'default' => $default]);

        return $workflow;
    }

    private function addVersion(Workflow $workflow, ?User $actor, WorkflowSettings $settings, int $version): WorkflowVersion
    {
        return $workflow->versions()->create([
            'organisation_id' => $workflow->organisation_id,
            'version' => $version,
            'settings' => $settings->toArray(),
            'created_by' => $actor?->id,
        ]);
    }

    /** @return list<string> dotted keys whose value changed, such as uat.before_merge */
    private function differences(WorkflowSettings $before, WorkflowSettings $after): array
    {
        $old = Arr::dot($before->toArray());

        return array_keys(array_filter(Arr::dot($after->toArray()), fn ($value, $key) => $old[$key] !== $value, ARRAY_FILTER_USE_BOTH));
    }
}
