<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // The source ticket's attachment names and sizes, and the links in its description. Only the list:
            // attachment contents are read from Jira when the agent needs them and never stored.
            $table->json('ticket_files')->nullable()->after('external_url');
            $table->timestamp('ticket_files_checked_at')->nullable()->after('ticket_files');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['ticket_files', 'ticket_files_checked_at']);
        });
    }
};
