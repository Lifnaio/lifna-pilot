<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Projects and repository groups leave the product (decided 21 Dec 2026): a team's repositories sit
 * together, with team defaults and per-repository overrides. Each team keeps one project row as the
 * container for its repositories and tasks; every other project of the team is merged into it.
 *
 * Nothing is lost. Repositories keep their own workflow, hosting, logs, site watch, issue and Jira
 * label settings, because those already live on the repository. Jira links move across, and each
 * keeps the default repository its old group sent tickets to (the new default_repository_id). The
 * rare clash (the same Jira project linked in two groups, the same repository added twice, the
 * same ticket imported twice) keeps the first and records the other on the audit trail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            $table->foreignId('default_repository_id')->nullable()->after('jira_project_key')->constrained('project_repositories')->nullOnDelete();
        });

        // A deleted project stays deleted, with its tasks, where an operator can still restore it.
        $teams = DB::table('projects')->whereNull('deleted_at')->select('organisation_id')->groupBy('organisation_id')->havingRaw('count(*) > 1')->pluck('organisation_id');

        foreach ($teams as $teamId) {
            DB::transaction(fn () => $this->mergeTeam((int) $teamId));
        }
    }

    private function mergeTeam(int $teamId): void
    {
        $projects = DB::table('projects')->where('organisation_id', $teamId)->whereNull('deleted_at')->orderBy('id')->get();
        $keeper = $projects->shift();
        $team = DB::table('organisations')->where('id', $teamId)->first();

        foreach ($projects as $project) {
            $merged = ['from_project_id' => $project->id, 'from_name' => $project->name, 'kept' => [], 'clashes' => []];

            // The group's default repository for its Jira tickets, before the flag is cleared below.
            $groupDefault = DB::table('project_repositories')->where('project_id', $project->id)->where('jira_default', true)->value('id');

            foreach (DB::table('project_repositories')->where('project_id', $project->id)->get() as $repository) {
                $twin = DB::table('project_repositories')->where('project_id', $keeper->id)
                    ->where(fn ($q) => $repository->github_repository_id !== null
                        ? $q->where('github_repository_id', $repository->github_repository_id)
                        : $q->where('gitlab_host', $repository->gitlab_host)->where('gitlab_project_id', $repository->gitlab_project_id))
                    ->first();

                if ($twin) {
                    // The same repository in two groups: its tasks join the kept row, whose settings win.
                    DB::table('tasks')->where('project_repository_id', $repository->id)->update(['project_repository_id' => $twin->id]);
                    if (Schema::hasTable('task_repositories')) {
                        // Read first: MySQL can't update a table filtered by a subquery on itself.
                        $already = DB::table('task_repositories')->where('project_repository_id', $twin->id)->pluck('task_id')->all();
                        DB::table('task_repositories')->where('project_repository_id', $repository->id)
                            ->whereNotIn('task_id', $already ?: [0])
                            ->update(['project_repository_id' => $twin->id]);
                    }
                    $merged['clashes'][] = ['repository' => $repository->full_name, 'kept_settings_of' => $keeper->name];
                    $groupDefault = $groupDefault === $repository->id ? $twin->id : $groupDefault;
                    DB::table('project_repositories')->where('id', $repository->id)->delete();

                    continue;
                }

                DB::table('project_repositories')->where('id', $repository->id)->update(['project_id' => $keeper->id, 'jira_default' => false]);
            }

            foreach (DB::table('tasks')->where('project_id', $project->id)->get(['id', 'source', 'external_id']) as $task) {
                $clash = $task->external_id !== null && DB::table('tasks')->where('project_id', $keeper->id)
                    ->where('source', $task->source)->where('external_id', $task->external_id)->exists();
                // A ticket imported in both groups: the second keeps its history but no longer claims the ticket.
                DB::table('tasks')->where('id', $task->id)->update(['project_id' => $keeper->id, ...($clash ? ['external_id' => $task->external_id.'#'.$task->id] : [])]);
                if ($clash) {
                    $merged['clashes'][] = ['task_id' => $task->id, 'ticket' => $task->external_id];
                }
            }

            foreach (DB::table('jira_project_links')->where('project_id', $project->id)->get() as $link) {
                if (DB::table('jira_project_links')->where('project_id', $keeper->id)->where('jira_project_key', $link->jira_project_key)->exists()) {
                    $merged['clashes'][] = ['jira_project' => $link->jira_project_key, 'kept_settings_of' => $keeper->name, 'dropped' => (array) $link];
                    DB::table('jira_project_links')->where('id', $link->id)->delete();

                    continue;
                }
                DB::table('jira_project_links')->where('id', $link->id)->update(['project_id' => $keeper->id, 'default_repository_id' => $groupDefault]);
                $merged['kept'][] = $link->jira_project_key;
            }

            DB::table('audit_events')->insert([
                'organisation_id' => $teamId,
                'actor_id' => null,
                'action' => 'project.merged',
                'subject_type' => 'App\\Models\\Project',
                'subject_id' => $keeper->id,
                'metadata' => json_encode($merged),
                'created_at' => now(),
            ]);
            // Emptied and set aside like any deleted project, so the row still explains old audit events.
            DB::table('projects')->where('id', $project->id)->update(['deleted_at' => now()]);
        }

        DB::table('projects')->where('id', $keeper->id)->update(['name' => $team->name ?? $keeper->name]);
    }

    public function down(): void
    {
        // Merged groups can't be split again automatically; the audit trail says what was where.
        Schema::table('jira_project_links', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_repository_id');
        });
    }
};
