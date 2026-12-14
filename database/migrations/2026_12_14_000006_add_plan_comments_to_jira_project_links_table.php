<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            $table->boolean('comment_on_plan_approved')->default(false)->after('comment_on_pull_request');
            $table->boolean('comment_test_steps')->default(false)->after('comment_on_plan_approved');
        });
    }

    public function down(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            $table->dropColumn(['comment_on_plan_approved', 'comment_test_steps']);
        });
    }
};
