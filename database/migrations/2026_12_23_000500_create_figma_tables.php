<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One per person, not per team: Figma keeps one working sign-in per person for each app, so a second would end the first.
        Schema::create('figma_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('figma_user_id');
            $table->string('name');
            $table->text('access_token');
            $table->text('refresh_token');
            $table->timestamp('expires_at');
            // Figma limits how many reads an account may make, and says when it will take more.
            $table->timestamp('paused_until')->nullable();
            $table->timestamps();
        });

        Schema::create('task_designs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            // Whose Figma account reads it.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('task_message_id')->nullable()->constrained()->nullOnDelete();
            $table->string('file_key', 128);
            $table->string('node_id', 64);
            $table->string('name')->nullable();
            $table->string('file_name')->nullable();
            $table->string('source', 20);
            $table->string('status', 20)->default('unread');
            $table->string('file_version')->nullable();
            // Null while it is only in someone's message box, or on a message that hasn't gone yet.
            $table->timestamp('attached_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'file_key', 'node_id']);
        });

        Schema::create('task_design_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_design_id')->constrained()->cascadeOnDelete();
            $table->string('fingerprint', 64);
            $table->string('path');
            $table->string('mime_type', 50);
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->unsignedInteger('size');
            $table->mediumText('spec')->nullable();
            $table->string('edited_by')->nullable();
            $table->timestamp('edited_at')->nullable();
            $table->timestamps();
        });

        // The saved copies the agent was given for a reply, so its plan says exactly which version it was written from.
        Schema::table('task_messages', fn (Blueprint $table) => $table->json('designs')->nullable());
        Schema::table('task_plans', fn (Blueprint $table) => $table->json('designs')->nullable());
    }

    public function down(): void
    {
        Schema::table('task_plans', fn (Blueprint $table) => $table->dropColumn('designs'));
        Schema::table('task_messages', fn (Blueprint $table) => $table->dropColumn('designs'));
        Schema::dropIfExists('task_design_snapshots');
        Schema::dropIfExists('task_designs');
        Schema::dropIfExists('figma_connections');
    }
};
