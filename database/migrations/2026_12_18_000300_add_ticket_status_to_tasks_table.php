<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // A copy of the Jira ticket's status and assignee, read every few minutes, so lists can say who has it without calling Jira.
            $table->string('ticket_status')->nullable()->after('external_url');
            $table->boolean('ticket_in_uat')->default(false)->after('ticket_status');
            $table->string('ticket_assignee')->nullable()->after('ticket_in_uat');
            $table->foreignId('ticket_assignee_user_id')->nullable()->after('ticket_assignee')->constrained('users')->nullOnDelete();
            $table->timestamp('ticket_checked_at')->nullable()->after('ticket_assignee_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('ticket_assignee_user_id');
            $table->dropColumn(['ticket_status', 'ticket_in_uat', 'ticket_assignee', 'ticket_checked_at']);
        });
    }
};
