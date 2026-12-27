<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Sonnet 5.6 costs the same as Sonnet 5.5 and asks for nothing new, so teams and tasks on it move across.
     *
     * Opus 5.6 needs an Anthropic account that keeps data for 30 days, which Pilot can't see. Teams on Opus 5.5
     * therefore stay there until they choose, including those that never picked a model and had it by default.
     */
    public function up(): void
    {
        DB::table('ai_credentials')->where('provider', 'anthropic')->whereNull('chat_model')->update(['chat_model' => 'claude-opus-5-5']);

        foreach (['ai_credentials', 'tasks'] as $table) {
            DB::table($table)->where('chat_model', 'claude-sonnet-5-5')->update(['chat_model' => 'claude-sonnet-5-6']);
        }
    }

    public function down(): void
    {
        foreach (['ai_credentials', 'tasks'] as $table) {
            DB::table($table)->where('chat_model', 'claude-sonnet-5-6')->update(['chat_model' => 'claude-sonnet-5-5']);
        }
    }
};
