<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 'team': everyone in the team sees every repository, as before. 'provider': GitHub decides.
        Schema::table('organisations', function (Blueprint $table) {
            $table->string('repository_access', 16)->default('team');
        });

        // What GitHub last said about each person and repository. Lists read this; nothing here grants
        // access by itself once it is older than RepositoryAccess::MAX_AGE_HOURS.
        Schema::create('repository_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_repository_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('permission', 16)->nullable();
            $table->boolean('allowed')->default(false);
            $table->timestamp('checked_at');
            $table->unique(['project_repository_id', 'user_id']);
            $table->index(['user_id', 'allowed']);
        });

        Schema::create('task_access_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at');
            $table->unique(['task_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_access_requests');
        Schema::dropIfExists('repository_access');
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn('repository_access');
        });
    }
};
