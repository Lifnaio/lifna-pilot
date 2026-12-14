<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_findings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_repository_id')->constrained()->cascadeOnDelete();
            $table->string('rule', 200);
            $table->string('status', 20)->default('open');
            $table->string('title', 200);
            $table->string('summary', 1000);
            $table->json('evidence')->nullable();
            $table->string('environment', 200)->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['project_repository_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_findings');
    }
};
