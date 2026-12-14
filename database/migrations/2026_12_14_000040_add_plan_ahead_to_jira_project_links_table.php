<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            $table->foreignId('plan_ahead_by')->nullable()->after('comment_test_steps')->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('plan_ahead_per_night')->default(10)->after('plan_ahead_by');
            $table->boolean('plan_ahead_comment')->default(false)->after('plan_ahead_per_night');
        });
    }

    public function down(): void
    {
        Schema::table('jira_project_links', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_ahead_by');
            $table->dropColumn(['plan_ahead_per_night', 'plan_ahead_comment']);
        });
    }
};
