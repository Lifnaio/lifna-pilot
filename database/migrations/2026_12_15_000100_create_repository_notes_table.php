<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each row is one version of a repository's notes; the newest is current. Rows are never
        // edited, so undoing a change restores an earlier version as a new row.
        Schema::create('repository_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_repository_id')->constrained()->cascadeOnDelete();
            // Null when someone cleared the notes.
            $table->text('body')->nullable();
            $table->string('reason', 20);
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('restored_from_id')->nullable()->constrained('repository_notes')->nullOnDelete();
            $table->string('model', 100)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->timestamps();
            $table->index(['project_repository_id', 'id']);
            $table->index(['organisation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('repository_notes');
    }
};
