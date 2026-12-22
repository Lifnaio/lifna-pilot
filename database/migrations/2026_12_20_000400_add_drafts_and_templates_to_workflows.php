<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflows', function (Blueprint $table) {
            // Which library template it began from, for the library's label only.
            $table->string('template')->nullable()->after('name');
            // Changes being worked on. Tasks only ever follow a published version (workflow_versions).
            $table->json('draft_settings')->nullable()->after('is_default');
            $table->foreignId('draft_by')->nullable()->after('draft_settings')->constrained('users')->nullOnDelete();
            $table->timestamp('draft_at')->nullable()->after('draft_by');
        });

        // More than one approval on a plan (A47): who has approved the version so far.
        Schema::create('task_plan_approvals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['task_plan_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_plan_approvals');
        Schema::table('workflows', function (Blueprint $table) {
            $table->dropConstrainedForeignId('draft_by');
            $table->dropColumn(['template', 'draft_settings', 'draft_at']);
        });
    }
};
