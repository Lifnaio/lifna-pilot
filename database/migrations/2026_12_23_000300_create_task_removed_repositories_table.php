<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Repositories a task used to work on. Its conversation may still quote their code, so opening the
 * task still takes access to them (A49).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_removed_repositories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_repository_id')->constrained()->cascadeOnDelete();
            $table->foreignId('removed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['task_id', 'project_repository_id'], 'task_removed_repositories_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_removed_repositories');
    }
};
