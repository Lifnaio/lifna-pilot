<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisation_user', function (Blueprint $table) {
            // Lets one member approve plans and sign off UAT even when the team's approver role is more senior than theirs.
            $table->boolean('approves_plans')->default(false)->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('organisation_user', function (Blueprint $table) {
            $table->dropColumn('approves_plans');
        });
    }
};
