<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // On by default, like email_when_needed: each covers mail Pilot already sent before these switches existed.
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('email_review_requests')->default(true)->after('email_when_needed');
            $table->boolean('email_testing_requests')->default(true)->after('email_review_requests');
            $table->boolean('email_failures')->default(true)->after('email_testing_requests');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['email_review_requests', 'email_testing_requests', 'email_failures']);
        });
    }
};
