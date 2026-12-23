<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Saved with the claim, before Jira is called, so a comment found on the ticket later is recorded as what was sent then (A64).
        Schema::table('jira_deliveries', function (Blueprint $table) {
            $table->longText('body')->nullable()->after('token');
            $table->foreignId('submitted_by')->nullable()->after('body')->constrained('users')->nullOnDelete();
            $table->boolean('sent_as_app')->default(false)->after('submitted_by');
        });
    }

    public function down(): void
    {
        Schema::table('jira_deliveries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('submitted_by');
            $table->dropColumn(['body', 'sent_as_app']);
        });
    }
};
