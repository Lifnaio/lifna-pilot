<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['tasks', 'task_repositories'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                // The failing checks a plan approver chose to ignore: which, on which commit, who and why.
                $table->json('checks_ignored')->nullable()->after('checks_failing');
            });
        }
    }

    public function down(): void
    {
        foreach (['tasks', 'task_repositories'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('checks_ignored');
            });
        }
    }
};
