<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisation_user', function (Blueprint $table) {
            // Lets a member record test results without being able to approve plans. Approvers can test either way.
            $table->boolean('signs_off_testing')->default(false)->after('approves_plans');
        });
    }

    public function down(): void
    {
        Schema::table('organisation_user', function (Blueprint $table) {
            $table->dropColumn('signs_off_testing');
        });
    }
};
