<?php

namespace App\Services\Workflows;

use App\Models\Organisation;
use App\Models\ProjectRepository;
use App\Models\Task;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowVersion;
use App\Services\AuditLogger;
use App\Services\Repositories\RepositoryAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class WorkflowService
{
    public const UNAVAILABLE = 'That workflow can\'t be used any more. Choose another.';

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
                ?? $this->make($organisation, null, Workflow::DEFAULT_NAME, new WorkflowSettings, default: true);
        });
    }

    /** The first-run "Keep it" answer: the team accepts its default workflow as it is, so the step is done. */
    public function keepDefault(Organisation $organisation, User $actor): Workflow
    {
        $workflow = $this->defaultFor($organisation);

        if ($organisation->workflow_chosen_at === null) {
            $organisation->forceFill(['workflow_chosen_at' => now()])->save();
            $this->audit->record($organisation, $actor, 'workflow.default_kept', $workflow);
        }

        return $workflow;
    }

    public function workflowFor(ProjectRepository $repository): Workflow
    {
        $organisation = $repository->project->organisation;
        $chosen = $repository->workflow;

        // A repository can only follow its own team's workflows.
        return $chosen && $chosen->organisation_id === $organisation->id ? $chosen : $this->defaultFor($organisation);
    }

    /**
     * The workflow version a new task follows. The order is: the workflow someone chose for the
     * task, then the main repository's own workflow, then the team default. Whichever it is, the
     * task never needs fewer plan approvals than any repository it works on asks for: where the
     * natural choice would, the strictest of the repositories' workflows is used instead, and an
     * explicit choice that would lower the bar is refused (A47).
     *
     * @param  iterable<ProjectRepository>  $also  the task's other repositories
     *
     * @throws InvalidArgumentException when the chosen workflow belongs to another team or would weaken a repository's approval rule
     */
    public function versionForTask(ProjectRepository $repository, iterable $also = [], ?Workflow $chosen = null): WorkflowVersion
    {
        $organisation = $repository->project->organisation;
        $versions = collect([$repository, ...$also])->map(fn (ProjectRepository $each) => $this->currentVersionFor($each));
        $required = $versions->max(fn (WorkflowVersion $version) => $version->settings()->planApprovals);

        if ($chosen) {
            if ($chosen->organisation_id !== $organisation->id) {
                throw new InvalidArgumentException('That workflow belongs to another team.');
            }

            $version = $chosen->latestVersion()->firstOrFail();

            if ($version->settings()->planApprovals < $required) {
                throw new InvalidArgumentException("{$chosen->name} asks for fewer plan approvals than one of this task's repositories requires ({$required}). Choose a workflow with at least {$required}.");
            }

            return $version;
        }

        // The main repository's workflow, unless another of the task's repositories is stricter.
        return $versions->first()->settings()->planApprovals >= $required
            ? $versions->first()
            : $versions->first(fn (WorkflowVersion $version) => $version->settings()->planApprovals === $required);
    }

    /**
     * What each repository's own workflow asks for, and each workflow someone could choose instead, so a form can show
     * the policy checks as people choose.
     *
     * @param  Collection<int, ProjectRepository>  $repositories
     * @param  Collection<int, Workflow>  $workflows
     * @return array{repositories: Collection<int, array<string, mixed>>, workflows: Collection<int, array<string, mixed>>}
     */
    public function policies(Collection $repositories, Collection $workflows): array
    {
        $rules = fn (WorkflowVersion $version) => ['version' => $version->version, 'approvals' => $version->settings()->planApprovals, 'tickets' => $version->settings()->ticketUpdates];

        return [
            'repositories' => $repositories->mapWithKeys(function (ProjectRepository $repository) use ($rules) {
                $version = $this->currentVersionFor($repository);

                return [$repository->id => ['name' => $repository->full_name, 'workflow' => $version->workflow->name, ...$rules($version)]];
            }),
            'workflows' => $workflows->filter->latestVersion->mapWithKeys(fn (Workflow $workflow) => [$workflow->id => ['name' => $workflow->name, ...$rules($workflow->latestVersion)]]),
        ];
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

    /**
     * A new workflow from a library template. Custom starts from the team default, like create().
     * It is published straight away as version 1, so repositories can be pointed at it.
     */
    public function createFromTemplate(Organisation $organisation, User $actor, string $name, string $template): Workflow
    {
        $from = $template === WorkflowTemplates::CUSTOM || ! WorkflowTemplates::has($template)
            ? $this->defaultFor($organisation)->latestVersion()->firstOrFail()->settings()
            : WorkflowTemplates::all()[$template]['settings'];

        return DB::transaction(function () use ($organisation, $actor, $name, $from, $template): Workflow {
            $workflow = $this->make($organisation, $actor, $name, $from);
            $workflow->update(['template' => WorkflowTemplates::has($template) ? $template : WorkflowTemplates::CUSTOM]);

            return $workflow;
        });
    }

    /**
     * Keeps changes without putting them into effect. No task or repository follows a draft; it
     * becomes the workflow's next version only when someone publishes it.
     */
    public function saveDraft(Workflow $workflow, User $actor, WorkflowSettings $settings): void
    {
        $published = $workflow->latestVersion()->firstOrFail()->settings();

        if ($published->equals($settings)) {
            $this->discardDraft($workflow, $actor);

            return;
        }

        $workflow->update(['draft_settings' => $settings->toArray(), 'draft_by' => $actor->id, 'draft_at' => now()]);
        $this->audit->record($workflow->organisation, $actor, 'workflow.draft_saved', $workflow, ['changed' => $this->differences($published, $settings)]);
    }

    public function discardDraft(Workflow $workflow, User $actor): void
    {
        if ($workflow->draft_settings === null) {
            return;
        }

        $workflow->update(['draft_settings' => null, 'draft_by' => null, 'draft_at' => null]);
        $this->audit->record($workflow->organisation, $actor, 'workflow.draft_discarded', $workflow);
    }

    /**
     * Puts the draft into effect as a new version, once it passes validation. New tasks follow it;
     * tasks under way stay on the version they started with.
     *
     * @throws InvalidArgumentException naming what has to change first
     */
    public function publish(Workflow $workflow, User $actor): void
    {
        $draft = $workflow->draft();

        if (! $draft) {
            throw new InvalidArgumentException('There are no changes to publish.');
        }

        if ($problems = $draft->problems()) {
            throw new InvalidArgumentException(implode(' ', $problems));
        }

        DB::transaction(function () use ($workflow, $actor, $draft): void {
            $this->update($workflow, $actor, $workflow->name, $draft);
            $workflow->update(['draft_settings' => null, 'draft_by' => null, 'draft_at' => null]);
        });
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

        // Counted for the whole team: a repository or task the person can't see still follows the workflow.
        if (RepositoryAccess::unrestricted(fn () => $workflow->repositories()->exists())) {
            throw new InvalidArgumentException('Move its repositories to another workflow first.');
        }

        $underWay = RepositoryAccess::unrestricted(fn () => Task::query()
            ->whereIn('workflow_version_id', $workflow->versions()->select('id'))
            ->whereNotIn('status', Task::FINISHED)
            ->exists());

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
