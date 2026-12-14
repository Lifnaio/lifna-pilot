<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->timestamp('planned_ahead_at')->nullable()->after('mode');
            $table->timestamp('picked_up_at')->nullable()->after('planned_ahead_at');
            $table->text('needs_design')->nullable()->after('picked_up_at');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['planned_ahead_at', 'picked_up_at', 'needs_design']);
        });
    }
};
