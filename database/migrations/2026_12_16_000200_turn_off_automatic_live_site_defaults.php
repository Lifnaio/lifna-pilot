<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Default workflows Pilot made on its own briefly switched live server logs on for teams that had them set
    // up. Live server logs are now off unless a person opts a workflow in, so only those unchosen versions change.
    public function up(): void
    {
        DB::table('workflow_versions')->whereNull('created_by')->orderBy('id')->each(function ($version) {
            $settings = json_decode($version->settings, true) ?: [];

            if (data_get($settings, 'plan.live_site') === true) {
                data_set($settings, 'plan.live_site', false);
                DB::table('workflow_versions')->where('id', $version->id)->update(['settings' => json_encode($settings)]);
            }
        });
    }

    // Which versions were switched on automatically isn't kept, and off is the intended state, so there is nothing to undo.
    public function down(): void {}
};
