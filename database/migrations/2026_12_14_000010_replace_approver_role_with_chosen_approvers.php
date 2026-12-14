<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Keep everyone who could approve under the old role setting able to approve, by ticking them.
        $roles = ['developer' => ['developer'], 'reviewer' => ['developer', 'reviewer']];

        foreach ($roles as $setting => $approving) {
            DB::table('organisation_user')
                ->whereIn('organisation_id', DB::table('organisations')->where('approver_role', $setting)->select('id'))
                ->whereIn('role', $approving)
                ->update(['approves_plans' => true]);
        }

        Schema::table('organisations', function (Blueprint $table) {
            $table->dropColumn('approver_role');
        });
    }

    public function down(): void
    {
        Schema::table('organisations', function (Blueprint $table) {
            // "admin" plus the ticks left in place gives exactly the same approvers as before the rollback.
            $table->string('approver_role', 20)->default('admin')->after('personal');
        });
    }
};
