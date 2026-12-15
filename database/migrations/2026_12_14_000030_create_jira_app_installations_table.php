<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per Jira site the Pilot Forge app is installed on. Belongs to the site, not a team: a team only
        // uses it once one of its owners or admins who is also a Jira admin on that site turns it on.
        Schema::create('jira_app_installations', function (Blueprint $table) {
            $table->id();
            $table->string('cloud_id', 100)->unique();
            $table->string('installation_id', 200);
            $table->text('system_token');
            $table->timestamp('token_expires_at');
            $table->timestamps();
        });

        Schema::table('organisations', function (Blueprint $table) {
            $table->foreignId('jira_app_enabled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('jira_app_enabled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('jira_app_enabled_by');
            $table->dropColumn('jira_app_enabled_at');
        });

        Schema::dropIfExists('jira_app_installations');
    }
};
