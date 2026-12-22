<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When an owner or admin last chose who sees the team's repositories. Teams that existed
        // before new teams began following GitHub and GitLab have none, and are asked to choose.
        Schema::table('organisations', function (Blueprint $table) {
            $table->timestamp('repository_access_reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn('repository_access_reviewed_at');
        });
    }
};
