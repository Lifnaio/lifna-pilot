<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->string('jira_cloud_id')->nullable()->after('pause_at_budget');
            $table->string('jira_site_url')->nullable()->after('jira_cloud_id');
            $table->string('jira_site_name')->nullable()->after('jira_site_url');
        });

        Schema::create('jira_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('access_token');
            $table->text('refresh_token');
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['organisation_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jira_connections');

        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn(['jira_cloud_id', 'jira_site_url', 'jira_site_name']);
        });
    }
};
