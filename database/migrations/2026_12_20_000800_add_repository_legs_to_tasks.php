<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A task that works on several repositories has a branch, pull request, reviews and checks
        // in each of them, and finishes only when every one of those pull requests has merged.
        Schema::table('task_repositories', function (Blueprint $table) {
            $table->string('status', 20)->nullable()->after('added_by');
            $table->boolean('pull_request_draft')->nullable()->after('pull_request_url');
            $table->json('pull_request_reviews')->nullable()->after('pull_request_draft');
            $table->string('checks_sha', 40)->nullable()->after('checks_state');
            $table->string('checks_failing', 500)->nullable()->after('checks_sha');
            // The order people are asked to merge in: a repository waits for those before it.
            $table->unsignedSmallInteger('merge_order')->nullable()->after('primary');
            // The last plan carried out here, so a retry after a failure elsewhere doesn't repeat it.
            $table->unsignedBigInteger('implemented_plan_id')->nullable()->after('merged_at');
            $table->index(['pull_request_number', 'project_repository_id'], 'task_repositories_pr_repository_index');
        });

        Schema::table('tasks', function (Blueprint $table) {
            // How many of a multi-repository task's pull requests are still open, kept here so lists don't have to count.
            $table->unsignedTinyInteger('open_pull_requests')->default(0)->after('pull_request_reviews');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', fn (Blueprint $table) => $table->dropColumn('open_pull_requests'));

        Schema::table('task_repositories', function (Blueprint $table) {
            $table->dropIndex('task_repositories_pr_repository_index');
            $table->dropColumn(['status', 'pull_request_draft', 'pull_request_reviews', 'checks_sha', 'checks_failing', 'merge_order', 'implemented_plan_id']);
        });
    }
};
