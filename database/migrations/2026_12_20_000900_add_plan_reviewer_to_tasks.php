<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The person asked to review the plan waiting for approval. One column on the task keeps the sidebar at one
    // query; it is cleared whenever that plan is decided or replaced, so it never outlives the version it was for.
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('plan_reviewer_id')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('plan_reviewer_id');
        });
    }
};
