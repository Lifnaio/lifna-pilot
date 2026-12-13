<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            // Saved filters narrow every ticket list for this Jira project, so unwanted tickets never show.
            $table->string('filter_label', 100)->nullable()->after('pickup_overnight');
            // Jira status ids, kept as a list (MySQL reorders JSON object keys, but not list items).
            $table->json('hidden_status_ids')->nullable()->after('filter_label');
        });
    }

    public function down(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            $table->dropColumn(['filter_label', 'hidden_status_ids']);
        });
    }
};
