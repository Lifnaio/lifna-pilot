<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->timestamp('merged_at')->nullable()->after('pull_request_url');
        });

        Schema::table('project_repositories', function (Blueprint $table) {
            $table->boolean('close_issue_on_merge')->default(true)->after('pr_title_format');
            $table->boolean('uat_before_merge')->default(true)->after('close_issue_on_merge');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('merged_at');
        });

        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn(['close_issue_on_merge', 'uat_before_merge']);
        });
    }
};
