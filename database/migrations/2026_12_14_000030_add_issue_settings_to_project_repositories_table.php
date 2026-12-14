<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->boolean('show_issues')->default(true)->after('close_issue_on_merge');
            $table->json('issue_labels')->nullable()->after('show_issues');
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn(['show_issues', 'issue_labels']);
        });
    }
};
