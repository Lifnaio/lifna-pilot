<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('mode', 20)->default('change')->after('source');
        });

        Schema::create('jira_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_message_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->string('status', 20)->default('proposed');
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            // What was actually posted, which can differ from the draft if the approver edited it.
            $table->text('posted_body')->nullable();
            $table->string('jira_comment_id', 50)->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();

            $table->index(['task_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jira_comments');

        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('mode');
        });
    }
};
