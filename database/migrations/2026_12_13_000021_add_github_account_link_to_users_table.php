<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // GitHub's numeric id survives a username change; unique so one GitHub account can't vouch for two people.
            $table->unsignedBigInteger('github_user_id')->nullable()->unique()->after('github_username');
            $table->timestamp('github_linked_at')->nullable()->after('github_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['github_user_id']);
            $table->dropColumn(['github_user_id', 'github_linked_at']);
        });
    }
};
