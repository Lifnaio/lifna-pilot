<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->timestamp('free_plan_granted_at')->nullable();
            $table->timestamp('free_plan_ends_at')->nullable();
            $table->unsignedTinyInteger('discount_percent')->nullable();
            $table->unsignedSmallInteger('discount_months')->nullable();
            $table->timestamp('discount_granted_at')->nullable();
            $table->string('stripe_coupon_id')->nullable();
            $table->string('plan_note')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn(['free_plan_granted_at', 'free_plan_ends_at', 'discount_percent', 'discount_months', 'discount_granted_at', 'stripe_coupon_id', 'plan_note']);
        });
    }
};
