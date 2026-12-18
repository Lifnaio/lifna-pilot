<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Merged tasks now archive themselves; this tidies away the ones merged before that.
    public function up(): void
    {
        DB::table('tasks')
            ->where('status', 'merged')
            ->whereNull('archived_at')
            ->update(['archived_at' => DB::raw('COALESCE(merged_at, updated_at)')]);
    }

    // Only undoes what up() set: a task archived by hand at another time stays archived.
    public function down(): void
    {
        DB::table('tasks')
            ->where('status', 'merged')
            ->where(fn ($query) => $query->whereColumn('archived_at', 'merged_at')
                ->orWhere(fn ($query) => $query->whereNull('merged_at')->whereColumn('archived_at', 'updated_at')))
            ->update(['archived_at' => null]);
    }
};
