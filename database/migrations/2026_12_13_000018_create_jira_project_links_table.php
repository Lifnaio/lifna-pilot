<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jira_project_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('jira_project_key', 50);
            $table->string('purpose', 20)->default('work');
            // Labelled tickets are searched as this person, so Jira's permissions still apply. Null means pickup is off.
            $table->foreignId('pickup_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('pickup_overnight')->default(false);
            $table->timestamps();

            $table->unique(['project_id', 'jira_project_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jira_project_links');
    }
};
