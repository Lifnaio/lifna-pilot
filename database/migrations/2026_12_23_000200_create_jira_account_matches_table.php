<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jira_account_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Account ids are the same on every site, but whether someone uses this site was only confirmed for this one.
            $table->string('cloud_id', 100);
            $table->string('account_id', 128);
            $table->string('account_name');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organisation_id', 'user_id']);
            // One Jira account is one person, so a ticket for either of two people can't go to the same account.
            $table->unique(['organisation_id', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jira_account_matches');
    }
};
