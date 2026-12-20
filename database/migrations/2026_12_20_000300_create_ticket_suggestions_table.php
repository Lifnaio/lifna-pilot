<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A change Pilot would make to a task's ticket, waiting for a person to accept, change or decline it (A46).
        Schema::create('ticket_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->string('stage');
            // The status Pilot suggests, and the one actually sent when a person chose another.
            $table->string('target')->nullable();
            $table->string('target_name')->nullable();
            $table->string('sent_target')->nullable();
            $table->boolean('comments')->default(false);
            $table->string('status')->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_suggestions');
    }
};
