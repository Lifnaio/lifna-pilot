<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Granting or revoking super admin belongs to no team, so those events have no organisation.
    public function up(): void
    {
        Schema::table('audit_events', function (Blueprint $table) {
            $table->foreignId('organisation_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('audit_events')->whereNull('organisation_id')->delete();

        Schema::table('audit_events', function (Blueprint $table) {
            $table->foreignId('organisation_id')->nullable(false)->change();
        });
    }
};
