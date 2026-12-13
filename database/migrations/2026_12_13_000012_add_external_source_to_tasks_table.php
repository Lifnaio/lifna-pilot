<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('external_id', 191)->nullable()->after('source');
            $table->string('external_url', 500)->nullable()->after('external_id');
            // One task per imported issue or ticket in a project, so importing twice opens the same task.
            $table->unique(['project_id', 'source', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropUnique(['project_id', 'source', 'external_id']);
            $table->dropColumn(['external_id', 'external_url']);
        });
    }
};
