<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Accepting the suggestion also gives the ticket to whoever picked it up, where the workflow says so (A99).
        Schema::table('ticket_suggestions', function (Blueprint $table) {
            $table->boolean('assign')->default(false)->after('comments');
        });
    }

    public function down(): void
    {
        Schema::table('ticket_suggestions', function (Blueprint $table) {
            $table->dropColumn('assign');
        });
    }
};
