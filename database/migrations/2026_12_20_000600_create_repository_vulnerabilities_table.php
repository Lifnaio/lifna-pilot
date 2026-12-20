<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('repository_vulnerabilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_repository_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('alert_number')->nullable();
            $table->string('advisory_id', 40);
            $table->string('cve_id', 40)->nullable();
            $table->string('package', 190);
            $table->string('ecosystem', 32)->nullable();
            $table->string('manifest_path', 500)->nullable();
            $table->string('severity', 16)->default('unknown');
            $table->string('summary', 500)->default('');
            $table->string('patched_version', 100)->nullable();
            $table->string('vulnerable_range', 190)->nullable();
            $table->string('url', 500);
            $table->string('state', 16)->default('open');
            $table->foreignId('task_id')->nullable()->constrained()->nullOnDelete();
            // The ticket outlives a fix: if the same vulnerability returns, it is reused, never duplicated.
            $table->string('ticket_state', 16)->nullable();
            $table->string('ticket_key', 64)->nullable();
            $table->string('ticket_url', 500)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamps();
            // One row, so one task and one ticket, for each vulnerability in each repository.
            $table->unique(['project_repository_id', 'advisory_id', 'package'], 'repository_vulnerability_unique');
        });

        Schema::table('project_repositories', function (Blueprint $table) {
            $table->timestamp('security_scanned_at')->nullable();
            $table->string('security_scan_error', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('project_repositories', function (Blueprint $table) {
            $table->dropColumn(['security_scanned_at', 'security_scan_error']);
        });
        Schema::dropIfExists('repository_vulnerabilities');
    }
};
