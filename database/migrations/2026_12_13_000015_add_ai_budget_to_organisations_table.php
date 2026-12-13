<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->decimal('monthly_ai_budget', 10, 2)->nullable()->after('approver_role');
            $table->boolean('pause_at_budget')->default(false)->after('monthly_ai_budget');
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn(['monthly_ai_budget', 'pause_at_budget']);
        });
    }
};
