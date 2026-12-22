<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The model chosen for one task in its message box. Empty means the team's model.
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('chat_model')->nullable()->after('mode');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn('chat_model');
        });
    }
};
