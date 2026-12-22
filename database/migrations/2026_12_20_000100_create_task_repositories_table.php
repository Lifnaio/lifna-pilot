<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every repository a task works on. The task's own project_repository_id stays as its main
        // repository; this table lists that one and any others, each with its own branch and pull request.
        Schema::create('task_repositories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_repository_id')->constrained()->cascadeOnDelete();
            $table->boolean('primary')->default(false);
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('branch')->nullable();
            $table->unsignedBigInteger('pull_request_number')->nullable();
            $table->string('pull_request_url', 2048)->nullable();
            $table->string('checks_state')->nullable();
            $table->timestamp('merged_at')->nullable();
            $table->timestamps();
            $table->unique(['task_id', 'project_repository_id']);
        });

        DB::table('tasks')->whereNotNull('project_repository_id')->orderBy('id')->chunkById(500, function ($tasks) {
            DB::table('task_repositories')->insert($tasks->map(fn ($task) => [
                'task_id' => $task->id,
                'project_repository_id' => $task->project_repository_id,
                'primary' => true,
                'created_at' => $task->created_at,
                'updated_at' => $task->updated_at,
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_repositories');
    }
};
