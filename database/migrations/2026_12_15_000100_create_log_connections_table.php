<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 30);
            $table->string('region', 8);
            $table->text('credential');
            $table->string('credential_hint', 8);
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['organisation_id', 'provider']);
        });

        Schema::table('project_repositories', function (Blueprint $table) {
            // Set only by an owner or admin: turning log search on sends redacted log lines to the AI provider.
            $table->string('log_provider', 30)->nullable();
            $table->string('log_scope', 500)->nullable();
            $table->string('log_errors', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn(['log_provider', 'log_scope', 'log_errors']);
        });

        Schema::dropIfExists('log_connections');
    }
};
