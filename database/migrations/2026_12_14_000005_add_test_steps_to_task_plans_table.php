<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_plans', function (Blueprint $table) {
            // Steps a tester who doesn't read code can follow, approved with the plan.
            $table->text('test_steps')->nullable()->after('body');
            $table->timestamp('test_steps_posted_at')->nullable()->after('test_steps');
        });
    }

    public function down(): void
    {
        Schema::table('task_plans', function (Blueprint $table) {
            $table->dropColumn(['test_steps', 'test_steps_posted_at']);
        });
    }
};
