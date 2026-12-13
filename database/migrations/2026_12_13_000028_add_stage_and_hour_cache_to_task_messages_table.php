<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            // What the AI call was for (a chat reply or building the change), so a task's spend can be split by stage.
            // Rows from before this column have none.
            $table->string('stage', 20)->nullable()->after('status');
            // The part of cache_write_tokens kept for an hour, which Anthropic bills at 2x input rather than 1.25x.
            $table->unsignedInteger('cache_write_1h_tokens')->default(0)->after('cache_write_tokens');
        });
    }

    public function down(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            $table->dropColumn(['stage', 'cache_write_1h_tokens']);
        });
    }
};
