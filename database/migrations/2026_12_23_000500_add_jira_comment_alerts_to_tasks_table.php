<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // The conversation's message holding the latest ticket comment nobody has dealt with, and whose it is.
            $table->unsignedBigInteger('jira_comment_message_id')->nullable()->after('jira_comments_since');
            $table->string('jira_comment_author', 100)->nullable()->after('jira_comment_message_id');
            $table->foreignId('jira_comment_user_id')->nullable()->after('jira_comment_author')->constrained('users')->nullOnDelete();
            $table->timestamp('jira_comments_read_at')->nullable()->after('jira_comment_user_id');
            $table->string('jira_unreadable', 20)->nullable()->after('jira_comments_read_at');
        });

        // Tasks that merged before Pilot read comments after a merge: a week of them is worth hearing about, older ones aren't news.
        DB::table('tasks')->where('source', 'jira')->where('status', 'merged')->where('jira_comments_since', '<', now()->subWeek())
            ->update(['jira_comments_since' => now()->subWeek()]);
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('jira_comment_user_id');
            $table->dropColumn(['jira_comment_message_id', 'jira_comment_author', 'jira_comments_read_at', 'jira_unreadable']);
        });
    }
};
