<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->string('provider', 20)->default('github')->after('project_id');
            $table->foreignId('github_installation_id')->nullable()->change();
            $table->unsignedBigInteger('github_repository_id')->nullable()->change();
            // Null once the person whose token linked it removes the token or leaves the team; the repository stays, unreadable, until someone links it again.
            $table->foreignId('gitlab_connection_id')->nullable()->after('github_repository_id')->constrained()->nullOnDelete();
            $table->string('gitlab_host')->nullable()->after('gitlab_connection_id');
            $table->unsignedBigInteger('gitlab_project_id')->nullable()->after('gitlab_host');
            $table->unique(['project_id', 'gitlab_host', 'gitlab_project_id'], 'project_repositories_gitlab_project_unique');
        });
    }

    public function down(): void
    {
        DB::table('project_repositories')->where('provider', 'gitlab')->delete();

        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropUnique('project_repositories_gitlab_project_unique');
            $table->dropConstrainedForeignId('gitlab_connection_id');
            $table->dropColumn(['provider', 'gitlab_host', 'gitlab_project_id']);
            $table->foreignId('github_installation_id')->nullable(false)->change();
            $table->unsignedBigInteger('github_repository_id')->nullable(false)->change();
        });
    }
};
