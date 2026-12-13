<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->string('branch')->nullable()->after('status');
            $table->unsignedInteger('pull_request_number')->nullable()->after('branch');
            $table->string('pull_request_url')->nullable()->after('pull_request_number');
        });
    }

    public function down(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['branch', 'pull_request_number', 'pull_request_url']);
        });
    }
};
