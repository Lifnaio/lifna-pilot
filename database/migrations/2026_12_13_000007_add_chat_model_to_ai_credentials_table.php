<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_credentials', function (Blueprint $table) {
            $table->string('chat_model', 60)->nullable()->after('key_hint');
        });
    }

    public function down(): void
    {
        Schema::table('ai_credentials', function (Blueprint $table) {
            $table->dropColumn('chat_model');
        });
    }
};
