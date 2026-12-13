<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->string('branch_pattern', 120)->nullable()->after('default_branch');
            $table->string('base_branch', 200)->nullable()->after('branch_pattern');
            $table->boolean('open_as_draft')->default(true)->after('base_branch');
            $table->string('pr_title_format', 120)->nullable()->after('open_as_draft');
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn(['branch_pattern', 'base_branch', 'open_as_draft', 'pr_title_format']);
        });
    }
};
