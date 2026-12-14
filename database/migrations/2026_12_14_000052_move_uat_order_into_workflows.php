<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $repositories = DB::table('project_repositories')
            ->join('projects', 'projects.id', '=', 'project_repositories.project_id')
            ->get(['project_repositories.id', 'project_repositories.uat_before_merge', 'projects.organisation_id']);

        // Teams whose repositories disagreed get a second workflow, so every repository keeps its order.
        foreach ($repositories->groupBy('organisation_id') as $organisationId => $teamRepositories) {
            $before = $this->workflow((int) $organisationId, 'Standard', true, true);
            $after = $teamRepositories->contains(fn ($r) => ! $r->uat_before_merge)
                ? $this->workflow((int) $organisationId, 'UAT after merging', false, false)
                : null;

            foreach ($teamRepositories as $repository) {
                [$workflowId, $versionId] = $repository->uat_before_merge || ! $after ? $before : $after;

                DB::table('project_repositories')->where('id', $repository->id)
                    ->update(['workflow_id' => $workflowId === $before[0] ? null : $workflowId]);
                DB::table('tasks')->where('project_repository_id', $repository->id)
                    ->update(['workflow_version_id' => $versionId]);
            }
        }

        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn('uat_before_merge');
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->boolean('uat_before_merge')->default(true)->after('close_issue_on_merge');
        });

        $repositories = DB::table('project_repositories')
            ->join('projects', 'projects.id', '=', 'project_repositories.project_id')
            ->get(['project_repositories.id', 'project_repositories.workflow_id', 'projects.organisation_id']);

        foreach ($repositories as $repository) {
            $workflowId = $repository->workflow_id
                ?? DB::table('workflows')->where('organisation_id', $repository->organisation_id)->where('is_default', true)->value('id');
            $settings = json_decode((string) DB::table('workflow_versions')->where('workflow_id', $workflowId)->orderByDesc('version')->value('settings'), true);

            DB::table('project_repositories')->where('id', $repository->id)
                ->update(['uat_before_merge' => (bool) ($settings['uat']['before_merge'] ?? true)]);
        }
    }

    /** @return array{0: int, 1: int} the workflow's id and its first version's id */
    private function workflow(int $organisationId, string $name, bool $default, bool $uatBeforeMerge): array
    {
        $id = DB::table('workflows')->insertGetId([
            'organisation_id' => $organisationId,
            'name' => $name,
            'is_default' => $default,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $versionId = DB::table('workflow_versions')->insertGetId([
            'workflow_id' => $id,
            'organisation_id' => $organisationId,
            'version' => 1,
            'settings' => json_encode([
                'code_review' => ['answer_reviews' => true, 'fix_failed_checks' => true, 'resolve_conflicts' => true],
                'uat' => ['enabled' => true, 'before_merge' => $uatBeforeMerge],
            ]),
            'created_at' => now(),
        ]);

        return [$id, $versionId];
    }
};
