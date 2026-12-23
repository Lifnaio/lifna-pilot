<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row for each comment Pilot sends to a ticket, claimed before Jira is called, so it can only be posted once (A64).
        Schema::create('jira_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // Kept on the comment in Jira too, so an attempt nobody heard back from can be looked up there.
            $table->uuid('token');
            $table->string('status', 20);
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->string('jira_comment_id', 50)->nullable();
            $table->timestamps();
            $table->unique(['task_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jira_deliveries');
    }
};
