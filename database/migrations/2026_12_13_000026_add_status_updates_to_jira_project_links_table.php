<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            // The Jira status to move a ticket to as its task reaches each stage, by stage. Stages left out are not moved.
            $table->json('status_moves')->nullable()->after('pickup_status_ids');
            $table->boolean('comment_on_pull_request')->default(false)->after('status_moves');
        });
    }

    public function down(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            $table->dropColumn(['status_moves', 'comment_on_pull_request']);
        });
    }
};
