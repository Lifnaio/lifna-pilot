<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The test steps as the tester saw them, each with whether they ticked it. A later plan can change the steps.
        Schema::table('task_test_runs', function (Blueprint $table) {
            $table->json('steps')->nullable()->after('note');
        });
    }

    public function down(): void
    {
        Schema::table('task_test_runs', function (Blueprint $table) {
            $table->dropColumn('steps');
        });
    }
};
