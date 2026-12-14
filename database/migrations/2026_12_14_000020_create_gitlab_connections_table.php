<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gitlab_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organisation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('host');
            $table->text('token');
            $table->string('token_hint', 4);
            $table->unsignedBigInteger('gitlab_user_id');
            $table->string('gitlab_username');
            $table->json('scopes')->nullable();
            $table->date('expires_at')->nullable();
            $table->timestamp('verified_at');
            $table->timestamps();

            $table->unique(['organisation_id', 'user_id', 'host']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gitlab_connections');
    }
};
