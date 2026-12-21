<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Set when a pull request was merged outside Pilot before the testing its workflow required had passed.
        Schema::table('tasks', function (Blueprint $table) {
            $table->timestamp('merged_before_testing_at')->nullable()->after('testing_passed_at');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('merged_before_testing_at');
        });
    }
};
