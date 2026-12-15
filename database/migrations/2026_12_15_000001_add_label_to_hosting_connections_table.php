<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hosting_connections', function (Blueprint $table) {
            // What the connection reaches, for providers people sign in to rather than paste a token for.
            $table->string('label', 200)->nullable()->after('credential_hint');
        });
    }

    public function down(): void
    {
        Schema::table('hosting_connections', function (Blueprint $table) {
            $table->dropColumn('label');
        });
    }
};
