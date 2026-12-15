<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->boolean('watch_site')->default(false);
            $table->string('watch_log_level', 10)->default('error');
            $table->string('watch_sensitivity', 10)->default('normal');
            $table->timestamp('watch_checked_at')->nullable();
            $table->string('watch_error', 300)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn(['watch_site', 'watch_log_level', 'watch_sensitivity', 'watch_checked_at', 'watch_error']);
        });
    }
};
