<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Names one attempt, so its result can't be written over a later one's.
        Schema::table('push_deliveries', fn (Blueprint $table) => $table->char('claim', 26)->nullable()->after('key'));
    }

    public function down(): void
    {
        Schema::table('push_deliveries', fn (Blueprint $table) => $table->dropColumn('claim'));
    }
};
