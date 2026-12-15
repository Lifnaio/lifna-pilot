<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // The checks on the latest commit of Pilot's open pull request, so the task can always show them.
            $table->string('checks_state', 20)->nullable()->after('pull_request_url');
            $table->string('checks_sha', 40)->nullable()->after('checks_state');
            $table->string('checks_failing', 500)->nullable()->after('checks_sha');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['checks_state', 'checks_sha', 'checks_failing']);
        });
    }
};
