<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            // The latest approving or blocking review per GitHub login on Pilot's pull request.
            $table->json('pull_request_reviews')->nullable()->after('pull_request_url');
            // What the task last needed from a person, when Pilot first saw it, and which one was emailed.
            $table->string('attention_key')->nullable()->after('merged_at');
            $table->timestamp('attention_since')->nullable()->after('attention_key');
            $table->string('attention_emailed_key')->nullable()->after('attention_since');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['pull_request_reviews', 'attention_key', 'attention_since', 'attention_emailed_key']);
        });
    }
};
