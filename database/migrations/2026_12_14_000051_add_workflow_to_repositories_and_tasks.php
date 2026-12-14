<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            // Null means the team's default workflow.
            $table->foreignId('workflow_id')->nullable()->after('project_id')->constrained()->nullOnDelete();
        });

        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('workflow_version_id')->nullable()->after('project_repository_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workflow_version_id');
        });

        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workflow_id');
        });
    }
};
