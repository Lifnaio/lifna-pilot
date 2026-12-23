<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What an approved plan's build has written in each repository, and which of the plan's files are still missing (A79). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_plans', fn (Blueprint $table) => $table->json('build')->nullable());
    }

    public function down(): void
    {
        Schema::table('task_plans', fn (Blueprint $table) => $table->dropColumn('build'));
    }
};
