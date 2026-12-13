<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->json('health_report')->nullable()->after('private');
            $table->timestamp('scanned_at')->nullable()->after('health_report');
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn(['health_report', 'scanned_at']);
        });
    }
};
