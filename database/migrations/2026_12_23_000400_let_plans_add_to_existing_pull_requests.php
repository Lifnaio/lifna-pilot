<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A plan may add to a pull request somebody else opened, which the task then follows (A75). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_plans', function (Blueprint $table) {
            $table->json('target')->nullable();
        });

        // A task with several repositories keeps each one's pull request on its own row.
        foreach (['tasks', 'task_repositories'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('pull_request_author')->nullable();
                $table->timestamp('pull_request_followed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('task_plans', fn (Blueprint $table) => $table->dropColumn('target'));

        foreach (['tasks', 'task_repositories'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['pull_request_author', 'pull_request_followed_at']));
        }
    }
};
