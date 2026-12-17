<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            // Null means the installation's default, PILOT_TASK_TOKEN_LIMIT.
            $table->unsignedInteger('task_token_limit')->nullable()->after('plan_detail');
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn('task_token_limit');
        });
    }
};
