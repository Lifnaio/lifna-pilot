<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Email confirmation (A42) starts with this release. People who already have an account keep connecting things as
// before, rather than being stopped until they find an email they were never sent.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNull('email_verified_at')->whereNull('erased_at')->update(['email_verified_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        // Nothing to undo: which accounts were confirmed by this migration rather than by email isn't recorded.
    }
};
