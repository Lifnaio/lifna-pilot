<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosting_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 30);
            $table->text('credential');
            $table->string('credential_hint', 8);
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organisation_id', 'provider']);
        });

        Schema::table('project_repositories', function (Blueprint $table) {
            // The site on the team's hosting connection that deploys this repository, e.g. an Upsun project.
            $table->string('hosting_provider', 30)->nullable();
            $table->string('hosting_site_id', 64)->nullable();
            $table->string('hosting_site_name', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn(['hosting_provider', 'hosting_site_id', 'hosting_site_name']);
        });

        Schema::dropIfExists('hosting_connections');
    }
};
