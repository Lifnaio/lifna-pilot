<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('topic', 30);
            $table->string('subject', 150);
            $table->text('body');
            $table->string('page_url', 500)->nullable();
            // Null when the email could not be sent, so the operator can find messages that never reached them.
            $table->timestamp('emailed_at')->nullable();
            $table->timestamps();
            $table->index(['organisation_id', 'user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_requests');
    }
};
