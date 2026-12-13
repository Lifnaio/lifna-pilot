<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            // What makes pickup start a ticket: the pickup label, reaching one of the chosen statuses, or either.
            $table->string('pickup_trigger', 10)->default('label')->after('pickup_overnight');
            $table->json('pickup_status_ids')->nullable()->after('pickup_trigger');
        });

        Schema::table('project_repositories', function (Blueprint $table) {
            // Jira tickets with one of these labels are worked on in this repository.
            $table->json('jira_labels')->nullable()->after('uat_before_merge');
            // Where Jira tickets go when no label matches. At most one per project, kept so by JiraProjectLinks.
            $table->boolean('jira_default')->default(false)->after('jira_labels');
        });
    }

    public function down(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            $table->dropColumn(['pickup_trigger', 'pickup_status_ids']);
        });

        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn(['jira_labels', 'jira_default']);
        });
    }
};
