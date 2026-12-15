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
    public function create(Organisation $organisation, User $actor, array $data): Project
    {
        $this->billing->assertCanAddProject($organisation);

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
