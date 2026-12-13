<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            // Set for pull request activity Pilot brings in from GitHub: reviews, comments and failed checks.
            $table->string('source', 20)->nullable()->after('role');
            // GitHub's id for the review, comment or check suite, so a redelivered webhook is recorded once.
            $table->string('external_id', 100)->nullable()->after('source');
            $table->unique(['task_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            $table->dropUnique(['task_id', 'external_id']);
            $table->dropColumn(['source', 'external_id']);
        });
    }
};
