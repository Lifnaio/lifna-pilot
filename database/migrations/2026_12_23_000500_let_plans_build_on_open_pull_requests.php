<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A plan may need code that so far exists only in an open pull request (A77). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_plans', function (Blueprint $table) {
            $table->json('builds_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('task_plans', fn (Blueprint $table) => $table->dropColumn('builds_on'));
    }
};
