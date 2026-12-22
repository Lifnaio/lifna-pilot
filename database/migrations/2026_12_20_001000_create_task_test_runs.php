<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each request for someone to test a task, and the result they recorded against the commits they tested.
        Schema::create('task_test_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tester_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('commits')->nullable();
            $table->string('status', 20)->default('requested');
            $table->text('note')->nullable();
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'status']);
        });

        // Kept on the task too, so lists and the sidebar know who holds it without reading every run.
        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('tester_id')->nullable()->after('plan_reviewer_id')->constrained('users')->nullOnDelete();
            $table->timestamp('testing_passed_at')->nullable()->after('merged_at');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('tester_id');
            $table->dropColumn('testing_passed_at');
        });
        Schema::dropIfExists('task_test_runs');
    }
};
