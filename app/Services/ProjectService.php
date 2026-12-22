<?php

namespace App\Services;

use App\Models\Organisation;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Billing\Billing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ProjectService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly Billing $billing,
    ) {}

    /** @param array{name: string, description?: string|null} $data */
    /**
     * The one project that holds a team's repositories and tasks. Projects aren't shown any more
     * (decided 21 Dec 2026): it is created the first time the team adds a repository.
     */
    public function workspaceFor(Organisation $organisation, ?User $actor): Project
    {
        return $organisation->projects()->orderBy('id')->first()
            ?? DB::transaction(function () use ($organisation, $actor): Project {
                // Locked so two people adding their first repository at once don't make two.
                Organisation::query()->whereKey($organisation->id)->lockForUpdate()->first();

                return $organisation->projects()->orderBy('id')->first() ?? tap($organisation->projects()->create([
                    'name' => $organisation->name,
                    'slug' => $this->uniqueSlug($organisation, $organisation->name),
                ]), fn (Project $project) => $this->audit->record($organisation, $actor, 'project.created', $project));
            });
    }

    public function create(Organisation $organisation, User $actor, array $data): Project
    {
        return DB::transaction(function () use ($organisation, $actor, $data): Project {
            $project = $organisation->projects()->create([
                'name' => $data['name'],
                'slug' => $this->uniqueSlug($organisation, $data['name']),
                'description' => $data['description'] ?? null,
            ]);

            $this->audit->record($organisation, $actor, 'project.created', $project);

            return $project;
        });
    }

    /**
     * A soft delete: the project, its tasks and repository links stay in the database, out of sight,
     * so an operator can restore them. Nothing on GitHub, GitLab, Jira or a host is touched.
     */
    public function delete(Project $project, User $actor): void
    {
        // An agent writing a change would lose its project halfway through and could still push.
        if ($project->tasks()->where('status', Task::STATUS_IMPLEMENTING)->exists()) {
            throw new InvalidArgumentException('Pilot is writing a change in this project. Delete it once that has finished.');
        }

        DB::transaction(function () use ($project, $actor): void {
            $project->delete();
            $this->audit->record($project->organisation, $actor, 'project.deleted', $project, ['name' => $project->name]);
        });
    }

    private function uniqueSlug(Organisation $organisation, string $name): string
    {
        $base = Str::slug($name) ?: 'project';
        $slug = $base;

        for ($i = 2; $organisation->projects()->withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }
}
