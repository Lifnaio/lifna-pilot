<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Paid Stripe invoices, mirrored from the signed webhook so the super admin can see income without calling Stripe.
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stripe_invoice_id')->unique();
            $table->string('stripe_subscription_id')->nullable()->index();
            // In the currency's smallest unit. Tax is kept apart because it is owed, not earned.
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('tax')->default(0);
            $table->string('currency', 3);
            $table->timestamp('paid_at')->index();
            // When the period this invoice paid for ends, which is when the subscription renews.
            $table->timestamp('period_end')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
