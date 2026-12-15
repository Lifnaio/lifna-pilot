<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            // Sent with Fix and push: the agent's plan for this message counts as approved by its sender.
            $table->boolean('fix_and_push')->default(false)->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            $table->dropColumn('fix_and_push');
        });
    }
};
