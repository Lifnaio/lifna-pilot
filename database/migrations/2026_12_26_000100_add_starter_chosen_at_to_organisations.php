<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Every team starts on Starter's limits, so choosing it is recorded: it is what stops the reminder to choose a plan.
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->timestamp('starter_chosen_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn('starter_chosen_at');
        });
    }
};
