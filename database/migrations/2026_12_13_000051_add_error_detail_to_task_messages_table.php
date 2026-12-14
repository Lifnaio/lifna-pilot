<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            // What the AI provider actually said when a reply failed, shown to owners and admins only.
            $table->text('error_detail')->nullable()->after('error');
        });
    }

    public function down(): void
    {
        Schema::table('task_messages', function (Blueprint $table) {
            $table->dropColumn('error_detail');
        });
    }
};
