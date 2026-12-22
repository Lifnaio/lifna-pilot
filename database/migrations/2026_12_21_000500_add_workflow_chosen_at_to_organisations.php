<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // The first-run list asks the team to choose a workflow; keeping the default is a choice too, so it is recorded.
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->timestamp('workflow_chosen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn('workflow_chosen_at');
        });
    }
};
