<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_repositories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('github_installation_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('github_repository_id');
            $table->string('full_name');
            $table->string('default_branch');
            $table->boolean('private');
            $table->timestamps();
            $table->unique(['project_id', 'github_repository_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_repositories');
    }
};
